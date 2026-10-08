<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\AuditEvent;
use App\Support\Actor;

/**
 * Typed agent operations. Every call is recorded in the panel's audit_events, in addition to the
 * agent's own audit log.
 */
class Agent
{
    public function __construct(private readonly AgentClient $client) {}

    /**
     * system.prerequisites.read: read-only check of the host prerequisites contract.
     *
     * @return array<string, mixed>
     */
    public function prerequisites(): array
    {
        return $this->run('system.prerequisites.read');
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function run(string $operation, array $params = []): array
    {
        $actor = Actor::current();
        try {
            $result = $this->client->call($operation, $params);
        } catch (AgentError $e) {
            AuditEvent::record($actor, $operation, $e->errorCode);
            throw $e;
        } catch (AgentException $e) {
            AuditEvent::record($actor, $operation, 'agent_'.strtolower(class_basename($e)));
            throw $e;
        }
        AuditEvent::record($actor, $operation, 'ok');

        return $result;
    }
}
