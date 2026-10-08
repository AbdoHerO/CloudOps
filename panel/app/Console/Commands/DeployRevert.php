<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Deployments\Deployer;
use App\Models\Application;
use App\Support\Actor;
use Illuminate\Console\Command;

/**
 * Point an application back at a retained release. Nothing is rebuilt.
 */
final class DeployRevert extends Command
{
    protected $signature = 'cloudops:deploy:revert {slug} {release? : a retained release id (default: the previous one)}';

    protected $description = 'Revert an application to a retained release (deploy.revert)';

    public function handle(Deployer $deployer): int
    {
        $app = Application::query()->where('slug', (string) $this->argument('slug'))->first();
        if ($app === null) {
            $this->error('No such application.');

            return self::FAILURE;
        }
        $release = $this->argument('release');
        try {
            $deployment = $deployer->revert($app, Actor::current(), is_string($release) ? $release : null);
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        if ($deployment->status !== 'successful') {
            $this->error("Revert {$deployment->status}: {$deployment->error_message}");

            return self::FAILURE;
        }
        $this->info("Application {$app->slug} now runs release {$deployment->release}.");

        return self::SUCCESS;
    }
}
