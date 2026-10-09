<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Jobs\RunBackupTask;
use App\Models\Application;
use App\Models\BackupRun;
use App\Models\HealthCheck;
use App\Models\Server;
use App\Models\User;
use App\Monitoring\Monitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed', 'health_path' => '/up',
    ]);
    $this->shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
});

function backupSummary(string $id = '20261008T030000Z'): array
{
    return ['id' => $id, 'slug' => 'shop', 'created_at' => '2026-10-08T03:00:00Z', 'database' => true, 'files' => true,
        'size_bytes' => 3145728, 'sha256' => str_repeat('b', 64), 'location' => 'local'];
}

it('shows a log source and falls back to the Laravel log for an unknown one', function () {
    $this->actingAs(User::factory()->create());
    $this->agent->answer('logs.read', ['lines' => ['[2026-10-08] production.ERROR: password *** failed'], 'truncated' => true])
        ->answer('logs.read', ['lines' => [], 'truncated' => false]);

    $this->get('/applications/shop/logs?source=nginx-access')->assertOk()->assertSee('password *** failed')->assertSee('older lines not shown');
    $this->get('/applications/shop/logs?source=../../etc/shadow')->assertOk()->assertSee('Nothing logged yet');

    expect($this->agent->calls[0]['params'])->toBe(['slug' => 'shop', 'source' => 'nginx-access', 'lines' => 300])
        ->and($this->agent->calls[1]['params']['source'])->toBe('laravel');
});

it('queues Back up now and records the outcome', function () {
    $this->actingAs(User::factory()->create());
    Queue::fake();
    $this->from('/applications/shop')->post('/applications/shop/backups')->assertSessionHas('status');
    $run = BackupRun::query()->sole();
    Queue::assertPushedOn('deployments', RunBackupTask::class, fn (RunBackupTask $j) => $j->runId === $run->id);

    $this->agent->answer('backup.run', ['backup' => backupSummary()]);
    (new RunBackupTask($run->id))->handle($this->agent);
    expect($run->refresh()->status)->toBe('successful')
        ->and($run->backup_id)->toBe('20261008T030000Z')
        ->and($run->message)->toContain('kept on this server');
});

it('restores only with the typed name, through the queue', function () {
    $this->actingAs(User::factory()->create());
    Queue::fake();
    $this->from('/applications/shop')->post('/applications/shop/backups/restore', ['backup_id' => '20261008T030000Z', 'confirm_restore' => 'nope'])
        ->assertSessionHasErrors('confirm_restore');
    $this->from('/applications/shop')->post('/applications/shop/backups/restore', ['backup_id' => '../x', 'confirm_restore' => 'shop'])
        ->assertSessionHasErrors('backup_id');
    Queue::assertNothingPushed();

    $this->from('/applications/shop')->post('/applications/shop/backups/restore', ['backup_id' => '20261008T030000Z', 'confirm_restore' => 'shop'])
        ->assertSessionHas('status');
    $run = BackupRun::query()->sole();
    $this->agent->answer('backup.restore', ['restored' => true, 'database' => true, 'files' => true, 'safety_backup' => '20261009T040000Z']);
    (new RunBackupTask($run->id))->handle($this->agent);

    expect($this->agent->calls[0])->toBe(['op' => 'backup.restore', 'params' => ['slug' => 'shop', 'backup_id' => '20261008T030000Z', 'confirm' => 'shop']])
        ->and($run->refresh()->status)->toBe('successful')
        ->and($run->message)->toContain('saved first as backup 20261009T040000Z');
});

