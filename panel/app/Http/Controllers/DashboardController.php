<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Models\Deployment;
use App\Monitoring\ConflictScanner;
use Illuminate\Contracts\View\View;

final class DashboardController
{
    public function __invoke(Agent $agent, ConflictScanner $scanner): View
    {
        $host = null;
        $agentError = null;
        $findings = null;
        $capacity = null;
        try {
            $host = $agent->prerequisites();
            $findings = $scanner->scan();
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
            'applications' => Application::query()->with(['hostnames', 'healthChecks' => fn ($q) => $q->latest('checked_at')->limit(1),
                'deployments' => fn ($q) => $q->latest('id')->limit(1)])->orderBy('slug')->get(),
            'deployments' => Deployment::query()->with('application')->latest('id')->limit(10)->get(),
        ]);
    }
}
