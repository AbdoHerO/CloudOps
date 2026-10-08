<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Agent\Agent;
use App\Models\Application;

/**
 * The periodic conflict scan (roadmap Phase 13): a hostname served by more than one Nginx
 * configuration (CloudForge's, hand-written, CloudOps'), an application hostname no longer served
 * by its CloudOps site, and the state of the CloudOps include and of Nginx itself.
 */
final class ConflictScanner
{
    public function __construct(private readonly Agent $agent) {}

    /**
     * @return list<string> findings; empty when everything is as CloudOps expects
     */
    public function scan(): array
    {
        $findings = [];
        $byHost = [];
        foreach ($this->agent->hostnames() as $entry) {
            $byHost[$entry['hostname']][] = $entry;
        }
        foreach ($byHost as $host => $entries) {
            // Several server blocks of one file (an HTTPS site's redirect and 443 servers) are one site.
            $files = array_values(array_unique(array_column($entries, 'file')));
            if (count($files) > 1) {
                $findings[] = "{$host} is served by more than one configuration: ".implode(', ', $files);
            }
        }
        foreach (Application::query()->with('hostnames')->orderBy('slug')->get() as $app) {
            foreach ($app->hostnames as $h) {
                $served = array_filter($byHost[$h->hostname] ?? [],
                    fn (array $e): bool => $e['owner'] === 'cloudops' && ($e['slug'] ?? null) === $app->slug);
                if ($served === []) {
                    $findings[] = "{$h->hostname} ({$app->slug}) is not served by its CloudOps site";
                }
            }
        }
        /** @var list<array{name: string, status: string, required: bool, detail: string}> $checks */
        $checks = $this->agent->prerequisites()['checks'] ?? [];
        foreach ($checks as $c) {
            if (in_array($c['name'], ['nginx.active', 'nginx.conf_d_included', 'nginx.cloudops_include'], true) && $c['status'] !== 'ok') {
                $findings[] = "{$c['name']}: {$c['detail']}";
            }
        }

        return $findings;
    }
}
