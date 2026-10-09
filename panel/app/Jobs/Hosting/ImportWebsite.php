<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Agent\Agent;
use App\Deployments\Deployer;
use App\Files\Transfers;
use App\Models\HostingJob;
use RuntimeException;

/**
 * Turns an uploaded ZIP into a running website (the website itself was created just before):
 * the archive goes into the website's source folder, is checked and extracted there by the
 * agent (as the website's user), is recognised again, and the first deployment is queued. The
 * deployment then installs dependencies, checks the website and puts it online, with rollback.
 */
final class ImportWebsite implements JobHandler
{
    public function __construct(private readonly Agent $agent, private readonly Transfers $transfers, private readonly Deployer $deployer) {}

    public function handle(HostingJob $job): array
    {
        $application = $job->application ?? throw new RuntimeException('the website no longer exists');
        $p = $job->params ?? [];
        $slug = $application->slug;
        $transfer = (string) $p['transfer'];
        $archive = '.cloudops-import-'.substr($transfer, 0, 8).'.zip'; // hidden in the File Manager while it exists

        $job->advance('Sending the archive to the website', 10);
        try {
            $this->agent->files('upload', $slug, 'source', ['path' => $archive, 'transfer' => $transfer, 'overwrite' => true, 'parents' => true]);
        } finally {
            $this->transfers->delete($transfer);
        }

        $job->advance('Checking and extracting the files', 30);
        try {
            $extracted = $this->agent->files('extract', $slug, 'source', ['path' => $archive, 'to' => '', 'strip_root' => true, 'parents' => true]);
        } finally {
            $this->agent->files('delete', $slug, 'source', ['paths' => [$archive]]);
        }

        $job->advance('Recognising the website', 60);
        $found = $this->agent->files('detect', $slug, 'source', ['path' => '']);
        if ($application->type === 'laravel' && $found['type'] !== 'laravel') {
            throw new RuntimeException('the extracted files are not a Laravel application (artisan, composer.json requiring laravel/framework and public/index.php are needed)');
        }
        if ($found['type'] === 'unknown') {
            throw new RuntimeException('no index.php or index.html was found: the website has no entry page');
        }

        $job->advance('Starting the first deployment', 85);
        $deployment = $this->deployer->queue($application, 'manual', $job->requested_by, null, (bool) ($p['migrate'] ?? false));

        return ['files' => (int) $extracted['files'], 'skipped' => count($extracted['skipped'] ?? []), 'type' => $found['type'], 'deployment_id' => $deployment->id];
    }

    public function failureContext(HostingJob $job): string
    {
        return 'The website could not be imported';
    }

    public function summary(HostingJob $job, array $result): string
    {
        return sprintf('%d file(s) in place%s; the first deployment (#%d) is installing and checking the website.', $result['files'],
            $result['skipped'] > 0 ? " ({$result['skipped']} protected file(s) or link(s) left out)" : '', $result['deployment_id']);
    }
}
