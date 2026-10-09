<?php

declare(strict_types=1);

namespace App\Deployments;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Support\Carbon;

/**
 * Queues deployments and runs them through the agent. The agent does the work and keeps its own
 * record; the panel keeps a copy for its history and its UI.
 */
final class Deployer
{
    public function __construct(private readonly Agent $agent) {}

    /**
     * Record a pending deployment and queue it. The queue worker runs one deployment at a time;
     * the agent refuses a second deployment of the same application in any case.
     */
    public function queue(Application $app, string $trigger, string $requestedBy, ?string $ref = null, ?bool $migrate = null, bool $buildAssets = true): Deployment
    {
        $deployment = $this->pending($app, $trigger, $requestedBy, $ref, $migrate, $buildAssets);
        RunDeployment::dispatch($deployment->id);

        return $deployment;
    }

    /**
     * Record a pending deployment without queueing it (the console runs it in place).
     */
    public function pending(Application $app, string $trigger, string $requestedBy, ?string $ref = null, ?bool $migrate = null, bool $buildAssets = true): Deployment
    {
        return $app->deployments()->create([
            'status' => 'pending',
            'trigger' => $trigger,
            'ref' => $ref ?? $app->repository_branch,
            'migrate' => $migrate ?? (bool) $app->migrate_on_deploy,
            'build_assets' => $buildAssets,
            'requested_by' => mb_substr($requestedBy, 0, 128),
        ]);
    }

    /**
     * Run a pending deployment. Anything but a pending deployment is left alone, so a job that is
     * delivered twice never deploys twice.
     */
    public function run(Deployment $deployment): Deployment
    {
        $claimed = Deployment::query()->whereKey($deployment->id)->where('status', 'pending')
            ->update(['status' => 'running', 'started_at' => now()]);
        if ($claimed === 0) {
            return $deployment->refresh();
        }
        $deployment->refresh();
        $app = $deployment->application()->firstOrFail();

        try {
            $record = $this->agent->deploy($app->slug, $deployment->ref, $deployment->migrate, $deployment->build_assets,
                $deployment->trigger === 'webhook' ? 'webhook' : 'manual');
        } catch (AgentError $e) {
            return $this->fail($deployment, $e->errorCode === 'busy'
                ? 'another deployment or change of this application was running'
                : "{$e->errorCode}: {$e->getMessage()}");
        } catch (AgentException $e) {
            return $this->fail($deployment, $e->getMessage());
        }

        $this->copy($deployment, $record);
        if ($deployment->status === 'successful') {
            $app->update(['current_release' => $deployment->release, 'status' => 'deployed']);
            $this->startInitialProcesses($app);
        }
        $this->logOutcome($deployment, $app);

        return $deployment;
    }

    /**
     * The audit log line of a finished deployment, under the person (or push) that asked for it.
     */
    private function logOutcome(Deployment $deployment, Application $app): void
    {
        $what = match ($deployment->status) {
            'successful' => "Deployment #{$deployment->id} is online",
            'rolled_back' => "Deployment #{$deployment->id} failed after the switch; the previous version was put back",
            default => "Deployment #{$deployment->id} failed".($deployment->error_step ? ' at '.Deployment::stepLabel($deployment->error_step) : '').'; the website kept its previous version',
        };
        Actor::actingAs($deployment->requested_by, fn () => Activity::log('deploy.finish', $what, $app, $deployment->status === 'successful' ? 'ok' : 'failed'));
    }

    /**
     * The queue workers and scheduler chosen when the application was created start once it has
     * a live release. A refusal is in the audit log; they can be applied on the Workers page.
     */
    private function startInitialProcesses(Application $app): void
    {
        if ($app->initial_workers === null && $app->initial_scheduler === null) {
            return;
        }
        try {
            if (($app->initial_workers ?? 0) > 0) {
                $this->agent->applyWorkers($app->slug, (int) $app->initial_workers);
            }
            if ($app->initial_scheduler === true) {
                $this->agent->applyScheduler($app->slug, true);
            }
        } catch (AgentException) {
            // Recorded by Agent::run in the audit log.
        }
        $app->update(['initial_workers' => null, 'initial_scheduler' => null]);
    }

    /**
     * Revert through the agent and record it as a deployment (trigger revert).
     */
    public function revert(Application $app, string $requestedBy, ?string $release = null): Deployment
    {
        $record = $this->agent->revert($app->slug, $release);
        $deployment = $this->pending($app, 'revert', $requestedBy);
        $this->copy($deployment, $record);
        if ($deployment->status === 'successful') {
            $app->update(['current_release' => $deployment->release]);
        }

        return $deployment;
    }

    /**
     * Copy the agent's record (contracts: deployment) onto the panel's row.
     *
     * @param  array<string, mixed>  $record
     */
    private function copy(Deployment $deployment, array $record): void
    {
        /** @var ?array{step: string, message: string} $error */
        $error = $record['error'] ?? null;
        $deployment->update([
            'agent_deployment_id' => $record['id'],
            'status' => $record['status'],
            'commit' => $record['commit'] ?? null,
            'release' => $record['release'] ?? null,
            'steps' => $record['steps'] ?? [],
            'error_step' => $error['step'] ?? null,
            'error_message' => isset($error['message']) ? mb_substr($error['message'], 0, 500) : null,
            'started_at' => Carbon::parse((string) $record['started_at']),
            'finished_at' => isset($record['finished_at']) ? Carbon::parse((string) $record['finished_at']) : now(),
        ]);
    }

    private function fail(Deployment $deployment, string $message): Deployment
    {
        $deployment->update([
            'status' => 'failed', 'error_step' => 'agent', 'error_message' => mb_substr($message, 0, 500), 'finished_at' => now(),
        ]);
        if ($deployment->application !== null) {
            $this->logOutcome($deployment, $deployment->application);
        }

        return $deployment;
    }
}
