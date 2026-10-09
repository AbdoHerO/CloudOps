<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Jobs\RunHostingJob;
use App\Models\Application;
use App\Models\HostingJob;
use App\Support\Actor;
use InvalidArgumentException;

/**
 * Starts hosting jobs and knows their handlers. One job of a type runs at a time for the same
 * resource: asking again while it is queued or running returns the job already there.
 */
final class HostingJobs
{
    /** @var array<string, class-string<JobHandler>> */
    private const HANDLERS = [
        'domain.secure' => SecureDomain::class,
        'certificates.renew' => RenewCertificates::class,
        'certificate.issue' => IssueCertificate::class,
        'file.copy' => FileOperation::class,
        'file.delete' => FileOperation::class,
        'file.archive' => FileOperation::class,
        'file.extract' => FileOperation::class,
        'application.import' => ImportWebsite::class,
    ];

    /**
     * @param  array<string, mixed>  $params  safe metadata only (validated input, never a secret)
     */
    public function start(string $type, string $resource, array $params = [], ?Application $application = null): HostingJob
    {
        if (! isset(self::HANDLERS[$type])) {
            throw new InvalidArgumentException("unknown hosting job type {$type}");
        }
        $running = HostingJob::query()->active()->where('type', $type)->where('resource', $resource)->latest('id')->first();
        if ($running !== null) {
            return $running;
        }
        $job = HostingJob::query()->create([
            'application_id' => $application?->id, 'type' => $type, 'status' => 'queued', 'resource' => mb_substr($resource, 0, 255),
            'stage' => 'Waiting to start', 'params' => $params, 'requested_by' => Actor::current(),
        ]);
        RunHostingJob::dispatch($job->id);

        return $job;
    }

    public function handler(string $type): JobHandler
    {
        $class = self::HANDLERS[$type] ?? throw new InvalidArgumentException("unknown hosting job type {$type}");

        return app($class);
    }

    /**
     * Cancel a job that has not started. A running job is never interrupted: the server finishes
     * the operation in progress so that nothing is left half done.
     */
    public function cancel(HostingJob $job): bool
    {
        return HostingJob::query()->whereKey($job->id)->where('status', 'queued')
            ->update(['status' => 'cancelled', 'finished_at' => now(), 'stage' => 'Cancelled before it started']) === 1;
    }
}
