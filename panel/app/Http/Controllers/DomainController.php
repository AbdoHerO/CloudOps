<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Domains\DnsCheck;
use App\Domains\Hostnames;
use App\Models\Application;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * An application's domains: the primary (first) and the additional hostnames, the DNS record
 * each needs and where it points now. Every change goes through app.hostnames.set: the agent
 * refuses a hostname something else on the server serves, and keeps the previous site when
 * nginx -t fails.
 */
final class DomainController
{
    public function index(Application $application, Agent $agent, DnsCheck $dns): View
    {
        $application->load('hostnames');
        $publicIp = (string) config('cloudops.server.public_ip', '');
        $record = null;
        $https = [];
        $agentError = null;
        try {
            $record = $agent->application($application->slug);
            foreach ($agent->tlsStatus()['hostnames'] as $h) {
                if ($h['slug'] === $application->slug) {
                    $https[$h['hostname']] = $h;
                }
            }
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }
        $checks = [];
        foreach ($this->ordered($application) as $hostname) {
            $checks[$hostname] = $dns->check($hostname, $publicIp);
        }

        return view('applications.domains', [
            'application' => $application,
            'tab' => 'domains',
            'hostnames' => $this->ordered($application),
            'checks' => $checks,
            'publicIp' => $publicIp,
            'tls' => is_array($record['tls'] ?? null) ? $record['tls'] : [],
            'https' => $https,
            'agentError' => $agentError,
        ]);
    }

    public function store(Request $request, Application $application, Hostnames $hostnames): RedirectResponse
    {
        /** @var array{hostname: string} $data */
        $data = $request->validate(['hostname' => ['required', 'string', 'max:253', 'regex:'.ApplicationController::HOSTNAME]],
            ['hostname.regex' => 'Enter a lower-case hostname such as www.shop.example.com.']);

        $error = $hostnames->attach($application, $data['hostname']);

        return $this->done($application, $error, $hostnames->notes !== [] ? "{$data['hostname']} added. ".implode(' ', $hostnames->notes)
            : "{$data['hostname']} added. Point its DNS at this server.");
    }

    public function destroy(Request $request, Application $application, Hostnames $hostnames): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');

        $error = $hostnames->detach($application, $hostname);

        return $this->done($application, $error, "{$hostname} removed; Nginx no longer serves it for this application.".($hostnames->notes === [] ? '' : ' '.implode(' ', $hostnames->notes)));
    }

    public function primary(Request $request, Application $application, Hostnames $hostnames): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');

        return $this->done($application, $hostnames->makePrimary($application, $hostname),
            "{$hostname} is now the primary domain (APP_URL follows when it named the previous primary).");
    }

    /**
     * @return list<string> the primary first
     */
    private function ordered(Application $application): array
    {
        return $application->hostnames->sortBy([['is_primary', 'desc'], ['id', 'asc']])->pluck('hostname')->values()->all();
    }

    private function done(Application $application, ?string $error, string $status): RedirectResponse
    {
        return $error !== null
            ? back()->withErrors(['hostname' => $error])
            : redirect()->route('domains.index', $application)->with('status', $status);
    }
}
