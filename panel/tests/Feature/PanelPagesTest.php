<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->actingAs(User::factory()->create());
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
        'current_release' => '20261008T120000Z',
    ]);
    $this->shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
});

function hostReady(): array
{
    return ['ready' => true, 'agent_version' => '0.3.0', 'os' => ['id' => 'ubuntu', 'version_id' => '24.04', 'arch' => 'aarch64', 'supported' => true],
        'checks' => [['name' => 'php8.3-fpm', 'status' => 'ok', 'required' => true, 'detail' => 'installed']]];
}

it('shows the dashboard with the server state, applications and deployments', function () {
    $this->agent->answer('system.prerequisites.read', hostReady())
        ->answer('nginx.hostnames.read', ['hostnames' => [['hostname' => 'shop.example.com', 'owner' => 'cloudops', 'file' => '/etc/cloudops/nginx/sites/shop.conf', 'slug' => 'shop']]])
        ->answer('system.prerequisites.read', hostReady())
        ->answer('system.capacity.read', RecordingAgent::capacitySample(1, ['swap: 60% in use']))
        ->answer('tls.status', RecordingAgent::tlsStatusSample([]));
    $this->get('/')->assertOk()->assertSee('Agent 0.3.0')->assertSee('ready')->assertSee('shop')
        ->assertSee('Server resources')->assertSee('1 / 20')->assertSee('183 GiB')->assertSee('swap: 60% in use');
});

it('still renders the dashboard when the agent is down', function () {
    $this->agent->answer('system.prerequisites.read', new AgentError('internal', 'boom'));
    $this->get('/')->assertOk()->assertSee('The server agent is not reachable');
});

it('lists, shows and creates applications through the agent', function () {
    $this->get('/applications')->assertOk()->assertSee('shop.example.com');

    $this->agent->answer('deploy.list', ['current_release' => '20261008T120000Z', 'releases' => ['20261007T120000Z', '20261008T120000Z'], 'deployments' => []])
        ->answer('app.deploykey.read', ['public_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl cloudops-shop', 'fingerprint' => 'SHA256:abc'])
        ->answer('app.read', ['application' => ['slug' => 'shop', 'workers' => ['count' => 1, 'queues' => []], 'scheduler' => true,
            'database' => ['name' => 'co_shop', 'user' => 'co_shop'], 'tls' => []]]);
    $this->get('/applications/shop')->assertOk()
        ->assertSee('ssh-ed25519')->assertSee('Roll back to the previous version')->assertSee('20261007T120000Z')->assertSee('/hooks/github/shop')
        ->assertSee('Restart workers')->assertSee('co_shop')->assertSee('Connection details')
        ->assertDontSee($this->shop->webhook_secret);

    $this->agent->answer('app.create', ['application' => [
        'slug' => 'blog', 'type' => 'php', 'php_version' => '8.3', 'node_version' => null, 'hostnames' => ['blog.example.com'],
        'document_root' => '.', 'health_path' => '/', 'repository' => ['url' => 'https://github.com/example/blog.git', 'branch' => 'main'],
        'linux_user' => 'co-blog', 'created_at' => '2026-10-08T00:00:00Z', 'current_release' => null, 'database' => null,
        'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false,
    ], 'deploy_key' => ['public_key' => 'ssh-ed25519 AAAA cloudops-blog', 'fingerprint' => 'SHA256:def']]);
    $this->post('/applications', [
        'slug' => 'blog', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'blog.example.com',
        'repository_url' => 'https://github.com/example/blog.git', 'branch' => 'main',
    ])->assertRedirect('/applications/blog');
    expect(Application::query()->where('slug', 'blog')->exists())->toBeTrue()
        ->and(collect($this->agent->calls)->firstWhere('op', 'app.create')['params']['hostnames'])->toBe(['blog.example.com']);
});

it('shows the agent refusal when an application cannot be created', function () {
    // A hostname a site outside CloudOps serves: only the agent knows.
    $this->agent->answer('app.create', new AgentError('conflict', 'hostname legacy.example.com is already served'));
    $this->post('/applications', [
        'slug' => 'other', 'type' => 'laravel', 'php_version' => '8.3', 'primary_domain' => 'legacy.example.com',
        'repository_url' => 'git@github.com:example/other.git', 'branch' => 'main',
    ])->assertSessionHasErrors('slug');
    expect(Application::query()->where('slug', 'other')->exists())->toBeFalse();
});

it('rejects an invalid slug before calling the agent', function () {
    $this->post('/applications', [
        'slug' => '../etc', 'type' => 'laravel', 'php_version' => '8.3', 'primary_domain' => 'x.example.com',
        'repository_url' => 'git@github.com:example/x.git', 'branch' => 'main',
    ])->assertSessionHasErrors('slug');
    expect($this->agent->calls)->toBe([]);
});

