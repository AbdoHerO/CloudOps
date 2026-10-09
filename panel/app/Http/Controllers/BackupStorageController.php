<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Backups\RecoveryKeys;
use App\Backups\RemoteBackups;
use App\Models\BackupKey;
use App\Models\BackupStorage;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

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
            'keptKeys' => BackupKey::query()->orderByDesc('retired_at')->orderByDesc('id')->get(),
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
        Activity::log('backup.storage', 'Showed the recovery key'.(BackupKey::query()->exists() ? ' and the previous keys kept' : ''));

        return $this->recoveryKey($storage, false);
    }

    /**
     * Take back a recovery key typed in: as an older key (to read the copies made with it), or as
     * the current key (new copies use it; the key it replaces is kept). No key is ever discarded.
     */
    public function importKey(Request $request, RecoveryKeys $keys): RedirectResponse
    {
        $identity = trim((string) $request->input('identity'));
        if (preg_match('/^AGE-SECRET-KEY-1[0-9A-Z]{50,70}$/', $identity) !== 1) {
            return back()->withErrors(['identity' => 'Paste the recovery key as it was shown: one line starting with AGE-SECRET-KEY-1.']);
        }
        $storage = BackupStorage::current();
        $asCurrent = ! $storage->hasKey() || $request->input('use') === 'current';
        try {
            $message = $keys->import($storage, $identity, $asCurrent);
        } catch (RuntimeException $e) {
            return back()->withErrors(['identity' => $e->getMessage()]);
        }
        Activity::log('backup.storage', $asCurrent ? 'Took back a recovery key as the current key (any key it replaced is kept)' : 'Took back an older recovery key, to read the copies made with it');

        return redirect()->route('storage.show')->with('status', $message);
    }

    /**
     * Make a new recovery key, after the password. It is shown once, here, and waits as pending:
     * copies keep using the current key until the new one is confirmed and proven.
     */
    public function newKey(Request $request, RecoveryKeys $keys): RedirectResponse|Response
    {
        $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check((string) $request->input('password'), (string) Access::user()->getAuthPassword())) {
            Activity::log('backup.storage', 'A wrong password to make a new recovery key', null, 'failed');

            return back()->withErrors(['password_new' => 'That password is not right. Nothing was changed.']);
        }
        $storage = BackupStorage::current();
        try {
            $key = $keys->make($storage);
        } catch (RuntimeException $e) {
            return back()->withErrors(['storage' => $e->getMessage()]);
        }
        Activity::log('backup.storage', 'Made a new recovery key '.BackupKey::fingerprint($key['recipient']).' (not in use yet: it waits for confirmation)');

        return response()->view('settings.recovery-key', ['identity' => $key['identity'], 'recipient' => $key['recipient'], 'mode' => 'rotation',
            'confirmed' => false, 'kept' => collect(), 'previousCopies' => $storage->current_key_copies])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The owner stored the new recovery key: prove it, then make it the current one. A failure
     * changes nothing: the current key stays in use and the new one stays waiting.
     */
    public function activateKey(Request $request, RecoveryKeys $keys): RedirectResponse
    {
        $request->validate(['saved' => ['accepted']], ['saved.accepted' => 'Tick the box once the new recovery key is stored somewhere safe, away from this server.']);
        $storage = BackupStorage::current();
        $new = (string) $storage->pending_recipient;
        try {
            $done = $keys->activate($storage);
        } catch (RuntimeException $e) {
            Activity::log('backup.storage', 'The new recovery key was not put in use: '.$e->getMessage(), null, 'failed');

            return redirect()->route('storage.show')->withErrors(['storage' => $e->getMessage().' The current key stays in use.']);
        }
        $n = $done['previous_copies'];
        Activity::log('backup.storage', 'Put the new recovery key '.BackupKey::fingerprint($new).' in use after proving it through the bucket; the previous key '
            .BackupKey::fingerprint($done['previous'])." is kept for the {$n} ".($n === 1 ? 'copy' : 'copies').' made with it');

        return redirect()->route('storage.show')->with('status', 'The new recovery key is in use: new copies are encrypted to it. '
            .($n > 0 ? "The {$n} ".($n === 1 ? 'copy' : 'copies').' made with the previous key still open with the previous key only: CloudOps keeps it, encrypted, until the retention removes them. Keep your copy of it until then too.'
                : 'No copy in R2 needs the previous key; CloudOps keeps it until you forget it.'));
    }

    /** Throw away a new recovery key that was not confirmed (for example, one that was not stored). */
    public function discardKey(RecoveryKeys $keys): RedirectResponse
    {
        $storage = BackupStorage::current();
        if (! $storage->hasPendingKey()) {
            return redirect()->route('storage.show');
        }
        $keys->discard($storage);
        Activity::log('backup.storage', 'Discarded a new recovery key that was not put in use');

        return redirect()->route('storage.show')->with('status', 'The new recovery key was discarded. The current key stays in use.');
    }

    /**
     * Forget a kept previous key, after the password, only when no copy in R2 needs it.
     */
    public function forgetKey(Request $request, BackupKey $backupKey, RecoveryKeys $keys): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string']]);
        if (! Hash::check((string) $request->input('password'), (string) Access::user()->getAuthPassword())) {
            Activity::log('backup.storage', 'A wrong password to forget a previous recovery key', null, 'failed');

            return back()->withErrors(['password_forget' => 'That password is not right. The key is kept.']);
        }
        $fingerprint = BackupKey::fingerprint($backupKey->recipient);
        try {
            $keys->forget(BackupStorage::current(), $backupKey);
        } catch (RuntimeException $e) {
            return back()->withErrors(['storage' => $e->getMessage()]);
        }
        Activity::log('backup.storage', "Forgot the previous recovery key {$fingerprint}: no copy in R2 needed it");

        return redirect()->route('storage.show')->with('status', "The previous recovery key {$fingerprint} is forgotten: no copy in R2 needed it.");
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
        return response()->view('settings.recovery-key', ['identity' => (string) $storage->identity, 'recipient' => (string) $storage->recipient, 'mode' => $new ? 'first' : 'reveal',
            'confirmed' => $storage->key_confirmed_at !== null, 'kept' => $new ? collect() : BackupKey::query()->orderByDesc('retired_at')->orderByDesc('id')->get()])
            ->header('Cache-Control', 'no-store, private');
    }
}
