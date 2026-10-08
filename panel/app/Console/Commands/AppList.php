<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use Illuminate\Console\Command;

/**
 * List the applications the agent knows about (app.list).
 */
final class AppList extends Command
{
    protected $signature = 'cloudops:app:list';

    protected $description = 'List CloudOps applications';

    public function handle(Agent $agent): int
    {
        try {
            $applications = $agent->applications();
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }
        $this->table(['slug', 'type', 'php', 'hostnames', 'release'], array_map(fn (array $a): array => [
            $a['slug'],
            $a['type'],
            $a['php_version'],
            implode(' ', (array) $a['hostnames']),
            $a['current_release'] ?? '-',
        ], $applications));

        return self::SUCCESS;
    }
}
