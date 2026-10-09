<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Agent\Agent;
use App\Models\HostingJob;
use RuntimeException;

/**
 * HTTPS for one address of a website: the agent issues (or reuses) a certificate covering it.
 */
final class IssueCertificate implements JobHandler
{
    public function __construct(private readonly Agent $agent) {}

    public function handle(HostingJob $job): array
    {
        $application = $job->application ?? throw new RuntimeException('the website no longer exists');
        $hostname = (string) ($job->params['hostname'] ?? '');
        $job->advance("Issuing a certificate for {$hostname}", 30);
        $r = $this->agent->issueCertificate($application->slug, $hostname);

        return ['hostname' => $r['hostname'], 'not_after' => $r['not_after']];
    }

    public function failureContext(HostingJob $job): string
    {
        return "HTTPS could not be enabled for {$job->resource}";
    }

    public function summary(HostingJob $job, array $result): string
    {
        return "{$result['hostname']} is served over HTTPS (certificate valid until ".substr((string) $result['not_after'], 0, 10).').';
    }
}
