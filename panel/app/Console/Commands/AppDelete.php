<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Applications\Provisioner;
use Illuminate\Console\Command;

/**
 * Delete a CloudOps application through the agent (app.delete). Requires the slug twice.
 */
final class AppDelete extends Command
{
    protected $signature = 'cloudops:app:delete {slug} {--confirm= : repeat the slug to confirm} {--delete-backups : also delete its backups (default: they are kept)}';

    protected $description = 'Delete a CloudOps application and everything CloudOps created for it';

    public function handle(Provisioner $provisioner): int
    {
        $slug = (string) $this->argument('slug');
        try {
            $removed = $provisioner->delete($slug, (string) $this->option('confirm'), (bool) $this->option('delete-backups'));
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->info("Application {$slug} deleted. Removed:");
        foreach ($removed as $item) {
            $this->line("  - {$item}");
        }

        return self::SUCCESS;
    }
}
