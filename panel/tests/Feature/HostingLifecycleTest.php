<?php

use App\Agent\Agent;
use App\Jobs\RunBackupTask;
use App\Jobs\RunDeployment;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\BackupRun;
use App\Models\BackupStorage;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SimulatedServer;

/*
 * A website's life beyond creation, against the simulated server (every request and answer
 * checked against the agent's contracts): DNS that follows its addresses, suspension and
 * resumption, a final backup kept when it is deleted, those kept backups (on the server and in
 * R2) listed and deleted in Settings, never adopted silently by a new website of the same name,
 * and an upload website restored from a backup with its files published again.
 */

uses(RefreshDatabase::class);

const HL_SECRET = 'R2secretThatMustNeverAppear0123456789abcdefABCDEF0123456789abcd';

beforeEach(function () {
    Queue::fake();
    $this->dir = sys_get_temp_dir().'/cloudops-hl-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $this->dir, 'cloudops.server.public_ip' => '51.170.131.166']);
    $this->server = new SimulatedServer($this->dir);
    $this->server->r2Secret = HL_SECRET;
    app()->instance(Agent::class, $this->server);
    $this->admin = User::factory()->create(['name' => 'Admin', 'is_admin' => true]);
    $this->actingAs($this->admin);
    $this->domain = Domain::query()->create(['hosting_account_id' => HostingAccount::main()->id, 'name' => 'abdocloud.com', 'verified_at' => now(), 'dns_connected' => true]);
    $this->server->dnsTokens['abdocloud.com'] = true;
});

afterEach(function () {
    @rmdir($this->dir);
});

function hlCreate(object $test, string $slug = 'shop', array $over = []): void
{
    $test->post('/applications', $over + ['name' => 'Shop', 'slug' => $slug, 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => "{$slug}.abdocloud.com",
        'repository_url' => 'git@github.com:example/shop.git', 'branch' => 'main'])->assertRedirect()->assertSessionHasNoErrors();
}

function hlRecords(object $test): array
{
    return collect($test->server->records['abdocloud.com'] ?? [])->pluck('name')->sort()->values()->all();
}

it('creates and removes the DNS records that follow a website\'s addresses, never the domain\'s own name or www', function () {
    hlCreate($this);
    expect(hlRecords($this))->toBe(['shop.abdocloud.com'])
        ->and($this->server->records['abdocloud.com'][0])->toMatchArray(['type' => 'A', 'content' => '51.170.131.166', 'proxied' => true, 'managed' => true]);

    $this->post('/applications/shop/domains', ['hostname' => 'api.abdocloud.com'])->assertSessionHas('status', fn (string $s): bool => str_contains($s, 'Its DNS record was created'));
    $this->post('/applications/shop/domains', ['hostname' => 'www.abdocloud.com'])->assertSessionHasNoErrors();
    expect(hlRecords($this))->toBe(['api.abdocloud.com', 'shop.abdocloud.com', 'www.abdocloud.com']);

    $this->delete('/applications/shop/domains', ['hostname' => 'api.abdocloud.com'])->assertSessionHas('status', fn (string $s): bool => str_contains($s, 'was deleted'));
    $this->delete('/applications/shop/domains', ['hostname' => 'www.abdocloud.com'])->assertSessionHasNoErrors();
    expect(hlRecords($this))->toBe(['shop.abdocloud.com', 'www.abdocloud.com']); // www stays: the parked page may serve it

    // a record CloudOps did not make is never deleted
    $this->server->records['abdocloud.com'][] = ['id' => str_repeat('e', 32), 'type' => 'A', 'name' => 'mail.abdocloud.com', 'content' => '192.0.2.1', 'proxied' => false, 'ttl' => 1, 'managed' => false];
    $this->post('/applications/shop/domains', ['hostname' => 'mail.abdocloud.com']);
    $this->delete('/applications/shop/domains', ['hostname' => 'mail.abdocloud.com']);
    expect(collect($this->server->records['abdocloud.com'])->firstWhere('name', 'mail.abdocloud.com'))->not->toBeNull()
        ->and(ActivityEntry::query()->where('action', 'domain.dns')->count())->toBeGreaterThanOrEqual(3);
});

