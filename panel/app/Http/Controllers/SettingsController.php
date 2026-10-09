<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings of an application: name, repository, branch, health path, migrations on webhook
 * deployments, and deletion. The source settings are the agent's (app.update); the next
 * deployment uses them.
 */
final class SettingsController
{
    public function edit(Application $application, Agent $agent): View
    {
        $record = null;
        $agentError = null;
        try {
            $record = $agent->application($application->slug);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.settings', [
            'application' => $application, 'tab' => 'settings', 'record' => $record, 'agentError' => $agentError,
        ]);
    }

    public function update(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        $git = ! $application->isUploaded();
        /** @var array{name?: ?string, repository_url?: string, branch?: string, health_path: string} $data */
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'repository_url' => $git ? ['required', 'string', 'max:300', 'regex:'.ApplicationController::GIT_URL, 'not_regex:/\.\./'] : ['prohibited'],
            'branch' => $git ? ['required', 'string', 'max:100', 'regex:'.ApplicationController::BRANCH, 'not_regex:/\.\./'] : ['prohibited'],
            'health_path' => ['required', 'string', 'max:200', 'regex:'.ApplicationController::HEALTH_PATH, 'not_regex:/\.\./'],
            'migrate_on_deploy' => ['nullable', 'boolean'],
        ], ['repository_url.regex' => 'The repository must be https://host/path or git@host:path, without credentials.']);

        $data['repository_url'] ??= $application->repository_url;
        $data['branch'] ??= $application->repository_branch;
        $source = $git && ($data['repository_url'] !== $application->repository_url || $data['branch'] !== $application->repository_branch);
        if ($source || $data['health_path'] !== $application->health_path) {
            try {
                $agent->updateApplication($application->slug,
                    $source ? ['url' => $data['repository_url'], 'branch' => $data['branch']] : null,
                    $data['health_path'] !== $application->health_path ? $data['health_path'] : null);
            } catch (AgentError $e) {
                return back()->withInput()->withErrors(['settings' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
            } catch (AgentException $e) {
                return back()->withInput()->withErrors(['settings' => $e->getMessage()]);
            }
        }
        $application->update([
            'name' => ($data['name'] ?? null) ?: null,
            'repository_url' => $data['repository_url'],
            'repository_branch' => $data['branch'],
            'health_path' => $data['health_path'],
            'migrate_on_deploy' => $request->boolean('migrate_on_deploy'),
        ]);

        Activity::log('website.settings', 'Changed the website settings'.($source ? ' (new source: '.$data['repository_url'].' '.$data['branch'].')' : ''), $application);

        return redirect()->route('settings.edit', $application)->with('status', 'Settings saved'.($source ? '; the next deployment uses the new source.' : '.'));
    }
}
