<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use Illuminate\Console\Command;

/**
 * Ask the agent for the host prerequisites. Exit 0 when ready, 1 when not ready, 2 when the agent
 * refuses or cannot be reached.
 */
final class AgentCheck extends Command
{
    protected $signature = 'cloudops:agent:check';

    protected $description = 'Check the CloudOps agent and the host prerequisites (system.prerequisites.read)';

    public function handle(Agent $agent): int
    {
        try {
            $result = $agent->prerequisites();
        } catch (AgentError $e) {
            $this->error("The agent refused: {$e->errorCode}: {$e->getMessage()}");

            return 2;
        } catch (AgentException $e) {
            $this->error($e->getMessage());

            return 2;
        }

        /** @var list<array{name: string, status: string, required: bool, detail: string}> $checks */
        $checks = $result['checks'] ?? [];
        $this->table(['check', 'status', 'required', 'detail'], array_map(
            fn (array $c): array => [$c['name'], $c['status'], $c['required'] ? 'yes' : 'no', $c['detail']],
            $checks,
        ));
        $ready = ($result['ready'] ?? false) === true;
        $this->line(sprintf('agent %s · ready: %s', $result['agent_version'] ?? '?', $ready ? 'yes' : 'NO'));

        return $ready ? self::SUCCESS : self::FAILURE;
    }
}
