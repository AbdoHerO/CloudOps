<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Backups\RemoteBackups;
use App\Models\BackupStorage;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Settings → Backup storage (D-23): the owner's Cloudflare R2 bucket for off-server backups.
 * Administrators only. The access key id and the secret are entered here, stored encrypted, and
 * never shown again (the key by its last characters only). New settings replace the working
 * ones only after a real test passed; a blank key field keeps the saved key.
 */
final class BackupStorageController
{
    public const ENDPOINT = '/^https:\/\/[0-9a-f]{32}\.((eu|fedramp)\.)?r2\.cloudflarestorage\.com\/?$/';

    /** Never put back in the session (withInput) after a refused form. */
    private const SECRET_FIELDS = ['access_key_id', 'secret_access_key', 'identity', 'password'];

    public const PREFIX = '/^[a-z0-9][a-z0-9._-]{0,62}(\/[a-z0-9][a-z0-9._-]{0,62}){0,3}\/$/';

    public function show(RemoteBackups $remote): View
    {
        $storage = BackupStorage::current();
        if ($storage->exists && $storage->connected_at !== null && $storage->isConfigured()
            && ($storage->usage_checked_at === null || $storage->usage_checked_at->lt(now()->subMinutes(30)))) {
            $remote->refreshUsage($storage);
        }

        return view('settings.backup-storage', [
            'storage' => $storage, 'state' => $storage->state(), 'warnings' => $storage->warnings(),
            'defaultPrefix' => 'cloudops/'.(Str::slug((string) gethostname()) ?: 'server').'/',
        ]);
    }

    /**
     * Test the settings in the form (with the saved key where the form leaves it blank), saving
     * nothing.
     */
    public function test(Request $request, Agent $agent): RedirectResponse
    {
        $storage = BackupStorage::current();
        [$candidate, $error] = $this->candidate($request, $storage);
        if ($candidate === null) {
            return back()->withInput($request->except(self::SECRET_FIELDS))->withErrors(['storage' => (string) $error]);
        }
        try {
            $result = $agent->remoteTest($candidate);
        } catch (AgentException $e) {
            if ($candidate === ($storage->isConfigured() ? $storage->params() : null)) {
                $storage->forceFill(['last_test_at' => now(), 'last_test_ok' => false, 'last_test_message' => mb_substr(RemoteBackups::safe($e), 0, 500)])->save();
            }
            Activity::log('backup.storage', 'Tested the R2 connection: refused ('.RemoteBackups::safe($e).')', null, 'failed');

            return back()->withInput($request->except(self::SECRET_FIELDS))->withErrors(['storage' => 'The connection test failed: '.RemoteBackups::safe($e)]);
        }
        $storage->countRequests(2, 2);
        $summary = self::summary($result);
        if ($storage->isConfigured() && $candidate === $storage->params()) {
            $storage->forceFill(['last_test_at' => now(), 'last_test_ok' => true, 'last_test_message' => $summary, 'connected_at' => $storage->connected_at ?? now()])->save();
        }
        Activity::log('backup.storage', "Tested the R2 connection: {$summary}");

        return back()->withInput($request->except(self::SECRET_FIELDS))->with('status', "Connection test passed: {$summary} Nothing was saved yet.");
    }

    /**
     * Save after a real test of the new settings; the working settings stay when it fails.
     */
    public function save(Request $request, Agent $agent): RedirectResponse|Response
    {
        $storage = BackupStorage::current();
        [$candidate, $error] = $this->candidate($request, $storage);
        if ($candidate === null) {
            return back()->withInput($request->except(self::SECRET_FIELDS))->withErrors(['storage' => (string) $error]);
        }
        try {
            $result = $agent->remoteTest($candidate);
        } catch (AgentException $e) {
            Activity::log('backup.storage', 'New R2 settings refused by the connection test, the previous ones kept ('.RemoteBackups::safe($e).')', null, 'failed');

            return back()->withInput($request->except(self::SECRET_FIELDS))->withErrors(['storage' => 'Nothing was changed: the connection test of the new settings failed. '.RemoteBackups::safe($e)]);
        }
        $first = ! $storage->isConfigured();
        $rotatedKey = ! $first && $candidate['access_key_id'] !== $storage->access_key_id;
        $newSecret = ! $first && ! $rotatedKey && $candidate['secret_access_key'] !== $storage->secret_access_key;
        $summary = self::summary($result);
        $storage->fill([
            'provider' => 'r2', 'account_id' => $request->input('account_id') ?: null, 'endpoint' => $candidate['endpoint'], 'bucket' => $candidate['bucket'],
            'region' => $candidate['region'], 'prefix' => $candidate['prefix'], 'access_key_id' => $candidate['access_key_id'],
            'access_key_hint' => substr($candidate['access_key_id'], -4), 'secret_access_key' => $candidate['secret_access_key'],
            'connected_at' => now(), 'last_test_at' => now(), 'last_test_ok' => true, 'last_test_message' => $summary, 'last_error' => null,
        ])->save();
        $storage->countRequests(2, 2);
        Activity::log('backup.storage', match (true) {
            $first => "Connected the R2 bucket {$candidate['bucket']} for off-server backups (key …{$storage->access_key_hint})",
            $rotatedKey => "Replaced the R2 access key (now …{$storage->access_key_hint}) after a successful test",
            $newSecret => 'Replaced the R2 secret after a successful test',
            default => "Updated the R2 settings (bucket {$candidate['bucket']}, prefix {$candidate['prefix']})",
        });

        if (! $storage->hasKey()) {
            try {
                $key = $agent->remoteKey();
            } catch (AgentException $e) {
                return redirect()->route('storage.show')->withErrors(['storage' => 'Saved, but the backup encryption key could not be made: '.RemoteBackups::safe($e)]);
            }
            $storage->forceFill(['recipient' => $key['recipient'], 'identity' => $key['identity'] ?? null, 'key_created_at' => now(), 'key_confirmed_at' => null])->save();
            Activity::log('backup.storage', 'Created the backup encryption key (shown once as the recovery key)');

            return $this->recoveryKey($storage, true);
        }

        return redirect()->route('storage.show')->with('status', "Saved. The connection test passed: {$summary}");
    }