it('queues Deploy now and shows the deployment with its log', function () {
    Queue::fake();
    $this->post('/applications/shop/deployments', ['migrate' => '1'])->assertRedirect();
    $deployment = Deployment::query()->sole();
    expect($deployment->migrate)->toBeTrue()->and($deployment->trigger)->toBe('manual');
    Queue::assertPushed(RunDeployment::class);

    $this->get("/deployments/{$deployment->id}")->assertOk()->assertSee('Queued')->assertSee('refreshes every 5 seconds');

    $deployment->update(['status' => 'rolled_back', 'agent_deployment_id' => '20261008T130000Z', 'error_step' => 'post_switch_health',
        'error_message' => 'post-switch health check failed: status 500', 'steps' => [['name' => 'fetch', 'status' => 'ok', 'duration_ms' => 900]]]);
    $this->agent->answer('deploy.read', ['deployment' => [], 'log' => ['02:00:00 == fetch', '02:00:01 DB_PASSWORD=***']]);
    $this->get("/deployments/{$deployment->id}")->assertOk()
        ->assertSee('previous release was put back automatically')->assertSee('DB_PASSWORD=***')->assertDontSee('refreshes every 5 seconds');
});

it('reverts to a retained release', function () {
    $this->agent->answer('deploy.revert', ['deployment' => [
        'id' => '20261008T140000Z', 'slug' => 'shop', 'status' => 'successful', 'trigger' => 'revert', 'ref' => 'main', 'commit' => null,
        'release' => '20261007T120000Z', 'previous_release' => '20261008T120000Z', 'started_at' => '2026-10-08T14:00:00Z',
        'finished_at' => '2026-10-08T14:00:01Z', 'steps' => [], 'error' => null,
    ]]);
    $this->post('/applications/shop/revert', ['release' => '20261007T120000Z'])->assertRedirect();
    expect($this->shop->refresh()->current_release)->toBe('20261007T120000Z');

    $this->post('/applications/shop/revert', ['release' => '../../etc'])->assertSessionHasErrors('release');
});

it('deletes an application only with the exact name typed', function () {
    $this->delete('/applications/shop', ['confirm' => 'Shop'])->assertSessionHasErrors('confirm');
    expect($this->agent->calls)->toBe([]);

    $this->agent->answer('app.read', ['application' => ['slug' => 'shop', 'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false, 'database' => null]])
        ->answer('backup.run', ['backup' => ['id' => '20261009T120000Z', 'slug' => 'shop', 'created_at' => '2026-10-09T12:00:00Z', 'database' => false, 'files' => true,
            'size_bytes' => 1000, 'sha256' => str_repeat('d', 64), 'location' => 'local']])
        ->answer('app.delete', ['deleted' => true, 'removed' => ['/srv/cloudops/apps/shop']]);
    $this->delete('/applications/shop', ['confirm' => 'shop'])->assertRedirect('/applications');
    expect(Application::query()->where('slug', 'shop')->exists())->toBeFalse()
        ->and(collect($this->agent->calls)->pluck('op')->all())->toBe(['app.read', 'backup.run', 'app.delete']); // its backups are kept: a final one first
});

it('creates, rotates and drops the database through the agent', function () {
    $this->agent->answer('db.create', ['database' => 'co_shop', 'user' => 'co_shop', 'env_updated' => true])
        ->answer('db.rotate', ['user' => 'co_shop', 'env_updated' => true])
        ->answer('db.delete', ['deleted' => true]);

    $this->from('/applications/shop')->post('/applications/shop/database')->assertRedirect('/applications/shop')->assertSessionHas('status');
    $this->from('/applications/shop')->post('/applications/shop/database/rotate')->assertSessionHas('status');
    $this->from('/applications/shop')->delete('/applications/shop/database', ['confirm_database' => 'nope'])->assertSessionHasErrors('confirm_database');
    $this->from('/applications/shop')->delete('/applications/shop/database', ['confirm_database' => 'shop'])->assertSessionHas('status');

    expect(array_column($this->agent->calls, 'op'))->toBe(['db.create', 'db.rotate', 'db.delete'])
        ->and($this->agent->calls[2]['params'])->toBe(['slug' => 'shop', 'confirm' => 'shop']);
});

it('shows the database refusal from the agent', function () {
    $this->agent->answer('db.create', new AgentError('denied_resource', 'a MySQL database or user with this name already exists'));
    $this->from('/applications/shop')->post('/applications/shop/database')->assertSessionHasErrors('database');
});

it('applies workers, restarts them and toggles the scheduler', function () {
    $this->agent->answer('worker.apply', ['count' => 2, 'active' => 2])
        ->answer('worker.restart', ['restarted' => 2])
        ->answer('scheduler.apply', ['enabled' => true]);

    $this->from('/applications/shop')->post('/applications/shop/workers', ['count' => 2, 'queues' => 'emails, default'])->assertSessionHas('status');
    $this->from('/applications/shop')->post('/applications/shop/workers/restart')->assertSessionHas('status');
    $this->from('/applications/shop')->post('/applications/shop/scheduler', ['enabled' => '1'])->assertSessionHas('status');
    $this->from('/applications/shop')->post('/applications/shop/workers', ['count' => 9])->assertSessionHasErrors('count');

    expect($this->agent->calls[0]['params'])->toBe(['slug' => 'shop', 'count' => 2, 'queues' => ['emails', 'default']])
        ->and($this->agent->calls[2]['params'])->toBe(['slug' => 'shop', 'enabled' => true])
        ->and($this->agent->calls)->toHaveCount(3);
});
