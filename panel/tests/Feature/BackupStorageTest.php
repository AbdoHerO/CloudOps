<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Jobs\RunBackupTask;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\BackupKey;
use App\Models\BackupRun;
use App\Models\BackupStorage;
use App\Models\HostingAccount;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;

/*
 * Off-server backups to Cloudflare R2 (D-23): credentials managed in the panel, encrypted at rest,
 * replaced only after a real test, never shown back; backups copied after each local backup,
 * encrypted on the server; nothing remote deleted except the retention, by exact id.
 */

uses(RefreshDatabase::class);

const R2_KEY = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
const R2_SECRET = 'R2secretThatMustNeverAppear0123456789abcdefABCDEF0123456789abcd';
const R2_KEY2 = 'f0e1d2c3b4a5968778695a4b3c2d1e0f';
const R2_SECRET2 = 'AnotherSecretValueAlsoNeverShown0123456789abcdefABCDEF012345678';
const AGE_ID = 'AGE-SECRET-KEY-1QQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQQ';
const AGE_RCPT = 'age1qqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqqq';

beforeEach(function () {
    Queue::fake();
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->admin = User::factory()->create(['name' => 'Admin', 'password' => 'correct horse battery staple']);
    $this->actingAs($this->admin);
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'hosting_account_id' => HostingAccount::main()->id, 'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3',
        'repository_url' => 'git@github.com:example/shop.git', 'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
});

function r2Form(array $over = []): array
{
    return array_merge(['account_id' => str_repeat('a', 32), 'bucket' => 'cloudops-backups', 'region' => 'auto', 'prefix' => 'cloudops/always-free-arm/',
        'access_key_id' => R2_KEY, 'secret_access_key' => R2_SECRET], $over);
}

function r2TestResult(): array
{
    return ['steps' => array_map(fn (string $s): array => ['name' => $s, 'ok' => true, 'duration_ms' => 210], ['upload', 'download_and_verify', 'list', 'delete']),
        'bytes' => 65536, 'duration_ms' => 840];
}

function remoteObject(string $id, bool $complete = true): array
{
    return ['slug' => 'shop', 'id' => $id, 'created_at' => '2026-10-09T03:30:00Z', 'uploaded_at' => '2026-10-09T03:31:00Z', 'size_bytes' => 482133,
        'sha256' => str_repeat('c', 64), 'database' => true, 'files' => true, 'complete' => $complete, 'key' => "cloudops/always-free-arm/backups/shop/{$id}.tar.age"];
}

/** Connect R2 through the panel, as an administrator does, and confirm the recovery key. */
function connectR2(object $test): BackupStorage
{
    $test->agent->answer('backup.remote.test', r2TestResult())->answer('backup.remote.key', ['recipient' => AGE_RCPT, 'identity' => AGE_ID]);
    $test->post('/settings/backup-storage', r2Form())->assertOk();
    $test->post('/settings/backup-storage/key/confirm', ['saved' => '1'])->assertRedirect('/settings/backup-storage');
    $storage = BackupStorage::current();
    $storage->forceFill(['usage_checked_at' => now(), 'usage_bytes' => 482133, 'usage_objects' => 2])->save();

    return $storage;
}

/** Everything the panel keeps that a secret must never reach. */
function storedEverywhere(): string
{
    return json_encode([ActivityEntry::query()->get()->toArray(), AuditEvent::query()->get()->toArray(), BackupRun::query()->get()->toArray(),
        BackupStorage::query()->get()->toArray(), session()->all()]);
}

