<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings of an application: name, repository, branch, health path, migrations on webhook
 * deployments, and deletion. The source settings are the agent's (app.update); the next
 * deployment uses them. A static website also has its public folder and single-page fallback
 * (applied at once), a Next.js website or a Node.js app its memory limit and a restart
 * (docs/NODE-RUNTIME.md).
 */
final class SettingsController
{
    /** The public folders of a static website (contracts: documentRoot). */
    public const STATIC_ROOTS = ['.', 'public', 'dist', 'out', 'build'];

    /** The memory limits of a Next.js website or a Node.js app, in MB (contracts: memory_mb). */
    public const MEMORY_CHOICES = [256, 512, 1024, 2048];

    public function edit(Application $application, Agent $agent): View
    {
        $record = null;
        $runtime = null;
        $agentError = null;
        try {
            $record = $agent->application($application->slug);
            $runtime = $application->hasRuntime() ? $agent->runtimeStatus($application->slug) : null;
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.settings', [
            'application' => $application, 'tab' => 'settings', 'record' => $record, 'runtime' => $runtime, 'agentError' => $agentError,
        ]);
    }

    /**
     * How the website is served: a static website's public folder and single-page fallback (the
     * site changes at once), the memory limit of a Next.js website or a Node.js app (it restarts
     * without downtime).
     */
    public function hosting(Request $request, Application $application, Agent $agent): RedirectResponse
    {
        abort_unless($application->isStatic() || $application->hasRuntime(), 404);
        if ($application->isStatic()) {
            /** @var array{document_root: string} $data */
            $data = $request->validate(['document_root' => ['required', 'in:'.implode(',', self::STATIC_ROOTS)], 'spa_fallback' => ['nullable', 'boolean']]);
            $options = ['document_root' => $data['document_root'], 'spa_fallback' => $request->boolean('spa_fallback')];
        } else {
            /** @var array{memory_mb: string} $data */
            $data = $request->validate(['memory_mb' => ['required', 'integer', 'in:'.implode(',', self::MEMORY_CHOICES)]]);
            $options = ['memory_mb' => (int) $data['memory_mb']];
        }
        try {
            $record = $agent->application($application->slug);
            $current = ['document_root' => $record['document_root'] ?? null, 'spa_fallback' => (bool) ($record['spa_fallback'] ?? false),
                'memory_mb' => is_array($record['runtime'] ?? null) ? (int) ($record['runtime']['memory_mb'] ?? 0) : null];
            $changed = array_filter($options, fn ($v, $k) => $current[$k] !== $v, ARRAY_FILTER_USE_BOTH);
            if ($changed === []) {
                return back()->with('status', 'Nothing changed.');
            }
            $updated = $agent->updateApplication($application->slug, null, null, $changed);
        } catch (AgentError $e) {
            return back()->withInput()->withErrors(['hosting' => Access::refusal($e)]);
        } catch (AgentException $e) {
            return back()->withInput()->withErrors(['hosting' => $e->getMessage()]);
        }
        $application->update(['document_root' => (string) ($updated['document_root'] ?? $application->document_root)]);
        $what = [];
        if (isset($changed['document_root'])) {
            $what[] = 'public folder '.($changed['document_root'] === '.' ? 'the repository root' : $changed['document_root'].'/');
        }
        if (isset($changed['spa_fallback'])) {
            $what[] = 'single-page fallback '.($changed['spa_fallback'] ? 'on' : 'off');
        }
        if (isset($changed['memory_mb'])) {
            $what[] = "memory limit {$changed['memory_mb']} MB";
        }
        Activity::log('website.hosting', 'Changed how the website is served: '.implode(', ', $what), $application);

        return redirect()->route('settings.edit', $application)->with('status', 'Saved: '.implode(', ', $what)
            .($application->hasRuntime() ? ' (a running website restarted without downtime).' : ', live now.'));
    }

    /**
     * Restart a Next.js website or a Node.js app without downtime: the other process slot starts the live
     * release, passes its health check, then takes the traffic before the old one stops.
     */
    public function restart(Application $application, Agent $agent): RedirectResponse
    {
        abort_unless($application->hasRuntime(), 404);
        try {
            $r = $agent->runtimeRestart($application->slug);
        } catch (AgentError $e) {
            return back()->withErrors(['runtime' => Access::refusal($e)]);
        } catch (AgentException $e) {
            return back()->withErrors(['runtime' => $e->getMessage()]);
        }
        Activity::log('website.restart', "Restarted the Node.js process without downtime (now slot {$r['active_slot']})", $application);

        return back()->with('status', "{$application->label()} restarted without downtime.");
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
