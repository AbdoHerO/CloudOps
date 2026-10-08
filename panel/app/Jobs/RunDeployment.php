<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Deployments\Deployer;
use App\Models\Deployment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs one queued deployment through the agent. Never retried: a deployment that did not finish
 * is visible as failed, and the owner decides whether to deploy again.
 */
final class RunDeployment implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    // deploy.run may take 1800 s in the agent; the client waits a little longer.
    public int $timeout = 1900;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $deploymentId)
    {
        $this->onQueue('deployments');
    }

    public function handle(Deployer $deployer): void
    {
        $deployment = Deployment::query()->find($this->deploymentId);
        if ($deployment !== null) {
            $deployer->run($deployment);
        }
    }

    public function failed(?Throwable $e): void
    {
        Deployment::query()->whereKey($this->deploymentId)->whereIn('status', ['pending', 'running'])->update([
            'status' => 'failed', 'error_step' => 'queue',
            'error_message' => 'the deployment job stopped before the agent answered', 'finished_at' => now(),
        ]);
    }
}
