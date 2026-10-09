<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Models\HostingJob;

/**
 * One kind of hosting job. handle() reports its stages with $job->advance() and returns the
 * safe result to keep (never a secret); it throws to fail the job. failureContext() starts the
 * plain-language message shown when it fails ("The domain could not be secured").
 */
interface JobHandler
{
    /**
     * @return array<string, mixed>
     */
    public function handle(HostingJob $job): array;

    public function failureContext(HostingJob $job): string;

    /**
     * What the panel says once it succeeded.
     *
     * @param  array<string, mixed>  $result
     */
    public function summary(HostingJob $job, array $result): string;
}