it('suspends a website and resumes it, for its owners only, and waits with deployments meanwhile', function () {
    hlCreate($this);
    $this->post('/applications/shop/suspend', ['confirm_suspend' => 'nope'])->assertSessionHasErrors('confirm_suspend');
    $this->post('/applications/shop/suspend', ['confirm_suspend' => 'shop'])->assertSessionHas('status');
    $app = Application::query()->where('slug', 'shop')->sole();
    expect($app->suspended_at)->not->toBeNull()->and($this->server->apps['shop']['suspended'] ?? false)->toBeTrue();
    $this->get('/applications/shop')->assertOk()->assertSee('This website is suspended.');
    $this->get('/applications')->assertOk()->assertSee('Suspended');
    $this->get('/applications/shop/settings')->assertOk()->assertSee('Resume the website');
    $this->post('/applications/shop/deployments')->assertSessionHasErrors('deploy');
    Queue::assertNotPushed(RunDeployment::class);
    $this->artisan('cloudops:monitor')->assertSuccessful();
    expect($app->healthChecks()->count())->toBe(0); // a suspended website is not reported unhealthy

    $dev = User::factory()->create(['is_admin' => false]);
    HostingAccount::main()->users()->attach($dev->id, ['role' => 'developer']);
    $this->actingAs($dev)->post('/applications/shop/resume')->assertForbidden();
    $this->actingAs($this->admin)->post('/applications/shop/resume')->assertSessionHas('status');
    expect($app->fresh()->suspended_at)->toBeNull()->and($this->server->apps['shop'])->not->toHaveKey('suspended')
        ->and(ActivityEntry::query()->whereIn('action', ['website.suspend', 'website.resume'])->count())->toBe(2);
});

it('keeps a final backup when a website is deleted, shows it under Kept backups, and lets only an administrator reuse it on purpose', function () {
    hlCreate($this);
    $this->delete('/applications/shop', ['confirm' => 'shop'])->assertRedirect();
    $ops = collect($this->server->calls)->pluck('op')->all();
    expect(array_search('backup.run', $ops, true))->toBeLessThan(array_search('app.delete', $ops, true)) // the final backup comes first
        ->and($this->server->backups['shop'])->toHaveCount(1)
        ->and(hlRecords($this))->toBe([]); // its address's record went with it

    $this->get('/settings/kept-backups')->assertOk()->assertSee('shop')->assertSee('1 backup');

    // a new website of the same name: refused, with the choice offered to the administrator
    $this->post('/applications', ['name' => 'Shop', 'slug' => 'shop', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'shop.abdocloud.com',
        'repository_url' => 'git@github.com:example/shop.git', 'branch' => 'main'])->assertSessionHasErrors('slug')->assertSessionHas('offer_adopt', true);
    $owner = User::factory()->create(['is_admin' => false]);
    HostingAccount::main()->users()->attach($owner->id, ['role' => 'owner']);
    $this->actingAs($owner)->post('/applications', ['name' => 'Shop', 'slug' => 'shop', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'shop.abdocloud.com',
        'repository_url' => 'git@github.com:example/shop.git', 'branch' => 'main', 'adopt_backups' => '1'])
        ->assertSessionHasErrors(['slug' => 'That is already in use on this server.']); // an owner cannot adopt, and learns nothing more
    expect(Application::query()->where('slug', 'shop')->exists())->toBeFalse();

    $this->actingAs($this->admin);
    hlCreate($this, 'shop', ['adopt_backups' => '1']);
    $this->get('/applications/shop/backups')->assertOk()->assertSee($this->server->backups['shop'][0]['id']);
    $this->get('/settings/kept-backups')->assertOk()->assertSee('No kept backup');
});

