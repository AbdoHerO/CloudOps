<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use Illuminate\Console\Command;

/**
 * The agent's deployment history of an application: the live release and the retained ones.
 */
final class DeployList extends Command
{
    protected $signature = 'cloudops:deploy:list {slug} {--limit=20}';

    protected $description = 'List the deployments and retained releases of an application (deploy.list)';

    public function handle(Agent $agent): int
    {
        try {
            $list = $agent->deployments((string) $this->argument('slug'), max(1, min(50, (int) $this->option('limit'))));
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->line('Live release: '.($list['current_release'] ?? 'none'));
        $this->line('Retained releases: '.(implode(', ', $list['releases']) ?: 'none'));
        $this->table(['id', 'status', 'trigger', 'ref', 'commit', 'release', 'failed step'], array_map(fn (array $d): array => [
            $d['id'], $d['status'], $d['trigger'], $d['ref'],
            is_string($d['commit'] ?? null) ? substr($d['commit'], 0, 10) : '-',
            $d['release'] ?? '-', $d['error']['step'] ?? '',
        ], $list['deployments']));

        return self::SUCCESS;
    }
}