it('connects the bucket after a real test, keeps the secret encrypted and shows the recovery key once', function () {
    $this->agent->answer('backup.remote.test', r2TestResult())->answer('backup.remote.key', ['recipient' => AGE_RCPT, 'identity' => AGE_ID]);
    $page = $this->post('/settings/backup-storage', r2Form())->assertOk()->assertSee(AGE_ID)->assertSee('Keep it safe')->assertDontSee(R2_SECRET);
    expect($page->headers->get('Cache-Control'))->toContain('no-store');
    expect($this->agent->calls[0]['op'])->toBe('backup.remote.test')
        ->and($this->agent->calls[0]['params'])->toBe(['endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'bucket' => 'cloudops-backups',
            'region' => 'auto', 'prefix' => 'cloudops/always-free-arm/', 'access_key_id' => R2_KEY, 'secret_access_key' => R2_SECRET]);

    $raw = DB::table('backup_storage')->first();
    expect($raw->secret_access_key)->not->toContain(R2_SECRET)->and(Crypt::decryptString($raw->secret_access_key))->toBe(R2_SECRET)
        ->and($raw->access_key_id)->not->toContain(R2_KEY)->and($raw->identity)->not->toContain('AGE-SECRET-KEY')->and($raw->access_key_hint)->toBe('8f90');

    $storage = BackupStorage::current();
    expect($storage->state())->toBe('disabled')->and($storage->canUpload())->toBeFalse(); // waits for the recovery key
    $this->post('/settings/backup-storage/key/confirm', [])->assertSessionHasErrors('saved');
    $this->post('/settings/backup-storage/key/confirm', ['saved' => '1'])->assertRedirect();
    $storage->refresh();
    expect($storage->canUpload())->toBeTrue()->and($storage->state())->toBe('connected');

    $storage->forceFill(['usage_checked_at' => now()])->save();
    $this->get('/settings/backup-storage')->assertOk()->assertSee('…8f90')->assertSee('Connected')
        ->assertDontSee(R2_SECRET)->assertDontSee(R2_KEY)->assertDontSee(AGE_ID);
    expect(storedEverywhere())->not->toContain(R2_SECRET)->not->toContain(R2_KEY)->not->toContain(AGE_ID)
        ->and(ActivityEntry::query()->where('action', 'backup.storage')->pluck('summary')->all())->toContain(
            'Connected the R2 bucket cloudops-backups for off-server backups (key …8f90)', 'Created the backup encryption key (shown once as the recovery key)');
});

it('keeps the working settings when new ones fail the test, and never flashes a secret back', function () {
    connectR2($this);
    $this->agent->answer('backup.remote.test', new AgentError('precondition_failed', 'the storage refused the credentials (check the Access Key ID, the secret and the token\'s bucket permission)'));
    $this->post('/settings/backup-storage', r2Form(['access_key_id' => R2_KEY2, 'secret_access_key' => R2_SECRET2]))
        ->assertSessionHasErrors(['storage' => 'Nothing was changed: the connection test of the new settings failed. The storage refused the credentials (check the Access Key ID, the secret and the token\'s bucket permission)']);
    $storage = BackupStorage::current();
    expect($storage->access_key_id)->toBe(R2_KEY)->and($storage->secret_access_key)->toBe(R2_SECRET)->and($storage->canUpload())->toBeTrue()
        ->and(session()->getOldInput('secret_access_key'))->toBeNull()->and(session()->getOldInput('access_key_id'))->toBeNull()
        ->and(session()->getOldInput('bucket'))->toBe('cloudops-backups')
        ->and(storedEverywhere())->not->toContain(R2_SECRET2);
});

it('keeps the saved key when the fields are left empty, and rotates it after a successful test', function () {
    connectR2($this);
    $this->agent->answer('backup.remote.test', r2TestResult());
    $this->post('/settings/backup-storage', r2Form(['access_key_id' => '', 'secret_access_key' => '', 'prefix' => 'cloudops/new-folder/']))->assertRedirect('/settings/backup-storage');
    expect(end($this->agent->calls)['params'])->toMatchArray(['access_key_id' => R2_KEY, 'secret_access_key' => R2_SECRET, 'prefix' => 'cloudops/new-folder/'])
        ->and(BackupStorage::current()->secret_access_key)->toBe(R2_SECRET)->and(BackupStorage::current()->prefix)->toBe('cloudops/new-folder/');

    // a test of the form saves nothing
    $this->agent->answer('backup.remote.test', r2TestResult());
    $this->post('/settings/backup-storage/test', r2Form(['access_key_id' => R2_KEY2, 'secret_access_key' => R2_SECRET2]))->assertSessionHas('status');
    expect(BackupStorage::current()->access_key_id)->toBe(R2_KEY);

    $this->agent->answer('backup.remote.test', r2TestResult());
    $this->post('/settings/backup-storage', r2Form(['access_key_id' => R2_KEY2, 'secret_access_key' => R2_SECRET2]))->assertRedirect();
    $storage = BackupStorage::current();
    expect($storage->access_key_id)->toBe(R2_KEY2)->and($storage->secret_access_key)->toBe(R2_SECRET2)->and($storage->access_key_hint)->toBe('1e0f')
        ->and($storage->recipient)->toBe(AGE_RCPT) // the backup key is not touched: old copies stay readable
        ->and(ActivityEntry::query()->latest('id')->value('summary'))->toBe('Replaced the R2 access key (now …1e0f) after a successful test')
        ->and(storedEverywhere())->not->toContain(R2_SECRET2)->not->toContain(R2_KEY2);
});

