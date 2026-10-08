<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\Provisioner;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Support\Actor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Applications: list, create, show, delete. Everything that touches the server goes through the
 * agent, which validates again and refuses what CloudOps does not own.
 */
final class ApplicationController
{
    public function index(): View
    {
        return view('applications.index', [
            'applications' => Application::query()->with(['hostnames', 'deployments' => fn ($q) => $q->latest('id')->limit(1)])->orderBy('slug')->get(),
        ]);
    }

    public function create(): View
    {
        return view('applications.create');
    }

    public function store(Request $request, Provisioner $provisioner): RedirectResponse
    {
        /** @var array{slug: string, type: string, php_version: string, hostnames: string, repository_url: string, branch: string} $data */
        $data = $request->validate([
            'slug' => ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,24}[a-z0-9]$/'],
            'type' => ['required', 'in:laravel,php'],
            'php_version' => ['required', 'in:8.3'],
            'hostnames' => ['required', 'string', 'max:2000'],
            'repository_url' => ['required', 'string', 'max:300'],
            'branch' => ['required', 'string', 'max:100'],
        ]);
        $hostnames = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $data['hostnames']) ?: [])));
        try {
            $created = $provisioner->create($data['slug'], $data['type'], $data['php_version'], $hostnames, $data['repository_url'], $data['branch']);
        } catch (AgentError $e) {
            return back()->withInput()->withErrors(['slug' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withInput()->withErrors(['slug' => $e->getMessage()]);
        }

        return redirect()->route('applications.show', $created['application'])
            ->with('status', "Application {$data['slug']} created. Add the deploy key below to the repository, then deploy.");
    }

    public function show(Application $application, Agent $agent): View
    {
        $application->load('hostnames');
        $releases = null;
        $deployKey = null;
        $database = null;
        $workers = null;
        $backups = null;
        $record = null;
        $agentError = null;
        try {
            $releases = $agent->deployments($application->slug, 10);
            $deployKey = $agent->deployKey($application->slug);
            $database = $agent->databaseStatus($application->slug);
            $workers = $agent->workerStatus($application->slug);
            $backups = $agent->backups($application->slug);
            $record = $agent->application($application->slug);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.show', [
            'application' => $application,
            'deployments' => $application->deployments()->latest('id')->limit(20)->get(),
            'releases' => $releases,
            'deployKey' => $deployKey,
            'database' => $database,
            'workers' => $workers,
            'backups' => $backups,
            'tls' => is_array($record['tls'] ?? null) ? $record['tls'] : [],
            'backupRuns' => $application->backupRuns()->latest('id')->limit(5)->get(),
            'health' => $application->healthChecks()->latest('checked_at')->first(),
            'agentError' => $agentError,
            'webhookBase' => rtrim((string) config('app.url'), '/'),
        ]);
    }

    public function destroy(Request $request, Application $application, Provisioner $provisioner): RedirectResponse
    {
        /** @var array{confirm: string} $data */
        $data = $request->validate(['confirm' => ['required', 'string']]);
        if ($data['confirm'] !== $application->slug) {
            return back()->withErrors(['confirm' => 'Type the application name exactly to delete it.']);
        }
        try {
            $provisioner->delete($application->slug, $data['confirm']);
        } catch (AgentError $e) {
            return back()->withErrors(['confirm' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }
        AuditEvent::record(Actor::current(), 'panel.application.delete', 'ok');

        return redirect()->route('applications.index')->with('status', "Application {$application->slug} deleted.");
    }
}
