<?php

use App\Agent\AgentClient;
use App\Models\Application;
use App\Models\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAgent;

uses(RefreshDatabase::class);

function agentAt(FakeAgent $fake): void
{
    app()->instance(AgentClient::class, new AgentClient($fake->path, 1.0, 5));
}

$created = [
    'application' => [
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'node_version' => null,
        'hostnames' => ['shop.example.com', 'www.shop.example.com'], 'document_root' => 'public', 'health_path' => '/up',
        'repository' => ['url' => 'git@github.com:example/shop.git', 'branch' => 'main'], 'linux_user' => 'co-shop',
        'created_at' => '2026-10-08T00:00:00Z', 'current_release' => null, 'database' => null,
        'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false,
    ],
    'deploy_key' => ['public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl cloudops-shop', 'fingerprint' => 'SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU'],
];

it('creates an application through the agent and records it', function () use ($created) {
    $fake = FakeAgent::ok($created);
    agentAt($fake);

    $this->artisan('cloudops:app:create', ['slug' => 'shop', 'hostnames' => ['shop.example.com', 'www.shop.example.com'], '--repo' => 'git@github.com:example/shop.git'])
        ->expectsOutputToContain('Application shop created (Linux user co-shop)')
        ->expectsOutputToContain('ssh-ed25519 ')
        ->assertExitCode(0);

    $request = json_decode($fake->requestLine(), true);
    expect($request['op'])->toBe('app.create')
        ->and($request['params']['hostnames'])->toBe(['shop.example.com', 'www.shop.example.com']);
    $app = Application::query()->with('hostnames')->sole();
    expect($app->slug)->toBe('shop')
        ->and($app->hostnames->firstWhere('is_primary', true)?->hostname)->toBe('shop.example.com')
        ->and($app->hostnames)->toHaveCount(2)
        ->and(AuditEvent::query()->value('outcome'))->toBe('ok');
});

it('records nothing when the agent refuses', function () {
    $fake = FakeAgent::error('denied_resource', 'hostname shop.example.com is served by cloudforge configuration');
    agentAt($fake);

    $this->artisan('cloudops:app:create', ['slug' => 'shop', 'hostnames' => ['shop.example.com'], '--repo' => 'git@github.com:example/shop.git'])
        ->expectsOutputToContain('denied_resource')
        ->assertExitCode(2);

    expect(Application::query()->count())->toBe(0)
        ->and(AuditEvent::query()->value('outcome'))->toBe('denied_resource');
});

it('requires a repository', function () {
    $this->artisan('cloudops:app:create', ['slug' => 'shop', 'hostnames' => ['shop.example.com']])->assertExitCode(1);
});

it('deletes through the agent with a confirmation and removes the record', function () use ($created) {
    $creating = FakeAgent::ok($created); // keep a reference: the fake stops when destroyed
    agentAt($creating);
    $this->artisan('cloudops:app:create', ['slug' => 'shop', 'hostnames' => ['shop.example.com'], '--repo' => 'git@github.com:example/shop.git'])->assertExitCode(0);

    $fake = FakeAgent::ok(['deleted' => true, 'removed' => ['/etc/cloudops/nginx/sites/shop.conf']]);
    agentAt($fake);
    $this->artisan('cloudops:app:delete', ['slug' => 'shop', '--confirm' => 'shop'])->assertExitCode(0);

    $request = json_decode($fake->requestLine(), true);
    expect($request['params'])->toBe(['slug' => 'shop', 'confirm' => 'shop'])
        ->and(Application::query()->count())->toBe(0);
});