it('copies every backup off the server after it is taken, and keeps the newest by exact id', function () {
    $storage = connectR2($this);
    $storage->forceFill(['retention' => 2])->save();
    $run = $this->shop->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => "user:{$this->admin->id}"]);
    $this->agent->answer('backup.run', ['backup' => ['id' => '20261009T033000Z', 'slug' => 'shop', 'created_at' => '2026-10-09T03:30:00Z', 'database' => true, 'files' => true,
        'size_bytes' => 400000, 'sha256' => str_repeat('d', 64), 'location' => 'local']])
        ->answer('backup.remote.upload', ['object' => remoteObject('20261009T033000Z')])
        ->answer('backup.remote.list', ['objects' => [remoteObject('20261009T033000Z'), remoteObject('20261008T033000Z'), remoteObject('20261007T033000Z'), remoteObject('20261006T033000Z', false)],
            'usage' => ['objects' => 7, 'bytes' => 1500000]])
        ->answer('backup.remote.delete', ['deleted' => true, 'backup_id' => '20261007T033000Z']);
    (new RunBackupTask($run->id))->handle($this->agent);

    $run->refresh();
    expect($run->status)->toBe('successful')->and($run->remote_status)->toBe('uploaded')->and($run->remote_sha256)->toBe(str_repeat('c', 64));
    $upload = collect($this->agent->calls)->firstWhere('op', 'backup.remote.upload')['params'];
    expect($upload)->toMatchArray(['recipient' => AGE_RCPT, 'slug' => 'shop', 'backup_id' => '20261009T033000Z', 'secret_access_key' => R2_SECRET]);
    $deletes = collect($this->agent->calls)->where('op', 'backup.remote.delete')->pluck('params.backup_id')->all();
    expect($deletes)->toBe(['20261007T033000Z']) // only the oldest complete copy beyond 2; never the incomplete one
        ->and(BackupStorage::current()->state())->toBe('operational');

    // a failed copy: the local backup stands, the failure is recorded in plain words
    $run2 = $this->shop->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => 'scheduler']);
    $this->agent->answer('backup.run', ['backup' => ['id' => '20261010T033000Z', 'slug' => 'shop', 'created_at' => '2026-10-10T03:30:00Z', 'database' => true, 'files' => true,
        'size_bytes' => 400000, 'sha256' => str_repeat('e', 64), 'location' => 'local']])
        ->answer('backup.remote.upload', new AgentError('operation_failed', 'the storage could not be reached'));
    (new RunBackupTask($run2->id))->handle($this->agent);
    $run2->refresh();
    expect($run2->status)->toBe('successful')->and($run2->remote_status)->toBe('failed')->and($run2->remote_message)->toBe('The storage could not be reached')
        ->and(BackupStorage::current()->state())->toBe('error');
});

it('stops copying when turned off, and disconnecting deletes nothing remote', function () {
    connectR2($this);
    $this->post('/settings/backup-storage/toggle')->assertSessionHas('status');
    expect(BackupStorage::current()->enabled)->toBeFalse();
    $run = $this->shop->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => 'scheduler']);
    $this->agent->answer('backup.run', ['backup' => ['id' => '20261009T033000Z', 'slug' => 'shop', 'created_at' => '2026-10-09T03:30:00Z', 'database' => false, 'files' => true,
        'size_bytes' => 1000, 'sha256' => str_repeat('d', 64), 'location' => 'local']]);
    (new RunBackupTask($run->id))->handle($this->agent);
    expect($run->fresh()->remote_status)->toBe('skipped');

    $this->delete('/settings/backup-storage')->assertSessionHas('status');
    $storage = BackupStorage::current();
    expect($storage->access_key_id)->toBeNull()->and($storage->secret_access_key)->toBeNull()->and($storage->identity)->toBe(AGE_ID) // the recovery key stays
        ->and(collect($this->agent->calls)->pluck('op')->all())->not->toContain('backup.remote.delete')
        ->and($storage->state())->toBe('not_configured');
});

