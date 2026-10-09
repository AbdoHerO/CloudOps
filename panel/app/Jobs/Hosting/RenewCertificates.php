<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Agent\Agent;
use App\Http\Controllers\TlsController;
use App\Models\HostingJob;

/**
 * Checks every certificate now (what the daily timer does): renews what is due, issues what is
 * missing and brings the websites up to date. A renewed certificate is tested before use.
 */
final class RenewCertificates implements JobHandler
{
    public function __construct(private readonly Agent $agent) {}

    public function handle(HostingJob $job): array
    {
        $job->advance('Checking every certificate', 30);
        $run = $this->agent->renewCertificates();

        return ['failed' => $run['failed'], 'summary' => TlsController::summary($run)];
    }

    public function failureContext(HostingJob $job): string
    {
        return 'The certificates could not be checked';
    }

    public function summary(HostingJob $job, array $result): string
    {
        return 'Certificates checked: '.$result['summary'];
    }
}
