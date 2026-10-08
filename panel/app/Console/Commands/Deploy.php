<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Deployments\Deployer;
use App\Models\Application;
use App\Support\Actor;
use Illuminate\Console\Command;

/**
 * Deploy now: run a deployment of an application through the agent and show its steps. With
 * --queue the deployment is handed to the panel's queue worker instead.
 */
final class Deploy extends Command
{
    protected $signature = 'cloudops:deploy
        {slug}
        {--ref= : branch to deploy (default: the application branch)}
        {--migrate : run php artisan migrate --force}
        {--no-assets : skip npm ci and npm run build}
        {--queue : queue the deployment instead of running it here}';

    protected $description = 'Deploy an application now (deploy.run): build a release, check it, switch, revert on failure';

    public function handle(Deployer $deployer): int
    {
        $app = Application::query()->where('slug', (string) $this->argument('slug'))->first();
        if ($app === null) {
            $this->error('No such application.');

            return self::FAILURE;
        }
        $ref = $this->option('ref');
        $ref = is_string($ref) && $ref !== '' ? $ref : null;
        $migrate = (bool) $this->option('migrate') ? true : null;
        $assets = ! (bool) $this->option('no-assets');

        if ((bool) $this->option('queue')) {
            $deployment = $deployer->queue($app, 'manual', Actor::current(), $ref, $migrate, $assets);
            $this->info("Deployment #{$deployment->id} queued.");

            return self::SUCCESS;
        }

        $deployment = $deployer->run($deployer->pending($app, 'manual', Actor::current(), $ref, $migrate, $assets));
        foreach ($deployment->steps ?? [] as $step) {
            $this->line(sprintf('  %-20s %-8s %6d ms', $step['name'], $step['status'], $step['duration_ms']));
        }
        $release = $deployment->release ?? '-';
        $line = "Deployment #{$deployment->id}: {$deployment->status} (release {$release})";
        if ($deployment->status !== 'successful') {
            $this->error($line);
            $this->line("  {$deployment->error_step}: {$deployment->error_message}");

            return self::FAILURE;
        }
        $this->info($line);

        return self::SUCCESS;
    }
}
