<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Deployment;
use App\Monitoring\ConflictScanner;
use App\Support\Access;
use Illuminate\Contracts\View\View;

final class DashboardController
{
    public function __invoke(Agent $agent, ConflictScanner $scanner): View
    {
        $host = null;
        $agentError = null;
        $findings = null;
        $capacity = null;
        // The server's health, capacity and certificates are the administrator's; a member sees their websites.
        $admin = Access::user()->is_admin;
        try {
            if ($admin) {
                $host = $agent->prerequisites();
                $findings = $scanner->scan();
            }
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        $tls = null;
        if ($host !== null) {
            try {
                $capacity = $agent->capacity();
                $tls = $agent->tlsStatus();
            } catch (AgentException) {
                // Shown as unavailable; the server checks above still stand.
            }
        }

        return view('dashboard', [
            'host' => $host,
            'capacity' => $capacity,
            'tls' => $tls,
            'findings' => $findings,
            'agentError' => $agentError,
            'applications' => Access::websites()->with(['hostnames', 'healthChecks' => fn ($q) => $q->latest('checked_at')->limit(1),
                'deployments' => fn ($q) => $q->latest('id')->limit(1)])->orderBy('slug')->get(),
            'deployments' => Deployment::query()->with('application')->whereIn('application_id', Access::websites()->select('id'))->latest('id')->limit(10)->get(),
        ]);
    }
}
