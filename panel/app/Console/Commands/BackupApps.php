<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RunBackupTask;
use App\Models\Application;
use App\Support\Actor;
use Illuminate\Console\Command;

/**
 * Queue a backup of one application, or of all of them (scheduled every night). The backups
 * stay on this server until an off-server destination is decided (D-23).
 */
final class BackupApps extends Command
{
    protected $signature = 'cloudops:backup {slug? : one application} {--all : every application}';

    protected $description = 'Queue a backup (database and shared/) of one or every application';

    public function handle(): int
    {
        $slug = $this->argument('slug');
        if (! (bool) $this->option('all') && ! is_string($slug)) {
            $this->error('Give an application or --all.');

            return self::FAILURE;
        }
        $apps = (bool) $this->option('all') ? Application::query()->orderBy('slug')->get()
            : Application::query()->where('slug', $slug)->get();
        if ($apps->isEmpty()) {
            $this->error('No such application.');

            return self::FAILURE;
        }
        foreach ($apps as $app) {
            $run = $app->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => Actor::current()]);
            RunBackupTask::dispatch($run->id);
            $this->line("Backup of {$app->slug} queued (#{$run->id}).");
        }

        return self::SUCCESS;
    }
}
