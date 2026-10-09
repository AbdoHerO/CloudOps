<?php

declare(strict_types=1);

namespace App\Jobs\Hosting;

use App\Agent\Agent;
use App\Models\HostingJob;
use RuntimeException;

/**
 * File Manager operations that may touch thousands of files: copy, delete, archive, extract.
 * The agent runs each as the website's own user inside one area of the website.
 */
final class FileOperation implements JobHandler
{
    public function __construct(private readonly Agent $agent) {}

    public function handle(HostingJob $job): array
    {
        $application = $job->application ?? throw new RuntimeException('the website no longer exists');
        $p = $job->params ?? [];
        $area = (string) $p['area'];
        $op = substr($job->type, strlen('file.'));
        $count = count($p['paths'] ?? []);
        $job->advance(match ($op) {
            'copy' => "Copying {$count} item(s)",
            'delete' => "Deleting {$count} item(s)",
            'archive' => 'Creating '.basename((string) $p['to']),
            'extract' => 'Checking and extracting '.basename((string) $p['path']),
            default => 'Working',
        });
        $params = match ($op) {
            'copy' => ['paths' => $p['paths'], 'to' => $p['to']],
            'delete' => ['paths' => $p['paths']],
            'archive' => ['paths' => $p['paths'], 'to' => $p['to']],
            'extract' => ['path' => $p['path'], 'to' => $p['to'], 'overwrite' => (bool) $p['overwrite'], 'strip_root' => (bool) $p['strip_root'], 'parents' => true],
            default => throw new RuntimeException("unknown file operation {$op}"),
        };

        return $this->agent->files($op, $application->slug, $area, $params);
    }

    public function failureContext(HostingJob $job): string
    {
        return match ($job->type) {
            'file.copy' => 'The files could not be copied',
            'file.delete' => 'The files could not be deleted',
            'file.archive' => 'The archive could not be created',
            'file.extract' => 'The archive could not be extracted',
            default => 'The file operation failed',
        };
    }

    public function summary(HostingJob $job, array $result): string
    {
        return match ($job->type) {
            'file.copy' => count($result['copied'] ?? []).' item(s) copied'.(($result['skipped'] ?? 0) > 0 ? ", {$result['skipped']} protected file(s) or link(s) left out." : '.'),
            'file.delete' => count($result['deleted'] ?? []).' item(s) deleted.',
            'file.archive' => sprintf('%s created (%d entries, %.1f MiB).', $result['path'] ?? 'Archive', $result['entries'] ?? 0, ($result['size'] ?? 0) / 1048576),
            'file.extract' => sprintf('%d file(s) extracted into /%s', $result['files'] ?? 0, $result['to'] ?? '')
                .(count($result['skipped'] ?? []) > 0 ? '; '.count($result['skipped']).' left out (protected files, links).' : '.'),
            default => 'Done.',
        };
    }
}
