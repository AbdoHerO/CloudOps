<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Deployments\Deployer;
use App\Models\Application;
use App\Models\Deployment;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Deploy now (queued), one deployment with its log, and revert to a retained release.
 */
final class DeploymentController
{
    public function index(Application $application, Agent $agent): View
    {
        $releases = null;
        $agentError = null;
        try {
            $releases = $agent->deployments($application->slug, 20);
        } catch (AgentError $e) {
            $agentError = "{$e->errorCode}: {$e->getMessage()}";
        } catch (AgentException $e) {
            $agentError = $e->getMessage();
        }

        return view('applications.deployments', [
            'application' => $application, 'tab' => 'deployments',
            'deployments' => $application->deployments()->latest('id')->limit(50)->get(),
            'releases' => $releases,
            'agentError' => $agentError,
        ]);
    }

    public function store(Request $request, Application $application, Deployer $deployer): RedirectResponse
    {
        if ($application->suspended_at !== null) {
            return back()->withErrors(['deploy' => 'The website is suspended: resume it (Settings) before deploying.']);
        }
        $deployment = $deployer->queue($application, 'manual', Actor::current(), null,
            $request->boolean('migrate') ? true : null, ! $request->boolean('skip_assets'));

        Activity::log('deploy.start', "Started deployment #{$deployment->id}", $application);

        return redirect()->route('deployments.show', $deployment)->with('status', 'Deployment queued.');
    }

    public function show(Deployment $deployment, Agent $agent): View
    {
        $deployment->load('application');
        $log = [];
        $agentError = null;
        if ($deployment->agent_deployment_id !== null) {
            try {
                $log = $agent->deployment($deployment->application->slug, $deployment->agent_deployment_id)['log'];
            } catch (AgentError $e) {
                $agentError = "{$e->errorCode}: {$e->getMessage()}";
            } catch (AgentException $e) {
                $agentError = $e->getMessage();
            }
        }

        return view('deployments.show', [
            'deployment' => $deployment,
            'log' => $log,
            'agentError' => $agentError,
            'running' => ! in_array($deployment->status, Deployment::FINISHED, true),
        ]);
    }

    public function revert(Request $request, Application $application, Deployer $deployer): RedirectResponse
    {
        /** @var array{release?: ?string} $data */
        $data = $request->validate(['release' => ['nullable', 'string', 'regex:/^[0-9]{8}T[0-9]{6}Z(-[0-9]{1,3})?$/']]);
        $release = ($data['release'] ?? null) ?: null; // none: the release before the live one
        try {
            $deployment = $deployer->revert($application, Actor::current(), $release);
        } catch (AgentError $e) {
            return back()->withErrors(['release' => "The agent refused: {$e->errorCode}: {$e->getMessage()}"]);
        } catch (AgentException $e) {
            return back()->withErrors(['release' => $e->getMessage()]);
        }

        Activity::log('deploy.rollback', 'Rolled back to the version of '.($deployment->release ?? $release ?? 'before'), $application);

        return redirect()->route('deployments.show', $deployment)->with('status', 'Rolled back to release '.($deployment->release ?? $release ?? 'the previous one').'.');
    }
}
