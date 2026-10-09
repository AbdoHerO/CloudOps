<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Backups\RecoveryKeys;
use App\Backups\RemoteBackups;
use App\Models\Application;
use App\Models\BackupKey;
use App\Models\BackupStorage;
use App\Support\Actor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * An end-to-end check of the off-server backups with the settings saved in the panel (D-23):
 * the real connection test, a deliberately wrong secret refused, a real backup of a website
 * copied (encrypted), listed, downloaded, decrypted and checked. With --restore, on a disposable
 * test website only, the local copy is deleted, brought back from R2 and restored; then a
 * new-recovery-key drill runs inside a database transaction that is always rolled back: a new key
 * is made, proven and put in use, a copy is made with it, and both the copy made before (with the
 * previous key) and the one made after (with the new key) are brought back and restored. The
 * saved keys are checked unchanged afterwards. The copies it made in R2 are deleted at the end.
 * It never prints a credential or a key.
 */
final class BackupRemoteCheck extends Command
{
    protected $signature = 'cloudops:backup:remote-check {slug : the website to back up} {--restore : bring the copy back, restore it, and run the new-key drill (test websites only)} {--keep : keep the copy in R2}';

    protected $description = 'Check the off-server backups end to end with the saved settings (never prints a credential)';

    private int $failed = 0;

    public function handle(Agent $agent, RemoteBackups $remoteBackups, RecoveryKeys $keys): int
    {
        $slug = (string) $this->argument('slug');
        $storage = BackupStorage::current();
        if (! $storage->isConfigured() || ! $storage->hasKey()) {
            $this->error('Off-server storage or its key is not set up (Settings → Backup storage).');

            return self::FAILURE;
        }
        if ($this->option('restore') && ! str_starts_with($slug, 'test-') && ! str_starts_with($slug, 'it-')) {
            $this->error('--restore replaces the website\'s data: it runs on test websites only (test-*, it-*).');

            return self::FAILURE;
        }
        $application = Application::query()->where('slug', $slug)->first();
        if ($application === null) {
            $this->error("No website {$slug} in the panel.");

            return self::FAILURE;
        }
        $remote = $storage->params();
        $this->line("Bucket {$storage->bucket}, prefix {$storage->prefix}, key …{$storage->access_key_hint}");

        $this->step('connection test (write, read and compare, list, delete a test object)', function () use ($agent, $remote): string {
            $r = $agent->remoteTest($remote);

            return sprintf('%d steps in %d ms', count($r['steps']), $r['duration_ms']);
        });
        $this->step('a wrong secret is refused, and the saved settings are unchanged', function () use ($agent, $remote, $storage): string {
            $wrong = $remote;
            $wrong['secret_access_key'] = strrev($remote['secret_access_key']);
            try {
                $agent->remoteTest($wrong);
            } catch (AgentError $e) {
                if ($e->errorCode === 'precondition_failed' && ! str_contains($e->getMessage(), $remote['secret_access_key'])) {
                    return $storage->fresh()?->secret_access_key === $remote['secret_access_key'] ? 'refused: '.$e->getMessage() : throw new \RuntimeException('the saved secret changed');
                }
                throw $e;
            }
            throw new \RuntimeException('a wrong secret was accepted');
        });

        $backupId = null;
        $this->step("a backup of {$slug}", function () use ($agent, $slug, &$backupId): string {
            $b = $agent->runBackup($slug);
            $backupId = (string) $b['id'];

            return "{$backupId}, ".RemoteBackups::size((int) $b['size_bytes']);
        });
        if ($backupId === null) {
            return $this->finish();
        }
        $this->step('copied to R2, encrypted on the server', function () use ($agent, $remote, $storage, $slug, $backupId): string {
            $o = $agent->remoteUpload($remote, (string) $storage->recipient, $slug, $backupId);

            return "{$o['key']}, ".RemoteBackups::size((int) $o['size_bytes']).', sha256 '.substr((string) $o['sha256'], 0, 12).'…';
        });
        $this->step('listed in R2 as complete, naming the key that opens it', function () use ($agent, $remote, $storage, $slug, $backupId): string {
            $list = $agent->remoteList($remote, $slug);
            foreach ($list['objects'] as $o) {
                if ($o['id'] === $backupId && $o['complete'] === true) {
                    if (($o['recipient'] ?? $storage->recipient) !== $storage->recipient) {
                        throw new \RuntimeException('it names another key than the current one');
                    }

                    return "{$list['usage']['objects']} objects, ".RemoteBackups::size($list['usage']['bytes']).' under the prefix';
                }
            }
            throw new \RuntimeException('not listed as complete');
        });
        $this->step('downloaded, decrypted, every checksum matches (nothing written)', function () use ($remoteBackups, $application, $backupId): string {
            $o = $remoteBackups->verify($application, $backupId);

            return RemoteBackups::size((int) $o['size_bytes']).' verified';
        });

        if ($this->option('restore')) {
            $this->step('the local copy deleted, brought back from R2 (checked)', function () use ($agent, $remoteBackups, $application, $slug, $backupId): string {
                $agent->deleteBackup($slug, $backupId, $slug);
                $b = $remoteBackups->fetch($application, $backupId);

                return "local backup {$b['id']} again, ".RemoteBackups::size((int) $b['size_bytes']);
            });
            $this->step('restored into the test website (a safety backup first)', function () use ($agent, $slug, $backupId): string {
                $r = $agent->restoreBackup($slug, $backupId, $slug);

                return 'database '.($r['database'] ? 'yes' : 'no').', files '.($r['files'] ? 'yes' : 'no').', safety backup '.($r['safety_backup'] ?? '—');
            });
            $this->newKeyDrill($agent, $remoteBackups, $keys, $application, $backupId);
        }

        if (! $this->option('keep')) {
            $this->step('the copy made by this check deleted from R2', function () use ($agent, $remote, $slug, $backupId): string {
                $agent->remoteDelete($remote, $slug, $backupId);
                foreach ($agent->remoteList($remote, $slug)['objects'] as $o) {
                    if ($o['id'] === $backupId) {
                        throw new \RuntimeException('still listed');
                    }
                }

                return 'gone';
            });
        }

        return $this->finish();
    }

