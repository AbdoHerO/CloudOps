<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Agent\Agent;
use App\Http\Controllers\TlsController;
use App\Models\HostingJob;

/**
 * Makes a domain a managed domain: the agent issues its certificate (the domain and *.domain)
 * with CloudOps' own Cloudflare token, then secures every website under it.
 */
final class SecureDomain implements JobHandler
{
    public function __construct(private readonly Agent $agent) {}

    public function handle(HostingJob $job): array
    {
        $zone = (string) ($job->params['zone'] ?? '');
        $job->advance("Issuing the certificate for {$zone} and *.{$zone}", 20);
        $run = $this->agent->addManagedDomain($zone);
        $job->advance('Securing the websites under it', 90);

        return ['zone' => $zone, 'failed' => $run['failed'], 'summary' => TlsController::summary($run)];
    }

    public function failureContext(HostingJob $job): string
    {
        return "{$job->resource} could not be secured";
    }

    public function summary(HostingJob $job, array $result): string
    {
        return "{$job->resource} is a managed domain: ".$result['summary'];
    }
}