it('keeps backup storage to administrators', function () {
    connectR2($this);
    foreach (['owner', 'developer', 'viewer'] as $role) {
        $user = User::factory()->create(['is_admin' => false]);
        HostingAccount::main()->users()->attach($user->id, ['role' => $role]);
        $this->actingAs($user);
        $this->get('/settings/backup-storage')->assertForbidden();
        $this->post('/settings/backup-storage', r2Form())->assertForbidden();
        $this->post('/settings/backup-storage/test', r2Form())->assertForbidden();
        $this->post('/settings/backup-storage/key/reveal', ['password' => 'x'])->assertForbidden();
        $this->post('/settings/backup-storage/toggle')->assertForbidden();
        $this->delete('/settings/backup-storage')->assertForbidden();
    }
    expect(BackupStorage::current()->access_key_id)->toBe(R2_KEY);
});

it('shows the off-server copies on the website, checks one and brings one back, by role', function () {
    connectR2($this);
    $local = ['id' => '20261009T033000Z', 'slug' => 'shop', 'created_at' => '2026-10-09T03:30:00Z', 'database' => true, 'files' => true, 'size_bytes' => 400000,
        'sha256' => str_repeat('d', 64), 'location' => 'local'];
    $this->agent->answer('backup.list', ['backups' => [$local], 'destination' => ['kind' => 'local', 'off_server' => false]])
        ->answer('backup.remote.list', ['objects' => [remoteObject('20261009T033000Z'), remoteObject('20261001T033000Z')], 'usage' => ['objects' => 4, 'bytes' => 964266]]);
    $this->get('/applications/shop/backups')->assertOk()->assertSee('Every backup is also copied off the server')->assertSee('In R2')
        ->assertSee('Bring back')->assertSee('20261001T033000Z')->assertDontSee(R2_SECRET)->assertDontSee(AGE_ID);

    $this->agent->answer('backup.remote.list', ['objects' => [remoteObject('20261001T033000Z')], 'usage' => ['objects' => 2, 'bytes' => 482133]])
        ->answer('backup.remote.verify', ['verified' => true, 'object' => remoteObject('20261001T033000Z')]);
    $this->post('/applications/shop/backups/remote/verify', ['backup_id' => '20261001T033000Z'])->assertSessionHas('status');
    expect(end($this->agent->calls))->toMatchArray(['op' => 'backup.remote.verify'])
        ->and(end($this->agent->calls)['params'])->toMatchArray(['identity' => AGE_ID, 'backup_id' => '20261001T033000Z']);

    $this->agent->answer('backup.remote.list', ['objects' => [remoteObject('20261001T033000Z')], 'usage' => ['objects' => 2, 'bytes' => 482133]])
        ->answer('backup.remote.fetch', ['backup' => array_merge($local, ['id' => '20261001T033000Z'])]);
    $this->post('/applications/shop/backups/remote/fetch', ['backup_id' => '20261001T033000Z'])->assertSessionHas('status');

    $dev = User::factory()->create(['is_admin' => false]);
    HostingAccount::main()->users()->attach($dev->id, ['role' => 'developer']);
    $this->actingAs($dev);
    $this->delete('/applications/shop/backups/remote', ['backup_id' => '20261001T033000Z', 'confirm_delete' => 'shop'])->assertForbidden();
    $this->actingAs($this->admin);
    $this->agent->answer('backup.remote.delete', ['deleted' => true, 'backup_id' => '20261001T033000Z']);
    $this->delete('/applications/shop/backups/remote', ['backup_id' => '20261001T033000Z', 'confirm_delete' => 'nope'])->assertSessionHasErrors('confirm_delete');
    $this->delete('/applications/shop/backups/remote', ['backup_id' => '20261001T033000Z', 'confirm_delete' => 'shop'])->assertSessionHas('status');
    expect(storedEverywhere())->not->toContain(R2_SECRET)->not->toContain(AGE_ID);
});

