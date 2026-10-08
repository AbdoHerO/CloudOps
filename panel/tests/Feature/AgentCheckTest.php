<?php

use App\Agent\AgentClient;
use App\Models\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;

uses(RefreshDatabase::class);

function useAgentAt(string $path): void
{
    app()->instance(AgentClient::class, new AgentClient($path, 1.0, 5));
}

$ready = [
    'ready' => true,
    'agent_version' => '0.1.0',
    'os' => ['id' => 'ubuntu', 'version_id' => '24.04', 'arch' => 'aarch64', 'supported' => true],
    'checks' => [['name' => 'os.supported', 'status' => 'ok', 'required' => true, 'detail' => 'ubuntu 24.04 aarch64']],
];

it('reports a ready host and audits the call', function () use ($ready) {
    $fake = FakeAgent::ok($ready);
    useAgentAt($fake->path);

    $this->artisan('cloudops:agent:check')
        ->expectsOutputToContain('ready: yes')
        ->assertExitCode(0);

    $event = AuditEvent::query()->sole();
    expect($event->operation)->toBe('system.prerequisites.read')
        ->and($event->outcome)->toBe('ok')
        ->and($event->actor)->toStartWith('cli:');
});

it('exits 1 when the host is not ready', function () use ($ready) {
    $fake = FakeAgent::ok(['ready' => false] + $ready);
    useAgentAt($fake->path);
    $this->artisan('cloudops:agent:check')->expectsOutputToContain('ready: NO')->assertExitCode(1);
});

it('exits 2 and audits when the agent refuses', function () {
    $fake = FakeAgent::error('unauthorized', 'caller is not an authorised CloudOps caller');
    useAgentAt($fake->path);
    $this->artisan('cloudops:agent:check')->expectsOutputToContain('unauthorized')->assertExitCode(2);
    expect(AuditEvent::query()->value('outcome'))->toBe('unauthorized');
});

it('exits 2 and audits when the agent is unreachable', function () {
    useAgentAt('/nonexistent/agent.sock');
    $this->artisan('cloudops:agent:check')->assertExitCode(2);
    expect(AuditEvent::query()->value('outcome'))->toBe('agent_agentunavailable');
});