it('deletes kept backups on the server and in R2 with the former website\'s name typed, never an existing website\'s', function () {
    $this->post('/settings/backup-storage', ['account_id' => str_repeat('a', 32), 'bucket' => 'cloudops-backups', 'region' => 'auto',
        'prefix' => 'cloudops/always-free-arm/', 'access_key_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'secret_access_key' => HL_SECRET])->assertOk();
    $this->post('/settings/backup-storage/key/confirm', ['saved' => '1']);
    $recipient = (string) BackupStorage::current()->recipient;
    $this->server->backups['oldsite'] = [['id' => '20261001T033000Z', 'slug' => 'oldsite', 'created_at' => '2026-10-01T03:30:00Z', 'database' => true, 'files' => true,
        'source' => false, 'size_bytes' => 1000, 'sha256' => str_repeat('d', 64), 'location' => 'local']];
    foreach (['20261001T033000Z', '20261002T033000Z'] as $id) {
        $this->server->remote['oldsite'][$id] = ['slug' => 'oldsite', 'id' => $id, 'created_at' => '2026-10-01T03:30:00Z', 'uploaded_at' => '2026-10-01T03:31:00Z',
            'size_bytes' => 1312, 'sha256' => str_repeat('c', 64), 'database' => true, 'files' => true, 'complete' => true,
            'key' => "cloudops/always-free-arm/backups/oldsite/{$id}.tar.age", 'recipient' => $recipient];
    }
    hlCreate($this);

    $this->get('/settings/kept-backups')->assertOk()->assertSee('oldsite')->assertSee('2 copies')->assertDontSee('shop.abdocloud.com');
    // a website named like the R2 copies is refused too
    $this->post('/applications', ['name' => 'Old', 'slug' => 'oldsite', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'old.abdocloud.com',
        'repository_url' => 'git@github.com:example/old.git', 'branch' => 'main'])->assertSessionHasErrors('slug');

    $this->post('/settings/kept-backups/remote/verify', ['slug' => 'oldsite', 'backup_id' => '20261001T033000Z'])->assertSessionHas('status');
    $this->delete('/settings/kept-backups/remote', ['slug' => 'oldsite', 'confirm' => 'nope'])->assertSessionHasErrors('confirm');
    $this->delete('/settings/kept-backups/remote', ['slug' => 'shop', 'confirm' => 'shop'])->assertStatus(422); // an existing website: its own page
    $this->delete('/settings/kept-backups/remote', ['slug' => 'oldsite', 'confirm' => 'oldsite'])->assertSessionHas('status', 'Deleted 2 off-server copies of oldsite from R2.');
    expect($this->server->remote['oldsite'] ?? [])->toBe([]);

    $this->delete('/settings/kept-backups/local', ['slug' => 'oldsite', 'backup_id' => '20261001T033000Z', 'confirm' => 'oldsite'])->assertSessionHas('status');
    expect($this->server->backups)->not->toHaveKey('oldsite')
        ->and(ActivityEntry::query()->where('action', 'backup.kept')->count())->toBe(3);

    $dev = User::factory()->create(['is_admin' => false]);
    HostingAccount::main()->users()->attach($dev->id, ['role' => 'owner']);
    $this->actingAs($dev)->get('/settings/kept-backups')->assertForbidden();
});

it('restores an upload website with its files, then publishes them', function () {
    $this->server->apps['site'] = ['slug' => 'site', 'type' => 'php', 'php_version' => '8.3', 'node_version' => null, 'hostnames' => ['site.abdocloud.com'],
        'document_root' => '.', 'health_path' => '/', 'source' => 'upload', 'repository' => null, 'linux_user' => 'co-site', 'created_at' => '2026-10-09T10:00:00Z',
        'current_release' => '20261009T100000Z', 'database' => null, 'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false];
    $app = Server::query()->firstOrFail()->applications()->create(['hosting_account_id' => HostingAccount::main()->id, 'slug' => 'site', 'type' => 'php',
        'php_version' => '8.3', 'source' => 'upload', 'repository_url' => '', 'repository_branch' => 'upload', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed']);
    $backup = $app->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => 'scheduler']);
    (new RunBackupTask($backup->id))->handle($this->server);
    expect($backup->fresh()->message)->toContain('website files');

    $this->post('/applications/site/backups/restore', ['backup_id' => $backup->fresh()->backup_id, 'confirm_restore' => 'site'])->assertSessionHas('status');
    $restore = BackupRun::query()->where('kind', 'restore')->sole();
    (new RunBackupTask($restore->id))->handle($this->server);
    expect($restore->fresh()->status)->toBe('successful')
        ->and($restore->fresh()->message)->toContain('website files')->toContain('health check')->toContain('being published');
    Queue::assertPushed(RunDeployment::class);
});

it('removes the DNS record CloudOps made when the website is deleted from the command line too', function () {
    hlCreate($this, 'shop');
    expect(hlRecords($this))->toBe(['shop.abdocloud.com']);
    $this->artisan('cloudops:app:delete', ['slug' => 'shop', '--confirm' => 'shop'])->assertSuccessful();
    expect(hlRecords($this))->toBe([])->and(Application::query()->where('slug', 'shop')->exists())->toBeFalse();
});
