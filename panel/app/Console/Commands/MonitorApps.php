<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Application;
use App\Models\HealthCheck;
use App\Monitoring\Monitor;
use Illuminate\Console\Command;

/**
 * Check every application once (scheduled every five minutes) and keep two days of results.
 */
final class MonitorApps extends Command
{
    protected $signature = 'cloudops:monitor';

    protected $description = 'Check the health of every application (health path through Nginx, queue workers)';

    public function handle(Monitor $monitor): int
    {
        // A suspended website answers 503 on purpose: it is not checked (nor reported unhealthy).
        foreach (Application::query()->whereNull('suspended_at')->orderBy('slug')->get() as $app) {
            $c = $monitor->check($app);
            $this->line(sprintf('%-28s %s  http %s  %s ms  workers %d/%d  %s', $app->slug, $c->healthy ? 'healthy  ' : 'UNHEALTHY',
                $c->http_status ?? '-', $c->response_ms ?? '-', $c->workers_active, $c->workers_expected, $c->detail ?? ''));
        }
        HealthCheck::query()->where('checked_at', '<', now()->subDays(2))->delete();

        return self::SUCCESS;
    }
}