    /**
     * The owner confirms the recovery key is kept somewhere safe; off-server copies start.
     */
    public function confirmKey(Request $request): RedirectResponse
    {
        $request->validate(['saved' => ['accepted']], ['saved.accepted' => 'Tick the box once the recovery key is stored somewhere safe, away from this server.']);
        $storage = BackupStorage::current();
        if (! $storage->hasKey()) {
            return redirect()->route('storage.show')->withErrors(['storage' => 'There is no backup encryption key yet.']);
        }
        $storage->forceFill(['key_confirmed_at' => now(), 'enabled' => $storage->isConfigured() && $storage->connected_at !== null])->save();
        Activity::log('backup.storage', 'Confirmed the recovery key is saved'.($storage->enabled ? '; off-server copies are on' : ''));

        return redirect()->route('storage.show')->with('status', $storage->enabled ? 'Off-server copies are on: every backup is now encrypted and copied to R2.' : 'Recovery key confirmed.');
    }

    /**
     * Show the recovery key again, after the password.
     */
    public function revealKey(Request $request): RedirectResponse|Response
    {
        $request->validate(['password' => ['required', 'string']]);
        $storage = BackupStorage::current();
        if (! Hash::check((string) $request->input('password'), (string) Access::user()->getAuthPassword())) {
            Activity::log('backup.storage', 'A wrong password to show the recovery key', null, 'failed');

            return back()->withErrors(['password' => 'That password is not right.']);
        }
        if (! $storage->hasKey()) {
            return back()->withErrors(['storage' => 'There is no backup encryption key yet.']);
        }
        Activity::log('backup.storage', 'Showed the recovery key');

        return $this->recoveryKey($storage, false);
    }

    /**
     * Use a recovery key typed back (a new server reading the old one's backups).
     */
    public function importKey(Request $request, Agent $agent): RedirectResponse
    {
        $identity = trim((string) $request->input('identity'));
        if (preg_match('/^AGE-SECRET-KEY-1[0-9A-Z]{50,70}$/', $identity) !== 1) {
            return back()->withErrors(['identity' => 'Paste the recovery key as it was shown: one line starting with AGE-SECRET-KEY-1.']);
        }
        $storage = BackupStorage::current();
        try {
            $recipient = $agent->remoteKey($identity)['recipient'];
        } catch (AgentException $e) {
            return back()->withErrors(['identity' => RemoteBackups::safe($e)]);
        }
        if ($storage->hasKey() && $storage->recipient !== $recipient && ! $request->boolean('replace')) {
            return back()->withErrors(['identity' => 'This is another key than the current one. Tick "Replace the current key" to use it: backups made with the current key then need the current recovery key.']);
        }
        $storage->forceFill(['recipient' => $recipient, 'identity' => $identity, 'key_created_at' => now(), 'key_confirmed_at' => now()])->save();
        Activity::log('backup.storage', 'Imported a recovery key (the backup encryption key)');

        return redirect()->route('storage.show')->with('status', 'Recovery key imported: backups encrypted to it can be verified and brought back.');
    }

    public function toggle(): RedirectResponse
    {
        $storage = BackupStorage::current();
        if (! $storage->enabled) {
            if (! $storage->isConfigured() || $storage->connected_at === null || ! $storage->hasKey() || $storage->key_confirmed_at === null) {
                return back()->withErrors(['storage' => 'Save working settings and confirm the recovery key first.']);
            }
            $storage->forceFill(['enabled' => true])->save();
            Activity::log('backup.storage', 'Turned off-server copies on');

            return back()->with('status', 'Off-server copies are on.');
        }
        $storage->forceFill(['enabled' => false])->save();
        Activity::log('backup.storage', 'Turned off-server copies off (the remote backups stay in the bucket)');

        return back()->with('status', 'Off-server copies are off. The backups already in R2 stay there.');
    }

