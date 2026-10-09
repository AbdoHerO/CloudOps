<?php

use App\Agent\Agent;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\Server;
use App\Models\User;
use App\Support\Activity;
use App\Support\Actor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FileAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cloudops-audit-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $this->dir]);
    $this->agent = new FileAgent($this->dir);
    app()->instance(Agent::class, $this->agent);
    $this->user = User::factory()->create(['name' => 'Owner']);
    $this->actingAs($this->user);
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $this->shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

it('records actions in plain words, with who, where and from where', function () {
    $masked = "APP_KEY=***\nMAIL_HOST=old\n";
    $this->agent->answer('app.env.read', ['exists' => true, 'content' => $masked, 'masked_keys' => ['APP_KEY']])
        ->answer('app.env.write', ['bytes' => 10, 'refreshed' => true])
        ->answer('db.create', ['database' => 'co_shop', 'user' => 'co_shop', 'env_updated' => true])
        ->answer('filesystem.mkdir', ['path' => 'public/img']);
    $this->post('/applications/shop/environment/variable', ['key' => 'MAIL_PASSWORD', 'value' => 'SuperSecret-123']);
    $this->post('/applications/shop/database');
    $this->post('/applications/shop/files/folder', ['area' => 'source', 'dir' => 'public', 'name' => 'img']);

    $entries = ActivityEntry::query()->orderBy('id')->get();
    expect($entries->pluck('action')->all())->toBe(['env.set', 'database.create', 'files.mkdir'])
        ->and($entries->pluck('summary')->all())->toBe(['Set the setting MAIL_PASSWORD', 'Created the database co_shop', 'Created the folder public/img'])
        ->and($entries->pluck('website')->unique()->all())->toBe(['shop'])
        ->and($entries->pluck('user_id')->unique()->all())->toBe([$this->user->id])
        ->and($entries[0]->ip)->toBe('127.0.0.1');
    // a value never reaches the log
    expect(ActivityEntry::query()->where('summary', 'like', '%SuperSecret%')->exists())->toBeFalse();
});

it('names the settings a file edit changed, never their values', function () {
    $this->agent->answer('app.env.read', ['exists' => true, 'content' => "APP_KEY=***\nDB_PASSWORD=***\nMAIL_HOST=old\nOLD=1\n", 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']])
        ->answer('app.env.write', ['bytes' => 10, 'refreshed' => false]);
    $this->put('/applications/shop/environment', ['content' => "APP_KEY=***\nDB_PASSWORD=***\nMAIL_HOST=smtp.secret-host.example\nNEW=x\n"]);
    expect(ActivityEntry::query()->sole()->summary)->toBe('Saved the settings file: changed MAIL_HOST, NEW; removed OLD');
});

it('records refused actions as nothing and failed sign-ins as failed', function () {
    $this->post('/applications/shop/environment/variable', ['key' => 'APP_KEY', 'value' => 'x']); // refused before the agent
    expect(ActivityEntry::query()->count())->toBe(0);
    Activity::log('auth.failed', 'A wrong authenticator code for owner@example.com', null, 'failed');
    expect(ActivityEntry::query()->sole()->outcome)->toBe('failed');
});

it('keeps the website name after the website is deleted', function () {
    Activity::log('files.upload', 'Uploaded index.php', $this->shop);
    $this->shop->delete();
    $entry = ActivityEntry::query()->sole();
    expect($entry->application_id)->toBeNull()->and($entry->website)->toBe('shop');
    $this->get('/activity/log?website=shop')->assertOk()->assertSee('Uploaded index.php');
});

it('records a job and a push under who asked for them', function () {
    Actor::actingAs('webhook:github', fn () => Activity::log('deploy.start', 'A github push started deployment #1', $this->shop));
    $entry = ActivityEntry::query()->sole();
    expect($entry->actor)->toBe('webhook:github')->and($entry->user_id)->toBeNull()->and($entry->who())->toBe('Github push');
});

it('filters the audit log by website, kind and text, and shows it on the website overview', function () {
    $blog = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'blog', 'type' => 'php', 'php_version' => '8.3', 'repository_url' => '', 'repository_branch' => 'upload', 'source' => 'upload',
        'webhook_secret' => Application::newWebhookSecret(), 'status' => 'created',
    ]);
    Activity::log('files.upload', 'Uploaded shop-logo.png', $this->shop);
    Activity::log('env.set', 'Set the setting MAIL_HOST', $this->shop);
    Activity::log('files.upload', 'Uploaded blog-banner.png', $blog);

    $this->get('/activity/log')->assertOk()->assertSee('shop-logo.png')->assertSee('blog-banner.png')->assertSee('Owner');
    $this->get('/activity/log?website=blog')->assertOk()->assertSee('blog-banner.png')->assertDontSee('shop-logo.png');
    $this->get('/activity/log?kind=env')->assertOk()->assertSee('MAIL_HOST')->assertDontSee('shop-logo.png');
    $this->get('/activity/log?q=banner')->assertOk()->assertSee('blog-banner.png')->assertDontSee('MAIL_HOST');

    $this->agent->answer('app.read', ['application' => ['slug' => 'shop']])
        ->answer('deploy.list', ['current_release' => null, 'releases' => [], 'deployments' => []])
        ->answer('app.deploykey.read', ['public_key' => 'ssh-ed25519 AAAA test', 'fingerprint' => 'SHA256:x']);
    $this->get('/applications/shop')->assertOk()->assertSee('Recent activity')->assertSee('Set the setting MAIL_HOST')->assertDontSee('blog-banner.png');
});

it('keeps a year of history', function () {
    Activity::log('files.upload', 'Uploaded recent.png', $this->shop);
    Activity::log('files.upload', 'Uploaded ancient.png', $this->shop);
    ActivityEntry::query()->where('summary', 'Uploaded ancient.png')->update(['created_at' => now()->subYear()->subDay()]);
    $this->artisan('model:prune', ['--model' => [ActivityEntry::class]])->assertSuccessful();
    expect(ActivityEntry::query()->pluck('summary')->all())->toBe(['Uploaded recent.png']);
});
