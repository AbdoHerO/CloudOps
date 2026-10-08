<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentTimeout;
use App\Deployments\Deployer;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function agentRecord(array $overrides = []): array
{
    return $overrides + [
        'id' => '20261008T120000Z', 'slug' => 'shop', 'status' => 'successful', 'trigger' => 'manual', 'ref' => 'main',
        'commit' => str_repeat('c', 40), 'release' => '20261008T120000Z', 'previous_release' => null,
        'started_at' => '2026-10-08T12:00:00Z', 'finished_at' => '2026-10-08T12:01:00Z',
        'steps' => [['name' => 'fetch', 'status' => 'ok', 'duration_ms' => 1200, 'detail' => 'commit cccc']],
        'error' => null,
    ];
}

function scriptedAgent(): RecordingAgent
{
    $agent = new RecordingAgent;
    app()->instance(Agent::class, $agent);

    return $agent;
}

beforeEach(function () {
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'created',
    ]);
});

it('runs a queued deployment through the agent and copies the agent record', function () {
    $agent = scriptedAgent()->answer('deploy.run', ['deployment' => agentRecord()]);
    Queue::fake();
    $deployment = app(Deployer::class)->queue($this->shop, 'manual', 'user:1');
    Queue::assertPushedOn('deployments', RunDeployment::class);

    (new RunDeployment($deployment->id))->handle(app(Deployer::class));

    $deployment->refresh();
    expect($deployment->status)->toBe('successful')
        ->and($deployment->agent_deployment_id)->toBe('20261008T120000Z')
        ->and($deployment->release)->toBe('20261008T120000Z')
        ->and($deployment->steps[0]['name'])->toBe('fetch')
        ->and($this->shop->refresh()->current_release)->toBe('20261008T120000Z')
        ->and($agent->calls[0])->toBe(['op' => 'deploy.run', 'params' => [
            'slug' => 'shop', 'ref' => 'main', 'migrate' => false, 'build_assets' => true, 'trigger' => 'manual',
        ]]);
});

it('records a rolled back deployment and keeps the live release', function () {
    $this->shop->update(['current_release' => '20261001T000000Z']);
    scriptedAgent()->answer('deploy.run', ['deployment' => agentRecord([
        'status' => 'rolled_back', 'error' => ['step' => 'post_switch_health', 'message' => 'post-switch health check failed: status 500'],
    ])]);
    $deployer = app(Deployer::class);

    $deployment = $deployer->run($deployer->pending($this->shop, 'manual', 'user:1'));

    expect($deployment->status)->toBe('rolled_back')
        ->and($deployment->error_step)->toBe('post_switch_health')
        ->and($this->shop->refresh()->current_release)->toBe('20261001T000000Z');
});

it('marks the deployment failed when the agent refuses or does not answer', function () {
    scriptedAgent()
        ->answer('deploy.run', new AgentError('busy', 'another deployment or change of this application is running'))
        ->answer('deploy.run', new AgentTimeout('The CloudOps agent did not answer in time.'));
    $deployer = app(Deployer::class);

    $busy = $deployer->run($deployer->pending($this->shop, 'manual', 'user:1'));
    $timeout = $deployer->run($deployer->pending($this->shop, 'manual', 'user:1'));

    expect($busy->status)->toBe('failed')->and($busy->error_step)->toBe('agent')
        ->and($busy->error_message)->toContain('another deployment')
        ->and($timeout->status)->toBe('failed')->and($timeout->error_message)->toContain('did not answer');
});

it('never runs the same deployment twice', function () {
    $agent = scriptedAgent()->answer('deploy.run', ['deployment' => agentRecord()]);
    $deployer = app(Deployer::class);
    $deployment = $deployer->pending($this->shop, 'manual', 'user:1');

    $deployer->run($deployment);
    $deployer->run($deployment);

    expect($agent->calls)->toHaveCount(1);
});

it('marks a deployment failed when its job dies', function () {
    $deployment = app(Deployer::class)->pending($this->shop, 'webhook', 'webhook:github');
    (new RunDeployment($deployment->id))->failed(null);

    expect($deployment->refresh()->status)->toBe('failed')->and($deployment->error_step)->toBe('queue');
});

it('deploys from the console and exits non-zero when the release did not go live', function () {
    scriptedAgent()
        ->answer('deploy.run', ['deployment' => agentRecord()])
        ->answer('deploy.run', ['deployment' => agentRecord(['id' => '20261008T130000Z', 'status' => 'failed', 'release' => null,
            'error' => ['step' => 'composer', 'message' => 'php8.3 exited with 1: your requirements could not be resolved']])]);

    $this->artisan('cloudops:deploy', ['slug' => 'shop'])
        ->expectsOutputToContain('successful (release 20261008T120000Z)')->assertExitCode(0);
    $this->artisan('cloudops:deploy', ['slug' => 'shop', '--migrate' => true])
        ->expectsOutputToContain('composer: php8.3 exited with 1')->assertExitCode(1);

    expect(Deployment::query()->where('migrate', true)->count())->toBe(1);
});

it('queues from the console with --queue', function () {
    Queue::fake();
    $this->artisan('cloudops:deploy', ['slug' => 'shop', '--queue' => true])->expectsOutputToContain('queued')->assertExitCode(0);
    Queue::assertPushed(RunDeployment::class, 1);
});

it('reverts through the agent and records the revert', function () {
    $agent = scriptedAgent()->answer('deploy.revert', ['deployment' => agentRecord([
        'id' => '20261008T140000Z', 'trigger' => 'revert', 'release' => '20261001T000000Z', 'steps' => [],
    ])]);

    $this->artisan('cloudops:deploy:revert', ['slug' => 'shop', 'release' => '20261001T000000Z'])
        ->expectsOutputToContain('now runs release 20261001T000000Z')->assertExitCode(0);

    expect($agent->calls[0]['params'])->toBe(['slug' => 'shop', 'release' => '20261001T000000Z'])
        ->and(Deployment::query()->sole()->trigger)->toBe('revert')
        ->and($this->shop->refresh()->current_release)->toBe('20261001T000000Z');
});

it('shows and rotates the webhook secret', function () {
    $before = $this->shop->webhook_secret;
    $this->artisan('cloudops:app:webhook', ['slug' => 'shop'])->expectsOutputToContain("Secret: {$before}")->assertExitCode(0);
    $this->artisan('cloudops:app:webhook', ['slug' => 'shop', '--rotate' => true])->expectsOutputToContain('new webhook secret')->assertExitCode(0);

    expect($this->shop->refresh()->webhook_secret)->not->toBe($before)->toHaveLength(64);
});