    public function limits(Request $request): RedirectResponse
    {
        /** @var array{retention: string, warn_storage_gb: string, warn_class_a: string, warn_class_b: string} $data */
        $data = $request->validate([
            'retention' => ['required', 'integer', 'min:1', 'max:365'],
            'warn_storage_gb' => ['required', 'numeric', 'min:0.1', 'max:100000'],
            'warn_class_a' => ['required', 'integer', 'min:1000', 'max:1000000000'],
            'warn_class_b' => ['required', 'integer', 'min:1000', 'max:10000000000'],
        ]);
        $storage = BackupStorage::current();
        $storage->fill($data)->save();
        Activity::log('backup.storage', "Set off-server retention to {$data['retention']} per website and the usage warnings");

        return back()->with('status', 'Saved.');
    }

    /**
     * Erase the credentials from the panel. The remote backups stay in the bucket, and the
     * recovery key stays (it is needed to read them).
     */
    public function disconnect(): RedirectResponse
    {
        $storage = BackupStorage::current();
        if (! $storage->exists) {
            return back();
        }
        $storage->forceFill(['access_key_id' => null, 'secret_access_key' => null, 'access_key_hint' => null, 'enabled' => false,
            'connected_at' => null, 'last_test_at' => null, 'last_test_ok' => null, 'last_test_message' => null, 'last_error' => null])->save();
        Activity::log('backup.storage', 'Disconnected R2: the credentials are erased from the panel; the remote backups stay in the bucket');

        return back()->with('status', 'Disconnected. The access key is erased from CloudOps; nothing was deleted in R2. Revoke the token in Cloudflare if it is no longer needed.');
    }

    /**
     * The settings to test: the form's, with the saved key and secret where the form leaves them
     * blank (never an empty secret over a saved one).
     *
     * @return array{0: ?array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}, 1: ?string}
     */
    private function candidate(Request $request, BackupStorage $storage): array
    {
        $request->validate([
            'account_id' => ['nullable', 'regex:/^[0-9a-f]{32}$/'],
            'endpoint' => ['nullable', 'string', 'max:200', 'regex:'.self::ENDPOINT],
            'bucket' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/'],
            'region' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{0,30}[a-z0-9]$/'],
            'prefix' => ['required', 'string', 'max:200', 'regex:'.self::PREFIX, 'not_regex:/\.\./'],
            'access_key_id' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{16,128}$/'],
            'secret_access_key' => ['nullable', 'string', 'regex:/^[A-Za-z0-9\/+=_-]{16,128}$/'],
        ], [
            'account_id.regex' => 'The Account ID is the 32 characters shown in Cloudflare (R2 → Overview).',
            'endpoint.regex' => 'The endpoint must be https://<account id>.r2.cloudflarestorage.com.',
            'prefix.regex' => 'The prefix is lower-case folders ending with /, such as cloudops/my-server/.',
            'access_key_id.regex' => 'The Access Key ID is letters and digits only.',
            'secret_access_key.regex' => 'The Secret Access Key does not look right: paste it as Cloudflare showed it.',
        ]);
        $endpoint = trim((string) $request->input('endpoint'));
        $account = (string) $request->input('account_id');
        if ($endpoint === '' && $account !== '') {
            $endpoint = "https://{$account}.r2.cloudflarestorage.com";
        }
        if ($endpoint === '') {
            return [null, 'Enter the Account ID (or the S3 endpoint) of the R2 bucket.'];
        }
        $key = (string) $request->input('access_key_id') ?: (string) $storage->access_key_id;
        $secret = (string) $request->input('secret_access_key') ?: (string) $storage->secret_access_key;
        if ($key === '' || $secret === '') {
            return [null, 'Enter the Access Key ID and the Secret Access Key of the R2 API token.'];
        }

        return [['endpoint' => rtrim($endpoint, '/'), 'bucket' => (string) $request->input('bucket'), 'region' => (string) $request->input('region'),
            'prefix' => (string) $request->input('prefix'), 'access_key_id' => $key, 'secret_access_key' => $secret], null];
    }

    /**
     * @param  array{steps: list<array{name: string, ok: bool, duration_ms: int}>, bytes: int, duration_ms: int}  $result
     */
    private static function summary(array $result): string
    {
        return sprintf('a %d KiB test object was written, read back with a matching SHA-256, listed and deleted in %.1f s.',
            intdiv($result['bytes'], 1024), $result['duration_ms'] / 1000);
    }

    /**
     * The recovery key page, rendered directly (never stored in the session) and not cached.
     */
    private function recoveryKey(BackupStorage $storage, bool $new): Response
    {
        return response()->view('settings.recovery-key', ['identity' => (string) $storage->identity, 'recipient' => (string) $storage->recipient, 'new' => $new,
            'confirmed' => $storage->key_confirmed_at !== null])->header('Cache-Control', 'no-store, private');
    }
}
