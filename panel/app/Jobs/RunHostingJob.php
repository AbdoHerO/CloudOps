<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Agent\Exceptions\AgentException;
use App\Jobs\Hosting\HostingJobs;
use App\Models\AuditEvent;
use App\Models\HostingJob;
use App\Support\Activity;
use App\Support\Actor;
use App\Support\FriendlyError;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one hosting job: claims it (queued -> running), lets its handler work and report stages,
 * then records the outcome. A job cancelled before it started is skipped. Agent calls made by
 * the handler are audited under the person who asked for the job.
 */
final class RunHostingJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1900;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $jobId) {}

    public function handle(HostingJobs $jobs): void
    {
        $claimed = HostingJob::query()->whereKey($this->jobId)->where('status', 'queued')
            ->update(['status' => 'running', 'started_at' => now(), 'stage' => 'Starting', 'progress' => 0]);
        if ($claimed === 0) {
            return;
        }
        $job = HostingJob::query()->findOrFail($this->jobId);
        $handler = $jobs->handler($job->type);
        Actor::actingAs($job->requested_by, function () use ($job, $handler) {
            try {
                $result = $handler->handle($job);
                $job->update(['status' => 'successful', 'finished_at' => now(), 'progress' => 100,
                    'stage' => mb_substr($handler->summary($job, $result), 0, 160), 'result' => $result]);
                AuditEvent::record($job->requested_by, "job.{$job->type}", 'ok');
                Activity::log("job.{$job->type}", $handler->summary($job, $result), $job->application);
            } catch (Throwable $e) {
                [$plain, $detail] = FriendlyError::describe($e, $handler->failureContext($job));
                $job->update(['status' => 'failed', 'finished_at' => now(), 'error' => mb_substr($plain, 0, 500), 'error_detail' => $detail]);
                AuditEvent::record($job->requested_by, "job.{$job->type}", 'failed');
                Activity::log("job.{$job->type}", $plain, $job->application, 'failed');
                if (! $e instanceof AgentException) {
                    report($e);
                }
            }
        });
    }

    public function failed(?Throwable $e): void
    {
        HostingJob::query()->whereKey($this->jobId)->whereIn('status', HostingJob::ACTIVE)->update([
            'status' => 'failed', 'finished_at' => now(), 'error' => 'The job stopped before it finished (the panel worker was interrupted).',
        ]);
    }
}
