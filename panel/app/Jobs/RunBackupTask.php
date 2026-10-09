<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Backups\RemoteBackups;
use App\Deployments\Deployer;
use App\Models\BackupRun;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs a queued backup or restore through the agent and records the outcome. On the deployments
 * queue, so it never runs at the same time as a deployment of the same application.
 */
final class RunBackupTask implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1900;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $runId)
    {
        $this->onQueue('deployments');
    }

    public function handle(Agent $agent, ?RemoteBackups $remote = null): void
    {
        $remote ??= app(RemoteBackups::class);
        $claimed = BackupRun::query()->whereKey($this->runId)->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);
        if ($claimed === 0) {
            return;
        }
        $run = BackupRun::query()->with('application')->findOrFail($this->runId);
        $slug = $run->application->slug;
        try {
            if ($run->kind === 'backup') {
                $backup = $agent->runBackup($slug);
                $run->update(['status' => 'successful', 'backup_id' => $backup['id'], 'finished_at' => now(),
                    'message' => sprintf('%s, %.1f MiB, kept on this server', implode(' and ', array_keys(array_filter(['database' => $backup['database'], 'settings and storage' => $backup['files'], 'website files' => $backup['source'] ?? false]))), $backup['size_bytes'] / 1048576)]);
            } else {
                $r = $agent->restoreBackup($slug, (string) $run->backup_id, $slug);
                $republish = ($r['source'] ?? false) && $run->application->source === 'upload' && $run->application->suspended_at === null;
                $run->update(['status' => 'successful', 'finished_at' => now(),
                    'message' => 'restored: '.implode(' and ', array_keys(array_filter(['database' => $r['database'], 'settings and storage' => $r['files'], 'website files' => $r['source'] ?? false])))
                        .(isset($r['safety_backup']) ? "; the state before was saved first as backup {$r['safety_backup']}" : '')
                        .(isset($r['health']) ? "; health check: {$r['health']}" : '')
                        .($republish ? '; the restored website files are being published' : '')]);
                if ($republish) {
                    // An upload website serves the files published from source/: publish the restored ones.
                    $deployment = app(Deployer::class)->queue($run->application, 'manual', (string) ($run->requested_by ?? 'system'));
                    Actor::actingAs($run->requested_by, fn () => Activity::log('deploy.start', "Started deployment #{$deployment->id} to publish the restored website files", $run->application));
                }
            }
        } catch (AgentError $e) {
            $run->update(['status' => 'failed', 'finished_at' => now(), 'message' => mb_substr("{$e->errorCode}: {$e->getMessage()}", 0, 500)]);
        } catch (AgentException $e) {
            $run->update(['status' => 'failed', 'finished_at' => now(), 'message' => mb_substr($e->getMessage(), 0, 500)]);
        }
        $run->refresh();
        if ($run->kind === 'backup' && $run->status === 'successful') {
            // The off-server copy (D-23), when it is set up: a failure is recorded on the run, the
            // local backup stands either way.
            Actor::actingAs($run->requested_by, fn () => $remote->upload($run));
            $run->refresh();
        }
        Actor::actingAs($run->requested_by, fn () => Activity::log($run->kind === 'restore' ? 'backup.restored' : 'backup.done',
            ($run->kind === 'restore' ? "Restore of {$run->backup_id}: " : 'Backup: ').$run->status.($run->message ? " ({$run->message})" : ''),
            $run->application, $run->status === 'successful' ? 'ok' : 'failed'));
    }

    public function failed(?Throwable $e): void
    {
        BackupRun::query()->whereKey($this->runId)->whereIn('status', ['pending', 'running'])->update([
            'status' => 'failed', 'finished_at' => now(), 'message' => 'the job stopped before the agent answered',
        ]);
    }
}
