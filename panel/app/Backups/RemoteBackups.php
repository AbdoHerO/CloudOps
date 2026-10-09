<?php

declare(strict_types=1);

namespace App\Backups;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Models\BackupKey;
use App\Models\BackupRun;
use App\Models\BackupStorage;
use App\Support\Activity;
use App\Support\Actor;
use RuntimeException;

/**
 * Off-server copies of backups (D-23), in the owner's Cloudflare R2 bucket. The settings are read
 * fresh for every operation (BackupStorage::current()), so a changed or rotated key is used at
 * once. The agent encrypts each backup before it leaves the server. Nothing here deletes a
 * remote backup except the retention, and only within the configured prefix, by exact id.
 */
final class RemoteBackups
{
    public function __construct(private readonly Agent $agent) {}

    /**
     * Copy a finished local backup off the server and record the outcome on its run. A failure is
     * recorded, never raised: the local backup stands.
     */
    public function upload(BackupRun $run): void
    {
        $storage = BackupStorage::current();
        if (! $storage->canUpload() || $run->backup_id === null) {
            $run->update(['remote_status' => 'skipped', 'remote_message' => $storage->isConfigured() ? 'off-server copies are off' : 'no off-server storage']);

            return;
        }
        $application = $run->application;
        try {
            $object = $this->agent->remoteUpload($storage->params(), (string) $storage->recipient, $application->slug, $run->backup_id);
            $size = (int) $object['size_bytes'];
            $storage->countRequests(2 + intdiv($size, 64 << 20), 1);
            $run->update(['remote_status' => 'uploaded', 'remote_message' => 'copied to R2, encrypted',
                'remote_sha256' => (string) $object['sha256'], 'remote_size' => $size, 'remote_uploaded_at' => now()]);
            $storage->forceFill(['last_upload_at' => now(), 'last_error' => null])->save();
            Activity::log('backup.remote', "Copied the backup {$run->backup_id} off the server (R2, encrypted, ".self::size($size).')', $application);
            $this->prune($application, $storage);
        } catch (AgentException $e) {
            $message = self::safe($e);
            $run->update(['remote_status' => 'failed', 'remote_message' => mb_substr($message, 0, 500)]);
            $storage->forceFill(['last_error' => mb_substr("The copy of {$application->slug}'s backup {$run->backup_id} failed: {$message}", 0, 500)])->save();
            Activity::log('backup.remote', "The off-server copy of {$run->backup_id} failed: {$message}", $application, 'failed');
        }
    }

    /**
     * Copy an existing local backup (one taken before off-server copies were on, for example).
     */
    public function uploadExisting(Application $application, string $backupId): void
    {
        $run = $application->backupRuns()->where('kind', 'backup')->where('backup_id', $backupId)->latest('id')->first()
            ?? $application->backupRuns()->create(['kind' => 'backup', 'backup_id' => $backupId, 'status' => 'successful',
                'requested_by' => Actor::current(), 'message' => 'taken earlier', 'finished_at' => now()]);
        $this->upload($run);
        if ($run->fresh()?->remote_status !== 'uploaded') {
            throw new RuntimeException((string) $run->fresh()?->remote_message);
        }
    }

    /**
     * Keep the newest $retention complete remote backups of the website; delete the older ones,
     * one by one, by exact id. Nothing is deleted when the listing fails, and at least one copy
     * always stays.
     */
    public function prune(Application $application, ?BackupStorage $storage = null): int
    {
        $storage ??= BackupStorage::current();
        if (! $storage->canUpload()) {
            return 0;
        }
        try {
            $list = $this->agent->remoteList($storage->params(), $application->slug);
        } catch (AgentException) {
            return 0;
        }
        $storage->countRequests(1, count($list['objects']));
        $complete = array_values(array_filter($list['objects'], fn (array $o): bool => $o['complete'] === true && $o['slug'] === $application->slug));
        usort($complete, fn (array $a, array $b): int => strcmp((string) $b['id'], (string) $a['id']));
        $keep = max(1, $storage->retention);
        $deleted = 0;
        foreach (array_slice($complete, $keep) as $old) {
            try {
                $this->agent->remoteDelete($storage->params(), $application->slug, (string) $old['id']);
                $deleted++;
            } catch (AgentException) {
                break;
            }
        }
        if ($deleted > 0) {
            Activity::log('backup.remote', "Removed {$deleted} older off-server ".($deleted === 1 ? 'copy' : 'copies')." (keeping the newest {$keep})", $application);
        }

        return $deleted;
    }

