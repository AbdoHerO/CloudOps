<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Jobs\Hosting\HostingJobs;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Support\Access;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * HTTPS: managed domains and their certificates. A managed domain gets one Cloudflare Origin CA
 * certificate for the domain and its first-level wildcard; every application hostname under it
 * is then served over HTTPS without a further step, and certificates renew automatically. The
 * keys and CloudOps' Cloudflare token stay on the server: the panel only sees names and dates.
 */
final class TlsController
{
    public function index(Agent $agent): View
    {
        $status = null;
        $agentError = null;
        try {
            $status = $agent->tlsStatus();
            if (! Access::user()->is_admin) {
                $status = self::onlyMine($status);
            }
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('https.index', ['status' => $status, 'agentError' => $agentError]);
    }

    /**
     * Securing a domain asks Cloudflare for a certificate: it runs as a hosting job.
     */
    public function storeZone(Request $request, HostingJobs $jobs): RedirectResponse
    {
        /** @var array{zone: string} $data */
        $data = $request->validate([
            'zone' => ['required', 'string', 'max:253', 'regex:'.ApplicationController::HOSTNAME],
        ], ['zone.regex' => 'Enter the domain in lower case, such as example.com.']);
        // A managed domain of the first hosting account (administrators only reach this form).
        Domain::query()->firstOrCreate(['name' => $data['zone']], ['hosting_account_id' => HostingAccount::main()->id, 'status' => 'verifying']);
        $job = $jobs->start('domain.secure', $data['zone'], ['zone' => $data['zone']]);

        return redirect()->route('jobs.show', $job);
    }

    /**
     * What a member sees: their websites' hostnames, the domains these are under and the
     * certificates that cover them. The rest of the server stays the administrator's.
     *
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private static function onlyMine(array $status): array
    {
        $mine = Access::websites()->pluck('slug')->all();
        /** @var list<array<string, mixed>> $hostnames */
        $hostnames = array_values(array_filter((array) $status['hostnames'], fn (array $h): bool => in_array($h['slug'], $mine, true)));
        $names = array_map(fn (array $h): string => (string) $h['hostname'], $hostnames);
        $zones = array_map(fn (array $h): string => (string) ($h['zone'] ?? ''), $hostnames);
        $covers = fn (string $name, string $host): bool => $name === $host
            || (str_starts_with($name, '*.') && str_contains($host, '.') && substr($host, strpos($host, '.') + 1) === substr($name, 2));
        $status['hostnames'] = $hostnames;
        $status['zones'] = array_values(array_intersect((array) $status['zones'], $zones));
        $status['certificates'] = array_values(array_filter((array) $status['certificates'], function (array $c) use ($names, $covers): bool {
            foreach ((array) $c['names'] as $name) {
                foreach ($names as $host) {
                    if ($covers((string) $name, $host)) {
                        return true;
                    }
                }
            }

            return false;
        }));
        $status['last_run'] = null;

        return $status;
    }

    public function renew(HostingJobs $jobs): RedirectResponse
    {
        $job = $jobs->start('certificates.renew', 'all certificates');

        return redirect()->route('jobs.show', $job);
    }

    /**
     * @param  array{failed: int, results: list<array<string, string>>}  $run
     */
    public static function summary(array $run): string
    {
        $count = array_count_values(array_map(fn (array $r): string => (string) $r['action'], $run['results']));
        $parts = [];
        foreach (['issued' => 'issued', 'renewed' => 'renewed', 'valid' => 'valid', 'site_updated' => 'site(s) updated', 'removed' => 'removed', 'failed' => 'failed', 'site_failed' => 'site(s) refused'] as $action => $label) {
            if (($count[$action] ?? 0) > 0) {
                $parts[] = "{$count[$action]} {$label}";
            }
        }

        return $parts === [] ? 'nothing to do.' : implode(', ', $parts).'.';
    }
}
