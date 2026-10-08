<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use Illuminate\Console\Command;

/**
 * Queue workers and the scheduler of an application. Without options: their state.
 */
final class Workers extends Command
{
    protected $signature = 'cloudops:workers {slug}
        {--count= : run exactly this many queue workers (0-4; 0 removes them)}
        {--queues= : comma-separated queue names (default: default)}
        {--restart : restart the workers (each finishes its current job first)}
        {--scheduler= : on or off}';

    protected $description = 'Manage the queue workers and the Laravel scheduler of an application';

    public function handle(Agent $agent): int
    {
        $slug = (string) $this->argument('slug');
        try {
            $count = $this->option('count');
            if (is_string($count) && $count !== '') {
                $queues = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('queues')))));
                $r = $agent->applyWorkers($slug, (int) $count, $queues);
                $this->info("{$r['active']} of {$r['count']} worker(s) active.");
            }
            if ((bool) $this->option('restart')) {
                $this->info($agent->restartWorkers($slug).' worker(s) restarting.');
            }
            $scheduler = $this->option('scheduler');
            if (is_string($scheduler) && $scheduler !== '') {
                if (! in_array($scheduler, ['on', 'off'], true)) {
                    $this->error('--scheduler must be on or off');

                    return self::FAILURE;
                }
                $agent->applyScheduler($slug, $scheduler === 'on');
                $this->info("Scheduler {$scheduler}.");
            }
            $status = $agent->workerStatus($slug);
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->table(['worker unit', 'state'], array_map(fn (array $w): array => [$w['unit'], $w['active']], $status['workers']));
        $this->line('Scheduler: '.($status['scheduler'] ? 'on' : 'off'));

        return self::SUCCESS;
    }
}
