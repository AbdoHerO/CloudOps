<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Domains\DnsCheck;
use App\Models\Application;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    public function store(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        /** @var array{hostname: string} $data */
        $data = $request->validate(['hostname' => ['required', 'string', 'max:253', 'regex:'.ApplicationController::HOSTNAME]],
            ['hostname.regex' => 'Enter a lower-case hostname such as www.shop.example.com.']);
        $hostnames = $this->ordered($application);
        if (in_array($data['hostname'], $hostnames, true)) {
            return back()->withErrors(['hostname' => "{$data['hostname']} is already a domain of this application."]);
        }
        if (count($hostnames) >= 10) {
            return back()->withErrors(['hostname' => 'An application has at most 10 domains.']);
        }
        if (($taken = Access::hostnameTaken([$data['hostname']], $application)) !== null) {
            return back()->withErrors(['hostname' => $taken]);
        }

        return $this->apply($application, $agent, [...$hostnames, $data['hostname']], "{$data['hostname']} added. Point its DNS at this server.",
            ['domain.add', "Added the domain {$data['hostname']}"]);
    }

    public function destroy(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');
        $hostnames = $this->ordered($application);
        if (! in_array($hostname, $hostnames, true)) {
            return back()->withErrors(['hostname' => 'That is not a domain of this application.']);
        }
        if ($hostnames[0] === $hostname) {
            return back()->withErrors(['hostname' => 'The primary domain cannot be removed: make another domain primary first.']);
        }

        return $this->apply($application, $agent, array_values(array_diff($hostnames, [$hostname])), "{$hostname} removed; Nginx no longer serves it for this application.",
            ['domain.remove', "Removed the domain {$hostname}"]);
    }

    public function primary(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');
        $hostnames = $this->ordered($application);
        if (! in_array($hostname, $hostnames, true)) {
            return back()->withErrors(['hostname' => 'That is not a domain of this application.']);
        }

        return $this->apply($application, $agent, [$hostname, ...array_values(array_diff($hostnames, [$hostname]))],
            "{$hostname} is now the primary domain (APP_URL follows when it named the previous primary).", ['domain.primary', "Made {$hostname} the main domain"]);
    }

    /**
     * @return list<string> the primary first
     */
    private function ordered(Application $application): array
    {
        return $application->hostnames->sortBy([['is_primary', 'desc'], ['id', 'asc']])->pluck('hostname')->values()->all();
    }

    /**
     * @param  list<string>  $hostnames
     * @param  array{0: string, 1: string}  $log  the audit log action and summary
     */
    private function apply(Application $application, Agent $agent, array $hostnames, string $done, array $log): RedirectResponse
    {
        try {
            $record = $agent->setHostnames($application->slug, $hostnames);
        } catch (AgentError $e) {
            return back()->withErrors(['hostname' => Access::refusal($e)]);
        } catch (AgentException $e) {
            return back()->withErrors(['hostname' => $e->getMessage()]);
        }
        /** @var list<string> $applied */
        $applied = is_array($record['hostnames'] ?? null) ? array_values($record['hostnames']) : $hostnames;
        DB::transaction(function () use ($application, $applied): void {
            $application->hostnames()->whereNotIn('hostname', $applied)->delete();
            foreach ($applied as $i => $hostname) {
                $application->hostnames()->updateOrCreate(['hostname' => $hostname], ['is_primary' => $i === 0]);
            }
        });

        Activity::log($log[0], $log[1], $application);

        return redirect()->route('domains.index', $application)->with('status', $done);
    }
}
