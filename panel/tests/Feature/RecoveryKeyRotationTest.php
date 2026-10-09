<?php

use App\Agent\Agent;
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
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;
use Tests\Support\SimulatedServer;

/*
 * A new recovery key (D-23), against a simulated server whose R2 copies remember the key they were
 * encrypted to and open only with it (as age does on the real server). The new key is shown once,
 * put in use only after it is confirmed and proven, and the previous key is kept until no copy
 * needs it: copies made before and after the new key both restore.
 */

uses(RefreshDatabase::class);

const RK_PASSWORD = 'correct horse battery staple';
const RK_SECRET = 'R2secretThatMustNeverAppear0123456789abcdefABCDEF0123456789abcd';

beforeEach(function () {
    Queue::fake();
    $this->dir = sys_get_temp_dir().'/cloudops-rk-'.bin2hex(random_bytes(4));
    $this->server = new SimulatedServer($this->dir);
    $this->server->r2Secret = RK_SECRET;
    app()->instance(Agent::class, $this->server);
    $this->admin = User::factory()->create(['name' => 'Admin', 'password' => RK_PASSWORD]);
    $this->actingAs($this->admin);
    rkWebsite($this, 'shop');
});

afterEach(function () {
    @rmdir($this->dir);
});

/** A website in the panel and on the simulated server. */
function rkWebsite(object $test, string $slug): Application
{
    $test->server->apps[$slug] = ['slug' => $slug, 'database' => ['name' => "co_{$slug}", 'user' => "co_{$slug}"]];
    $test->server->backups[$slug] = [];

    return Server::query()->firstOrFail()->applications()->create([
        'hosting_account_id' => HostingAccount::main()->id, 'slug' => $slug, 'type' => 'laravel', 'php_version' => '8.3',
        'repository_url' => "git@github.com:example/{$slug}.git", 'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
}

/** Connect the bucket as the administrator does: the first key is made and confirmed. */
function rkConnect(object $test): string
{
    $test->post('/settings/backup-storage', ['account_id' => str_repeat('a', 32), 'bucket' => 'cloudops-backups', 'region' => 'auto',
        'prefix' => 'cloudops/always-free-arm/', 'access_key_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'secret_access_key' => RK_SECRET])->assertOk();
    $test->post('/settings/backup-storage/key/confirm', ['saved' => '1'])->assertRedirect('/settings/backup-storage');

    return (string) BackupStorage::current()->identity;
}

/** A backup of the website through the panel's job: taken, then copied to R2. */
function rkBackup(object $test, string $slug = 'shop'): string
{
    $run = Application::query()->where('slug', $slug)->firstOrFail()->backupRuns()->create(['kind' => 'backup', 'status' => 'pending', 'requested_by' => 'scheduler']);
    (new RunBackupTask($run->id))->handle($test->server);
    $run->refresh();
    expect($run->status)->toBe('successful')->and($run->remote_status)->toBe('uploaded');

    return (string) $run->backup_id;
}

/** Make a new key with the password and put it in use. */
function rkRotate(object $test): string
{
    $test->post('/settings/backup-storage/key/new', ['password' => RK_PASSWORD])->assertOk();
    $new = (string) BackupStorage::current()->pending_identity;
    $test->post('/settings/backup-storage/key/activate', ['saved' => '1'])->assertSessionHas('status')->assertSessionDoesntHaveErrors();

    return $new;
}

/** The identity the panel sent for the last call of an operation on a backup id. */
function rkIdentityUsed(object $test, string $op, string $id): ?string
{
    $call = collect($test->server->calls)->filter(fn (array $c): bool => $c['op'] === $op && ($c['params']['backup_id'] ?? null) === $id)->last();

    return $call['params']['identity'] ?? null;
}

/** Everything the panel keeps that a key must never reach in clear. */
function rkStoredEverywhere(): string
{
    return json_encode([ActivityEntry::query()->get()->toArray(), AuditEvent::query()->get()->toArray(), BackupRun::query()->get()->toArray(),
        BackupStorage::query()->get()->toArray(), BackupKey::query()->get()->toArray(), DB::table('backup_keys')->get()->all(),
        DB::table('backup_storage')->get()->all(), session()->all()]);
}

it('makes a new recovery key only with the password, shows it once, and keeps the current key in use until it is proven', function () {
    $old = rkConnect($this);
    $keyCalls = fn (): int => collect($this->server->calls)->where('op', 'backup.remote.key')->count();
    $before = $keyCalls();

    $this->post('/settings/backup-storage/key/new', ['password' => 'wrong'])->assertSessionHasErrors('password_new');
    expect(BackupStorage::current()->hasPendingKey())->toBeFalse()->and($keyCalls())->toBe($before);

    $page = $this->post('/settings/backup-storage/key/new', ['password' => RK_PASSWORD])->assertOk()
        ->assertSee('Your new backup recovery key')->assertSee('Nothing changes until you confirm')->assertDontSee($old);
    $storage = BackupStorage::current();
    $new = (string) $storage->pending_identity;
    expect($new)->toStartWith('AGE-SECRET-KEY-1')->not->toBe($old)
        ->and($page->getContent())->toContain($new)
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and(DB::table('backup_storage')->value('pending_identity'))->not->toContain('AGE-SECRET-KEY') // encrypted at rest
        ->and($storage->identity)->toBe($old)->and($storage->recipient)->toBe(SimulatedServer::recipientOf($old));

    // shown once: never again on the settings page, nor in the session
    $this->get('/settings/backup-storage')->assertOk()->assertSee('A new recovery key waits')->assertDontSee($new)->assertDontSee($old);
    expect(json_encode(session()->all()))->not->toContain($new);

    // until it is confirmed and proven, copies are still encrypted to the current key
    $id = rkBackup($this);
    expect($this->server->remote['shop'][$id]['recipient'])->toBe(SimulatedServer::recipientOf($old));

    $this->post('/settings/backup-storage/key/activate', [])->assertSessionHasErrors('saved');
    $this->post('/settings/backup-storage/key/discard')->assertSessionHas('status');
    expect(BackupStorage::current()->hasPendingKey())->toBeFalse()->and(BackupStorage::current()->identity)->toBe($old)
        ->and(BackupKey::query()->count())->toBe(0)
        ->and(rkStoredEverywhere())->not->toContain($new)->not->toContain($old);
});

it('restores both a copy made before and a copy made after a new recovery key, each with its own key', function () {
    $old = rkConnect($this);
    $before = rkBackup($this);

    $new = rkRotate($this);
    $storage = BackupStorage::current();
    $kept = BackupKey::query()->sole();
    expect($storage->identity)->toBe($new)->and($storage->recipient)->toBe(SimulatedServer::recipientOf($new))
        ->and($kept->identity)->toBe($old)->and($kept->recipient)->toBe(SimulatedServer::recipientOf($old))->and($kept->origin)->toBe('replaced')
        ->and($kept->copies)->toBe(1)
        ->and(DB::table('backup_keys')->value('identity'))->not->toContain('AGE-SECRET-KEY'); // encrypted at rest
    // the new key was proven through the bucket (encrypted, read back, decrypted) before the switch
    $proof = collect($this->server->calls)->where('op', 'backup.remote.test')->last();
    expect($proof['params']['recipient'])->toBe(SimulatedServer::recipientOf($new))->and($proof['params']['identity'])->toBe($new);

    $after = rkBackup($this);
    expect($this->server->remote['shop'][$before]['recipient'])->toBe(SimulatedServer::recipientOf($old)) // the old copy is not changed
        ->and($this->server->remote['shop'][$after]['recipient'])->toBe(SimulatedServer::recipientOf($new));

    $this->server->backups['shop'] = []; // the server lost its local backups
    $this->get('/applications/shop/backups')->assertOk()->assertSee('Current key')->assertSee('Previous key '.BackupKey::fingerprint($kept->recipient))
        ->assertDontSee($old)->assertDontSee($new);

    foreach ([$before => $old, $after => $new] as $id => $key) {
        $this->post('/applications/shop/backups/remote/verify', ['backup_id' => $id])->assertSessionHas('status')->assertSessionDoesntHaveErrors();
        expect(rkIdentityUsed($this, 'backup.remote.verify', $id))->toBe($key);

        $this->post('/applications/shop/backups/remote/fetch', ['backup_id' => $id])->assertSessionHas('status')->assertSessionDoesntHaveErrors();
        expect(rkIdentityUsed($this, 'backup.remote.fetch', $id))->toBe($key)
            ->and(collect($this->server->backups['shop'])->pluck('id'))->toContain($id);

        $this->post('/applications/shop/backups/restore', ['backup_id' => $id, 'confirm_restore' => 'shop'])->assertSessionHas('status');
        $run = BackupRun::query()->where('kind', 'restore')->where('backup_id', $id)->sole();
        (new RunBackupTask($run->id))->handle($this->server);
        expect($run->fresh()->status)->toBe('successful');
    }
    expect(collect($this->server->calls)->where('op', 'backup.restore')->pluck('params.backup_id')->all())->toBe([$before, $after])
        ->and(rkStoredEverywhere())->not->toContain($old)->not->toContain($new)
        ->and(ActivityEntry::query()->where('action', 'backup.storage')->pluck('summary')->implode("\n"))
        ->toContain('Put the new recovery key '.BackupKey::fingerprint(SimulatedServer::recipientOf($new)).' in use after proving it through the bucket');
});

it('changes nothing when the new key cannot be proven through the bucket', function () {
    $old = rkConnect($this);
    rkBackup($this);
    $this->post('/settings/backup-storage/key/new', ['password' => RK_PASSWORD])->assertOk();
    $pending = (string) BackupStorage::current()->pending_identity;

    $this->server->remoteDown = true;
    $this->post('/settings/backup-storage/key/activate', ['saved' => '1'])
        ->assertSessionHasErrors(['storage' => 'The new key could not be proven through the bucket: The storage could not be reached The current key stays in use.']);
    $storage = BackupStorage::current();
    expect($storage->identity)->toBe($old)->and($storage->pending_identity)->toBe($pending)->and(BackupKey::query()->count())->toBe(0);

    // a pending key that does not check (its public half altered) is refused the same way
    $this->server->remoteDown = false;
    $storage->forceFill(['pending_recipient' => 'age1'.str_repeat('x', 58)])->save();
    $tests = collect($this->server->calls)->where('op', 'backup.remote.test')->count();
    $this->post('/settings/backup-storage/key/activate', ['saved' => '1'])
        ->assertSessionHasErrors(['storage' => 'The new recovery key does not check: nothing was changed. The current key stays in use.']);
    expect(BackupStorage::current()->identity)->toBe($old)->and(BackupKey::query()->count())->toBe(0)
        ->and(collect($this->server->calls)->where('op', 'backup.remote.test')->count())->toBe($tests); // refused before anything was sent to R2
});

it('rolls the switch back when a key cannot be read back intact', function () {
    $agent = new RecordingAgent;
    app()->instance(Agent::class, $agent);
    $old = 'AGE-SECRET-KEY-1'.str_repeat('A', 58);
    $new = 'AGE-SECRET-KEY-1'.str_repeat('B', 58);
    (new BackupStorage)->forceFill(['provider' => 'r2', 'endpoint' => 'https://'.str_repeat('a', 32).'.r2.cloudflarestorage.com', 'bucket' => 'cloudops-backups',
        'region' => 'auto', 'prefix' => 'cloudops/always-free-arm/', 'access_key_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'secret_access_key' => RK_SECRET,
        'enabled' => true, 'connected_at' => now(), 'recipient' => 'age1'.str_repeat('a', 58), 'identity' => $old, 'key_created_at' => now()->subMonth(),
        'key_confirmed_at' => now()->subMonth(), 'pending_recipient' => 'age1'.str_repeat('b', 58), 'pending_identity' => $new, 'pending_created_at' => now()])->save();
    $agent->answer('backup.remote.key', ['recipient' => 'age1'.str_repeat('b', 58)])  // the new key checks
        ->answer('backup.remote.key', ['recipient' => 'age1'.str_repeat('a', 58)])     // the current key checks
        ->answer('backup.remote.test', ['steps' => [], 'bytes' => 65536, 'duration_ms' => 500])
        ->answer('backup.remote.list', ['objects' => [], 'usage' => ['objects' => 0, 'bytes' => 0]])
        ->answer('backup.remote.key', ['recipient' => 'age1'.str_repeat('z', 58)]);    // the previous key, read back: not intact
    $this->post('/settings/backup-storage/key/activate', ['saved' => '1'])->assertSessionHasErrors(['storage' => 'The previous key could not be kept intact: nothing was changed. The current key stays in use.']);
    $storage = BackupStorage::current();
    expect($storage->identity)->toBe($old)->and($storage->recipient)->toBe('age1'.str_repeat('a', 58))
        ->and($storage->pending_identity)->toBe($new)->and(BackupKey::query()->count())->toBe(0);
});

it('keeps a previous key until no copy needs it, and forgets it only then, with the password', function () {
    $this->withoutMiddleware(ThrottleRequests::class); // many attempts in one minute here; the limit is tested elsewhere
    rkConnect($this);
    $before = rkBackup($this);
    rkRotate($this);
    $kept = BackupKey::query()->sole();
    $this->get('/settings/backup-storage')->assertOk()->assertSee('Previous keys kept')->assertSee('1 copy needs it')->assertDontSee('Forget it');

    $this->delete("/settings/backup-storage/key/kept/{$kept->id}", ['password' => RK_PASSWORD])
        ->assertSessionHasErrors(['storage' => "1 copy in R2 still need this key: it is kept until the retention removes them (or you delete them on the website's Backups page)."]);
    expect(BackupKey::query()->count())->toBe(1);

    // an upload whose metadata cannot be read: which key it needs cannot be told, so the key stays
    $this->delete('/applications/shop/backups/remote', ['backup_id' => $before, 'confirm_delete' => 'shop'])->assertSessionHas('status');
    $this->server->remote['shop']['20261001T033000Z'] = ['slug' => 'shop', 'id' => '20261001T033000Z', 'created_at' => '', 'uploaded_at' => '', 'size_bytes' => 10,
        'sha256' => '', 'database' => false, 'files' => false, 'complete' => false, 'key' => 'cloudops/always-free-arm/backups/shop/20261001T033000Z.tar.age', 'recipient' => ''];
    $this->delete("/settings/backup-storage/key/kept/{$kept->id}", ['password' => RK_PASSWORD])->assertSessionHasErrors('storage');
    expect(BackupKey::query()->count())->toBe(1);
    unset($this->server->remote['shop']['20261001T033000Z']);

    $this->delete("/settings/backup-storage/key/kept/{$kept->id}", ['password' => 'wrong'])->assertSessionHasErrors('password_forget');
    expect(BackupKey::query()->count())->toBe(1);
    $this->delete("/settings/backup-storage/key/kept/{$kept->id}", ['password' => RK_PASSWORD])->assertSessionHas('status');
    expect(BackupKey::query()->count())->toBe(0)
        ->and(ActivityEntry::query()->latest('id')->value('summary'))->toBe('Forgot the previous recovery key '.BackupKey::fingerprint($kept->recipient).': no copy in R2 needed it');
});

it('explains a copy made with a key CloudOps does not have, and reads it once that key is taken back', function () {
    rkConnect($this);
    $lost = 'AGE-SECRET-KEY-1'.str_repeat('C', 58);
    // a copy made on an earlier server, with a key this panel has never seen
    $this->server->remote['shop']['20261001T033000Z'] = ['slug' => 'shop', 'id' => '20261001T033000Z', 'created_at' => '2026-10-01T03:30:00Z',
        'uploaded_at' => '2026-10-01T03:31:00Z', 'size_bytes' => 1312, 'sha256' => str_repeat('c', 64), 'database' => true, 'files' => true, 'complete' => true,
        'key' => 'cloudops/always-free-arm/backups/shop/20261001T033000Z.tar.age', 'recipient' => SimulatedServer::recipientOf($lost)];

    $this->post('/applications/shop/backups/remote/fetch', ['backup_id' => '20261001T033000Z'])
        ->assertSessionHasErrors(['backup' => 'The off-server copy of 20261001T033000Z could not be brought back: This copy was encrypted with a recovery key CloudOps does not have ('
            .BackupKey::fingerprint(SimulatedServer::recipientOf($lost)).'). Add that key in Settings → Backup storage → "Use a recovery key from before".']);
    expect(collect($this->server->calls)->pluck('op'))->not->toContain('backup.remote.fetch');

    $this->post('/settings/backup-storage/key/import', ['identity' => $lost, 'use' => 'older'])->assertSessionHas('status');
    $this->post('/applications/shop/backups/remote/fetch', ['backup_id' => '20261001T033000Z'])->assertSessionHas('status')->assertSessionDoesntHaveErrors();
    expect(rkIdentityUsed($this, 'backup.remote.fetch', '20261001T033000Z'))->toBe($lost);
});

it('takes back keys on a new server without ever discarding one', function () {
    $fresh = rkConnect($this); // the new server made its own key when the bucket was connected
    $older = 'AGE-SECRET-KEY-1'.str_repeat('D', 58);
    $previous = 'AGE-SECRET-KEY-1'.str_repeat('E', 58);

    $this->post('/settings/backup-storage/key/import', ['identity' => $older, 'use' => 'older'])->assertSessionHas('status');
    expect(BackupStorage::current()->identity)->toBe($fresh)
        ->and(BackupKey::query()->where('recipient', SimulatedServer::recipientOf($older))->sole()->origin)->toBe('imported');

    $this->post('/settings/backup-storage/key/import', ['identity' => $previous, 'use' => 'current'])->assertSessionHas('status');
    $storage = BackupStorage::current();
    expect($storage->identity)->toBe($previous)
        ->and(BackupKey::query()->pluck('recipient')->sort()->values()->all())->toBe(collect([SimulatedServer::recipientOf($older), SimulatedServer::recipientOf($fresh)])->sort()->values()->all())
        ->and(BackupKey::query()->where('recipient', SimulatedServer::recipientOf($fresh))->sole()->identity)->toBe($fresh); // the key it replaced is kept

    $this->post('/settings/backup-storage/key/import', ['identity' => $older, 'use' => 'older'])->assertSessionHas('status', 'CloudOps already keeps this key: the copies made with it can be read.');
    $this->post('/settings/backup-storage/key/import', ['identity' => $previous])->assertSessionHas('status', 'This is already the current recovery key.');
    expect(rkStoredEverywhere())->not->toContain($older)->not->toContain($previous)->not->toContain($fresh);
});

it('keeps recovery keys to administrators', function () {
    rkConnect($this);
    rkBackup($this);
    rkRotate($this);
    $kept = BackupKey::query()->sole();
    foreach (['owner', 'developer', 'viewer'] as $role) {
        $user = User::factory()->create(['is_admin' => false, 'password' => RK_PASSWORD]);
        HostingAccount::main()->users()->attach($user->id, ['role' => $role]);
        $this->actingAs($user);
        $this->post('/settings/backup-storage/key/new', ['password' => RK_PASSWORD])->assertForbidden();
        $this->post('/settings/backup-storage/key/activate', ['saved' => '1'])->assertForbidden();
        $this->post('/settings/backup-storage/key/discard')->assertForbidden();
        $this->delete("/settings/backup-storage/key/kept/{$kept->id}", ['password' => RK_PASSWORD])->assertForbidden();
    }
    expect(BackupKey::query()->count())->toBe(1)->and(BackupStorage::current()->hasPendingKey())->toBeFalse();
});

it('runs the new-key drill end to end and leaves the saved keys exactly as they were', function () {
    $saved = rkConnect($this);
    rkWebsite($this, 'test-shop');
    $this->artisan('cloudops:backup:remote-check', ['slug' => 'test-shop', '--restore' => true])
        ->expectsOutputToContain('[pass] a wrong secret is refused')
        ->expectsOutputToContain('[pass] new-key drill: a new recovery key made, proven through the bucket and put in use')
        ->expectsOutputToContain('[pass] new-key drill: a backup copied with the new key')
        ->expectsOutputToContain('[pass] new-key drill: the copy made before the new key brought back with the previous key and restored')
        ->expectsOutputToContain('[pass] new-key drill: the copy made after the new key brought back with the new key and restored')
        ->expectsOutputToContain('[pass] the saved recovery key is unchanged after the drill')
        ->expectsOutputToContain('Remote backup check: all passed')
        ->doesntExpectOutputToContain($saved)->doesntExpectOutputToContain(RK_SECRET)
        ->assertSuccessful();
    $storage = BackupStorage::current();
    expect($storage->identity)->toBe($saved)->and($storage->hasPendingKey())->toBeFalse()->and(BackupKey::query()->count())->toBe(0)
        ->and($this->server->remote['test-shop'] ?? [])->toBe([]); // every copy it made is deleted from R2
});
