<?php

declare(strict_types=1);

namespace App\Monitoring;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Models\HealthCheck;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Application health: the health path through Nginx (with the application's Host header, on
 * 127.0.0.1 until Phase 8 gives the hostnames HTTPS), the state of its queue workers and, for a
 * Next.js website or a Node.js app, of its Node.js process.
 */
final class Monitor
{
    public function __construct(private readonly Agent $agent) {}

    public function check(Application $app): HealthCheck
    {
        $host = $app->hostnames()->where('is_primary', true)->value('hostname') ?? $app->hostnames()->value('hostname');
        $status = null;
        $ms = null;
        $detail = null;
        $start = hrtime(true);
        try {
            $response = Http::withHeaders(['Host' => (string) $host])->timeout(10)->withoutRedirecting()
                ->get(rtrim((string) config('cloudops.monitor.base_url'), '/').$app->health_path);
            $status = $response->status();
            // HTTPS hostname: port 80 only redirects. Check the HTTPS server on 127.0.0.1 with the
            // hostname as SNI (an Origin CA certificate is not publicly trusted: not verified).
            if (in_array($status, [301, 308], true) && str_starts_with((string) $response->header('Location'), "https://{$host}/")) {
                $status = Http::timeout(10)->withoutRedirecting()
                    ->withOptions(['verify' => false, 'curl' => [CURLOPT_RESOLVE => ["{$host}:443:127.0.0.1"]]])
                    ->get("https://{$host}{$app->health_path}")->status();
            }
            $ms = (int) ((hrtime(true) - $start) / 1_000_000);
        } catch (ConnectionException) {
            $detail = 'no answer within 10 s';
        }
        $httpOk = $status !== null && ($app->type === 'laravel' ? $status === 200 : $status >= 200 && $status < 400);

        $expected = 0;
        $active = 0;
        try {
            $workers = $this->agent->workerStatus($app->slug)['workers'];
            $expected = count($workers);
            $active = count(array_filter($workers, fn (array $w): bool => $w['active'] === 'active'));
        } catch (AgentException) {
            $detail ??= 'worker state unknown (agent unreachable)';
        }
        $processOk = true;
        if ($app->hasRuntime()) {
            try {
                $state = $this->agent->runtimeStatus($app->slug)['state'];
                $processOk = $state === 'running';
                if (! $processOk) {
                    $detail = $state === 'not_deployed' ? 'not deployed yet' : "the Node.js process is {$state} (see Logs → Node.js)";
                }
            } catch (AgentException) {
                $detail ??= 'process state unknown (agent unreachable)';
            }
        }
        if ($httpOk && $active < $expected) {
            $detail = "{$active} of {$expected} worker(s) active";
        } elseif (! $httpOk && $detail === null) {
            $detail = "health path answered {$status}";
        }

        return $app->healthChecks()->create([
            'healthy' => $httpOk && $active === $expected && $processOk, 'http_status' => $status, 'response_ms' => $ms,
            'workers_expected' => $expected, 'workers_active' => $active, 'detail' => $detail, 'checked_at' => now(),
        ]);
    }
}