    /**
     * A new recovery key, end to end, inside a database transaction that is always rolled back:
     * the saved keys are exactly as before afterwards, whatever happens (MySQL also rolls back if
     * this process dies). The copy made with the drill's key is deleted from R2 before the rollback.
     */
    private function newKeyDrill(Agent $agent, RemoteBackups $remoteBackups, RecoveryKeys $keys, Application $application, string $before): void
    {
        $slug = $application->slug;
        $saved = BackupStorage::current();
        $was = [(string) $saved->recipient, hash('sha256', (string) $saved->identity), (string) $saved->pending_recipient, BackupKey::query()->count()];
        $after = null;
        DB::beginTransaction();
        try {
            $this->step('new-key drill: a new recovery key made, proven through the bucket and put in use (rolled back afterwards)', function () use ($keys): string {
                $keys->make(BackupStorage::current());
                $done = $keys->activate(BackupStorage::current());

                return "the previous key kept for {$done['previous_copies']} ".($done['previous_copies'] === 1 ? 'copy' : 'copies');
            });
            $this->step('new-key drill: a backup copied with the new key', function () use ($agent, $remoteBackups, $application, $slug, $was, &$after): string {
                $b = $agent->runBackup($slug);
                $run = $application->backupRuns()->create(['kind' => 'backup', 'status' => 'successful', 'backup_id' => (string) $b['id'],
                    'requested_by' => Actor::current(), 'message' => 'new-key drill', 'finished_at' => now()]);
                $remoteBackups->upload($run);
                $run->refresh();
                if ($run->remote_status !== 'uploaded') {
                    throw new \RuntimeException('not copied: '.$run->remote_message);
                }
                $after = (string) $b['id'];
                $current = (string) BackupStorage::current()->recipient;
                foreach ($agent->remoteList(BackupStorage::current()->params(), $slug)['objects'] as $o) {
                    if ($o['id'] === $after && ($o['recipient'] ?? '') === $current && $current !== $was[0]) {
                        return "{$after}, encrypted to the new key";
                    }
                }
                throw new \RuntimeException('the copy does not name the new key');
            });
            foreach (['before' => [$before, 'the previous'], 'after' => [$after, 'the new']] as $which => [$id, $key]) {
                $this->step("new-key drill: the copy made {$which} the new key brought back with {$key} key and restored", function () use ($agent, $remoteBackups, $application, $slug, $id): string {
                    if ($id === null) {
                        throw new \RuntimeException('no copy to bring back');
                    }
                    $agent->deleteBackup($slug, $id, $slug);
                    $remoteBackups->fetch($application, $id);
                    $r = $agent->restoreBackup($slug, $id, $slug);

                    return "{$id}: database ".($r['database'] ? 'yes' : 'no').', files '.($r['files'] ? 'yes' : 'no').', safety backup '.($r['safety_backup'] ?? '—');
                });
            }
        } finally {
            if ($after !== null) {
                try {
                    $agent->remoteDelete(BackupStorage::current()->params(), $slug, $after);
                } catch (AgentException) {
                    $this->line("  [FAIL] new-key drill: its copy {$after} could not be deleted from R2");
                    $this->failed++;
                }
            }
            DB::rollBack();
        }
        $this->step('the saved recovery key is unchanged after the drill (rolled back): same key, no previous or pending key added', function () use ($was): string {
            $now = BackupStorage::current();
            if ([(string) $now->recipient, hash('sha256', (string) $now->identity), (string) $now->pending_recipient, BackupKey::query()->count()] !== $was) {
                throw new \RuntimeException('the saved keys changed');
            }

            return 'unchanged';
        });
    }

    private function step(string $what, callable $run): void
    {
        try {
            $detail = $run();
            $this->line("  [pass] {$what}: {$detail}");
        } catch (AgentException $e) {
            $this->failed++;
            $this->line("  [FAIL] {$what}: ".RemoteBackups::safe($e));
        } catch (\RuntimeException $e) {
            $this->failed++;
            $this->line("  [FAIL] {$what}: {$e->getMessage()}");
        }
    }

    private function finish(): int
    {
        $this->line($this->failed === 0 ? 'Remote backup check: all passed' : "Remote backup check: {$this->failed} failed");

        return $this->failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
