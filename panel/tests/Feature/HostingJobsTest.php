<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentUnavailable;
use App\Jobs\Hosting\HostingJobs;
use App\Jobs\RunHostingJob;
use App\Models\Application;
use App\Models\HostingJob;
use App\Models\Server;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->user = User::factory()->create(['name' => 'Owner']);
    $this->actingAs($this->user);
});

it('queues a job once per resource and shows it live until it finishes', function () {
    Queue::fake();
    $this->post('/https/domains', ['zone' => 'abdocloud.com'])->assertRedirect();
    $this->post('/https/domains', ['zone' => 'abdocloud.com'])->assertRedirect();
    $job = HostingJob::query()->sole();
    Queue::assertPushed(RunHostingJob::class, 1);
    expect($job->status)->toBe('queued')->and($job->params)->toBe(['zone' => 'abdocloud.com']);

    $this->get("/jobs/{$job->id}")->assertOk()->assertSee('data-job-status-url', false)->assertSee('Waiting to start')->assertSee('Cancel');
    $this->getJson("/jobs/{$job->id}/status")->assertOk()
        ->assertExactJson(['id' => $job->id, 'status' => 'queued', 'label' => 'Queued', 'stage' => 'Waiting to start', 'progress' => null, 'error' => null, 'finished' => false]);
    $this->get('/activity')->assertSee('data-busy-count', false)->assertSee('1 running');
    $this->getJson('/activity/active')->assertOk()->assertJsonPath('count', 1)->assertJsonPath('jobs.0.resource', 'abdocloud.com');
});

it('cancels a job that has not started, and the queue then skips it', function () {
    Queue::fake();
    $job = app(HostingJobs::class)->start('certificates.renew', 'all certificates');
    $this->post("/jobs/{$job->id}/cancel")->assertSessionHas('status');
    expect($job->fresh()->status)->toBe('cancelled');

    (new RunHostingJob($job->id))->handle(app(HostingJobs::class));
    expect($this->agent->calls)->toBe([])->and($job->fresh()->status)->toBe('cancelled');
    $this->post("/jobs/{$job->id}/cancel")->assertSessionHasErrors('job');
});

it('never interrupts a running job', function () {
    Queue::fake();
    $job = app(HostingJobs::class)->start('certificates.renew', 'all certificates');
    $job->update(['status' => 'running']);
    $this->post("/jobs/{$job->id}/cancel")->assertSessionHasErrors('job');
    expect($job->fresh()->status)->toBe('running');
});

it('fails plainly when the agent is unreachable and when the worker stops', function () {
    $this->agent->answer('tls.renew', new AgentUnavailable('cannot connect to /run/cloudops/agent.sock'));
    $job = app(HostingJobs::class)->start('certificates.renew', 'all certificates')->fresh();
    expect($job->status)->toBe('failed')->and($job->error)->toBe('The certificates could not be checked. The server agent is not reachable.');

    Queue::fake();
    $stuck = app(HostingJobs::class)->start('certificates.renew', 'all certificates');
    (new RunHostingJob($stuck->id))->failed(null);
    expect($stuck->fresh()->status)->toBe('failed')->and($stuck->fresh()->error)->toContain('worker was interrupted');
});

it('lists jobs, deployments and backups together in Activity', function () {
    Queue::fake();
    $shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'name' => 'Shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $shop->deployments()->create(['status' => 'successful', 'trigger' => 'manual', 'ref' => 'main', 'requested_by' => 'user:'.$this->user->id]);
    $shop->backupRuns()->create(['kind' => 'backup', 'status' => 'successful', 'requested_by' => 'scheduler', 'message' => 'database and files, 1.0 MiB']);
    app(HostingJobs::class)->start('domain.secure', 'abdocloud.com', ['zone' => 'abdocloud.com']);

    $this->get('/activity')->assertOk()->assertSee('Secure a domain')->assertSee('abdocloud.com')
        ->assertSee('Deployment #1')->assertSee('Backup')->assertSee('database and files, 1.0 MiB')->assertSee('1 running');
});

it('refuses unknown job types', function () {
    app(HostingJobs::class)->start('shell.execute', 'x');
})->throws(InvalidArgumentException::class);

it('runs a job on behalf of the person who asked for it', function () {
    expect(Actor::actingAs('user:42', fn () => Actor::current()))->toBe('user:42')
        ->and(Actor::current())->toBe('user:'.$this->user->id);
});
