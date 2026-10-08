<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use Illuminate\Console\Command;

/**
 * Delete a CloudOps application through the agent (app.delete). Requires the slug twice.
 */
final class AppDelete extends Command
{
    protected $signature = 'cloudops:app:delete {slug} {--confirm= : repeat the slug to confirm}';

    protected $description = 'Delete a CloudOps application and everything CloudOps created for it';

    public function handle(Agent $agent): int
    {
        $slug = (string) $this->argument('slug');
        $confirm = (string) $this->option('confirm');
        try {
            $removed = $agent->deleteApplication($slug, $confirm);
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        Application::query()->where('slug', $slug)->delete();
        $this->info("Application {$slug} deleted. Removed:");
        foreach ($removed as $item) {
            $this->line("  - {$item}");
        }

        return self::SUCCESS;
    }
}