it('shows the recovery key again only with the password, and takes one back on a new server', function () {
    connectR2($this);
    $this->post('/settings/backup-storage/key/reveal', ['password' => 'wrong'])->assertSessionHasErrors('password');
    $page = $this->post('/settings/backup-storage/key/reveal', ['password' => 'correct horse battery staple'])->assertOk()->assertSee(AGE_ID);
    expect($page->headers->get('Cache-Control'))->toContain('no-store');

    $other = 'AGE-SECRET-KEY-1'.str_repeat('Z', 58);
    $empty = ['objects' => [], 'usage' => ['objects' => 0, 'bytes' => 0]];
    // another key, by default: kept to read the copies made with it; the current key stays
    $this->agent->answer('backup.remote.key', ['recipient' => 'age1'.str_repeat('z', 58)])->answer('backup.remote.list', $empty);
    $this->post('/settings/backup-storage/key/import', ['identity' => $other])->assertSessionHas('status');
    expect(BackupStorage::current()->identity)->toBe(AGE_ID)->and(BackupKey::query()->sole()->identity)->toBe($other);
    // as the current key: proven through the bucket first, and the key it replaces is kept, never discarded
    $this->agent->answer('backup.remote.key', ['recipient' => 'age1'.str_repeat('z', 58)])->answer('backup.remote.test', r2TestResult())->answer('backup.remote.list', $empty);
    $this->post('/settings/backup-storage/key/import', ['identity' => $other, 'use' => 'current'])->assertSessionHas('status');
    expect(BackupStorage::current()->identity)->toBe($other)->and(BackupStorage::current()->recipient)->toBe('age1'.str_repeat('z', 58))
        ->and(BackupKey::query()->sole()->identity)->toBe(AGE_ID)->and(BackupKey::query()->sole()->recipient)->toBe(AGE_RCPT)
        ->and(storedEverywhere())->not->toContain($other);
});

it('warns before the free allowance, from what it can measure', function () {
    $storage = connectR2($this);
    $storage->forceFill(['usage_bytes' => 9_200_000_000, 'warn_storage_gb' => 8, 'ops_month' => now()->format('Y-m'), 'class_a_ops' => 900_000])->save();
    $this->get('/settings/backup-storage')->assertOk()->assertSee('above your warning level')->assertSee('9.20 GB')
        ->assertSee('Estimates of CloudOps')->assertSee('not billing data');
    $this->put('/settings/backup-storage/limits', ['retention' => 30, 'warn_storage_gb' => 9.5, 'warn_class_a' => 950000, 'warn_class_b' => 9000000])->assertSessionHas('status');
    expect(BackupStorage::current()->retention)->toBe(30);
});

it('checks the off-server backups end to end from the command line, never printing a credential', function () {
    connectR2($this);
    $this->agent->answer('backup.remote.test', r2TestResult())
        ->answer('backup.remote.test', new AgentError('precondition_failed', 'the storage refused the credentials (check the Access Key ID, the secret and the token\'s bucket permission)'))
        ->answer('backup.run', ['backup' => ['id' => '20261009T120000Z', 'slug' => 'shop', 'created_at' => '2026-10-09T12:00:00Z', 'database' => true, 'files' => true,
            'size_bytes' => 400000, 'sha256' => str_repeat('d', 64), 'location' => 'local']])
        ->answer('backup.remote.upload', ['object' => remoteObject('20261009T120000Z')])
        ->answer('backup.remote.list', ['objects' => [remoteObject('20261009T120000Z')], 'usage' => ['objects' => 2, 'bytes' => 482300]])
        ->answer('backup.remote.list', ['objects' => [remoteObject('20261009T120000Z')], 'usage' => ['objects' => 2, 'bytes' => 482300]])
        ->answer('backup.remote.verify', ['verified' => true, 'object' => remoteObject('20261009T120000Z')])
        ->answer('backup.remote.delete', ['deleted' => true, 'backup_id' => '20261009T120000Z'])
        ->answer('backup.remote.list', ['objects' => [], 'usage' => ['objects' => 0, 'bytes' => 0]]);
    $this->artisan('cloudops:backup:remote-check', ['slug' => 'shop'])
        ->expectsOutputToContain('[pass] connection test')
        ->expectsOutputToContain('[pass] a wrong secret is refused')
        ->expectsOutputToContain('[pass] downloaded, decrypted, every checksum matches')
        ->expectsOutputToContain('Remote backup check: all passed')
        ->doesntExpectOutputToContain(R2_SECRET)->doesntExpectOutputToContain(R2_KEY)->doesntExpectOutputToContain(AGE_ID)
        ->assertSuccessful();
    $wrong = collect($this->agent->calls)->where('op', 'backup.remote.test')->last()['params']['secret_access_key'];
    expect($wrong)->toBe(strrev(R2_SECRET));

    $this->artisan('cloudops:backup:remote-check', ['slug' => 'shop', '--restore' => true])->assertFailed(); // a real website: never restored over
});