    /**
     * Refresh what the prefix holds (objects, bytes). Errors leave the last numbers.
     */
    public function refreshUsage(BackupStorage $storage): void
    {
        if (! $storage->isConfigured() || $storage->connected_at === null) {
            return;
        }
        try {
            $list = $this->agent->remoteList($storage->params());
            $storage->countRequests(1 + intdiv($list['usage']['objects'], 1000), count($list['objects']));
            $storage->forceFill(['usage_bytes' => $list['usage']['bytes'], 'usage_objects' => $list['usage']['objects'], 'usage_checked_at' => now()])->save();
            self::recordKeyCounts($storage, $list['objects']);
        } catch (AgentException) {
            // the page says when the numbers were last read
        }
    }

    /**
     * How many copies each key opens: the current key, each kept previous key, and keys CloudOps
     * does not have. A copy whose metadata could not be read (no key named) is counted nowhere.
     *
     * @param  list<array<string, mixed>>  $objects  every copy under the prefix
     */
    public static function recordKeyCounts(BackupStorage $storage, array $objects): void
    {
        $counts = RecoveryKeys::countByKey($objects);
        $kept = BackupKey::query()->get();
        $known = $kept->pluck('recipient')->push((string) $storage->recipient)->all();
        foreach ($kept as $key) {
            $key->forceFill(['copies' => $counts[$key->recipient] ?? 0, 'copies_checked_at' => now()])->save();
        }
        $unknown = array_sum(array_filter($counts, fn (string $r): bool => ! in_array($r, $known, true), ARRAY_FILTER_USE_KEY));
        $storage->forceFill(['current_key_copies' => $counts[(string) $storage->recipient] ?? 0, 'unknown_key_copies' => $unknown])->save();
    }

    /**
     * Download, decrypt and check one copy, with the key it names, writing nothing.
     *
     * @return array<string, mixed> the copy
     */
    public function verify(Application $application, string $id): array
    {
        $storage = BackupStorage::current();
        $identity = $this->keyFor($application, $storage, $id);
        $object = $this->agent->remoteVerify($storage->params(), $identity, $application->slug, $id);
        $storage->countRequests(0, 2);

        return $object;
    }

    /**
     * Bring one copy back to this server as a local backup (checked), with the key it names.
     *
     * @return array<string, mixed> the local backup
     */
    public function fetch(Application $application, string $id): array
    {
        $storage = BackupStorage::current();
        $identity = $this->keyFor($application, $storage, $id);
        $backup = $this->agent->remoteFetch($storage->params(), $identity, $application->slug, $id);
        $storage->countRequests(0, 2);

        return $backup;
    }

    /**
     * The recovery key that opens one copy of the website: the copy's metadata names the public
     * key it was encrypted to, and the panel holds the current key and the kept previous ones.
     */
    private function keyFor(Application $application, BackupStorage $storage, string $id): string
    {
        if (! $storage->isConfigured() || ! $storage->hasKey()) {
            throw new RuntimeException('The off-server storage or the backup key is not set up.');
        }
        $list = $this->agent->remoteList($storage->params(), $application->slug);
        $storage->countRequests(1, count($list['objects']));
        foreach ($list['objects'] as $o) {
            if ($o['id'] !== $id || $o['slug'] !== $application->slug) {
                continue;
            }
            $identity = $storage->identityFor(isset($o['recipient']) ? (string) $o['recipient'] : null);
            if ($identity === null) {
                throw new RuntimeException('This copy was encrypted with a recovery key CloudOps does not have ('.BackupKey::fingerprint((string) $o['recipient'])
                    .'). Add that key in Settings → Backup storage → "Use a recovery key from before".');
            }

            return $identity;
        }

        throw new RuntimeException("There is no off-server copy {$id} of this website.");
    }

    /**
     * An agent refusal in plain words (the agent never passes on the provider's text).
     */
    public static function safe(AgentException $e): string
    {
        return $e instanceof AgentError ? ucfirst($e->getMessage()) : $e->getMessage();
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? sprintf('%.1f MiB', $bytes / 1048576) : sprintf('%.0f KiB', max(1, $bytes / 1024));
    }
}
