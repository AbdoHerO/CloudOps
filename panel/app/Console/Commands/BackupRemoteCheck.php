<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Backups\RemoteBackups;
use App\Models\BackupStorage;
use Illuminate\Console\Command;

/**
 * An end-to-end check of the off-server backups with the settings saved in the panel (D-23):
 * the real connection test, a deliberately wrong secret refused, a real backup of a website
 * copied (encrypted), listed, downloaded, decrypted and checked. With --restore, on a disposable
 * test website only, the local copy is deleted, brought back from R2 and restored. The copies it
 * made in R2 are deleted at the end. It never prints a credential.
 */
final class BackupRemoteCheck extends Command
{
    protected $signature = 'cloudops:backup:remote-check {slug : the website to back up} {--restore : bring the copy back and restore it (test websites only)} {--keep : keep the copy in R2}';

    protected $description = 'Check the off-server backups end to end with the saved settings (never prints a credential)';

    private int $failed = 0;

    public function handle(Agent $agent): int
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
        $this->step('listed in R2 as complete', function () use ($agent, $remote, $slug, $backupId): string {
            $list = $agent->remoteList($remote, $slug);
            foreach ($list['objects'] as $o) {
                if ($o['id'] === $backupId && $o['complete'] === true) {
                    return "{$list['usage']['objects']} objects, ".RemoteBackups::size($list['usage']['bytes']).' under the prefix';
                }
            }
            throw new \RuntimeException('not listed as complete');
        });
        $this->step('downloaded, decrypted, every checksum matches (nothing written)', function () use ($agent, $remote, $storage, $slug, $backupId): string {
            $o = $agent->remoteVerify($remote, (string) $storage->identity, $slug, $backupId);

            return RemoteBackups::size((int) $o['size_bytes']).' verified';
        });

        if ($this->option('restore')) {
            $this->step('the local copy deleted, brought back from R2 (checked)', function () use ($agent, $remote, $storage, $slug, $backupId): string {
                $agent->deleteBackup($slug, $backupId, $slug);
                $b = $agent->remoteFetch($remote, (string) $storage->identity, $slug, $backupId);

                return "local backup {$b['id']} again, ".RemoteBackups::size((int) $b['size_bytes']);
            });
            $this->step('restored into the test website (a safety backup first)', function () use ($agent, $slug, $backupId): string {
                $r = $agent->restoreBackup($slug, $backupId, $slug);

                return 'database '.($r['database'] ? 'yes' : 'no').', files '.($r['files'] ? 'yes' : 'no').', safety backup '.($r['safety_backup'] ?? '—');
            });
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
