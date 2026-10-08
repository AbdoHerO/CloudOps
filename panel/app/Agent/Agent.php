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
     * nginx.hostnames.read: every server_name on the host and its owner.
     *
     * @return list<array{hostname: string, owner: string, file: string, slug?: string}>
     */
    public function hostnames(): array
    {
        /** @var list<array{hostname: string, owner: string, file: string, slug?: string}> */
        return $this->run('nginx.hostnames.read')['hostnames'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function applications(): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run('app.list')['applications'];
    }

    /**
     * @return array<string, mixed>
     */
    public function application(string $slug): array
    {
        /** @var array<string, mixed> */
        return $this->run('app.read', ['slug' => $slug])['application'];
    }

    /**
     * app.create: Linux user, directories, deploy key, PHP-FPM pool and HTTP site.
     *
     * @param  array{slug: string, type: string, php_version: string, hostnames: list<string>, repository: array{url: string, branch: string}, node_version?: ?string, document_root?: string, health_path?: string}  $params
     * @return array{application: array<string, mixed>, deploy_key: array{public_key: string, fingerprint: string}}
     */
    public function createApplication(array $params): array
    {
        /** @var array{application: array<string, mixed>, deploy_key: array{public_key: string, fingerprint: string}} */
        return $this->run('app.create', $params);
    }

    /**
     * app.delete: removes everything CloudOps created for the application.
     *
     * @return list<string>
     */
    public function deleteApplication(string $slug, string $confirm): array
    {
        /** @var list<string> */
        return $this->run('app.delete', ['slug' => $slug, 'confirm' => $confirm])['removed'];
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