it('deletes a backup only with the typed name', function () {
    $this->actingAs(User::factory()->create());
    $this->from('/applications/shop/backups')->delete('/applications/shop/backups', ['backup_id' => '20261008T030000Z', 'confirm_delete' => 'nope'])
        ->assertSessionHasErrors('confirm_delete');
    $this->from('/applications/shop/backups')->delete('/applications/shop/backups', ['backup_id' => '../../etc', 'confirm_delete' => 'shop'])
        ->assertSessionHasErrors('backup_id');
    expect($this->agent->calls)->toBe([]);
    $this->agent->answer('backup.delete', ['deleted' => true, 'backup_id' => '20261008T030000Z'])
        ->answer('backup.delete', new AgentError('not_found', 'no such backup of this application'));
    $this->from('/applications/shop/backups')->delete('/applications/shop/backups', ['backup_id' => '20261008T030000Z', 'confirm_delete' => 'shop'])
        ->assertSessionHas('status', 'Backup 20261008T030000Z deleted.');
    $this->from('/applications/shop/backups')->delete('/applications/shop/backups', ['backup_id' => '20261008T030000Z', 'confirm_delete' => 'shop'])
        ->assertSessionHasErrors('backup');
    expect($this->agent->calls[0])->toBe(['op' => 'backup.delete', 'params' => ['slug' => 'shop', 'backup_id' => '20261008T030000Z', 'confirm' => 'shop']]);
});

it('records a failed backup with the agent refusal and never runs a task twice', function () {
    $run = $this->shop->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => 'cli:test']);
    $this->agent->answer('backup.run', new AgentError('busy', 'a deployment of this application is running'));
    (new RunBackupTask($run->id))->handle($this->agent);
    (new RunBackupTask($run->id))->handle($this->agent);

    expect($run->refresh()->status)->toBe('failed')
        ->and($run->message)->toContain('busy')
        ->and($this->agent->calls)->toHaveCount(1);
});

it('checks health through Nginx with the application host and its workers', function () {
    Http::fake([
        '127.0.0.1/up' => Http::sequence()->push('ok', 200)->push('down', 500)->push('ok', 200),
    ]);
    $this->agent->answer('worker.status', ['workers' => [['unit' => 'cloudops-shop-worker@1.service', 'active' => 'active']], 'scheduler' => false])
        ->answer('worker.status', ['workers' => [], 'scheduler' => false])
        ->answer('worker.status', ['workers' => [['unit' => 'cloudops-shop-worker@1.service', 'active' => 'failed']], 'scheduler' => false]);
    $monitor = app(Monitor::class);

    $ok = $monitor->check($this->shop);
    $down = $monitor->check($this->shop);
    $workerDown = $monitor->check($this->shop);

    expect($ok->healthy)->toBeTrue()->and($ok->http_status)->toBe(200)->and($ok->workers_active)->toBe(1)
        ->and($down->healthy)->toBeFalse()->and($down->detail)->toBe('health path answered 500')
        ->and($workerDown->healthy)->toBeFalse()->and($workerDown->detail)->toBe('0 of 1 worker(s) active');
    Http::assertSent(fn ($request) => $request->hasHeader('Host', 'shop.example.com'));
});

it('monitors every application and keeps two days of results', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    $this->agent->answer('worker.status', ['workers' => [], 'scheduler' => false]);
    $this->shop->healthChecks()->create(['healthy' => true, 'checked_at' => now()->subDays(3)]);

    $this->artisan('cloudops:monitor')->expectsOutputToContain('shop')->assertExitCode(0);

    expect(HealthCheck::query()->count())->toBe(1)->and(HealthCheck::query()->sole()->healthy)->toBeTrue();
});

it('queues a backup of every application from the console', function () {
    Queue::fake();
    $this->artisan('cloudops:backup', ['--all' => true])->expectsOutputToContain('Backup of shop queued')->assertExitCode(0);
    $this->artisan('cloudops:backup')->assertExitCode(1);
    Queue::assertPushed(RunBackupTask::class, 1);
});

it('schedules the monitor every five minutes and the backups every night', function () {
    $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [$e->command => $e->expression]);
    $monitor = $events->first(fn ($expr, $cmd) => str_contains((string) $cmd, 'cloudops:monitor'));
    $backup = $events->first(fn ($expr, $cmd) => str_contains((string) $cmd, 'cloudops:backup --all'));

    expect($monitor)->toBe('*/5 * * * *')->and($backup)->toBe('30 3 * * *');
});
