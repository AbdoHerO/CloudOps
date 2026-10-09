<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentUnavailable;

/**
 * An agent that is not answering, and records every attempt: pages render their "agent did not
 * answer" state. Isolation tests use it to prove a refused request never reached the agent.
 */
final class DownAgent extends Agent
{
    /** @var list<string> */
    public array $calls = [];

    public function __construct() {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function run(string $operation, array $params = []): array
    {
        $this->calls[] = $operation;

        throw new AgentUnavailable('the agent is not answering (test)');
    }
}
