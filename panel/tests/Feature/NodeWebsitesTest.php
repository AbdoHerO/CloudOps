<?php

use App\Agent\Agent;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\User;
use App\Monitoring\Monitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\SimulatedServer;

/*
 * Static websites built from Git (a public folder such as dist/ or out/, an optional single-page
 * fallback) and Next.js websites (their own Node.js process): created with the New website
 * wizard, then managed from their pages, against a simulated server that speaks the agent's
 * contracts (docs/NODE-RUNTIME.md).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cloudops-node-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $this->dir]);
    $this->server = new SimulatedServer($this->dir);
    app()->instance(Agent::class, $this->server);
    $this->actingAs(User::factory()->create(['name' => 'Salma']));
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

/** @return list<array<string, mixed>> the parameters of every call of $op */
function callsOf(SimulatedServer $server, string $op): array
{
    return array_values(array_column(array_filter($server->calls, fn (array $c): bool => $c['op'] === $op), 'params'));
}

function newWebsite(array $fields): TestResponse
{
    return test()->post('/applications', $fields + ['repository_url' => 'https://github.com/salma/site.git', 'branch' => 'main']);
}

it('offers static sites and Next.js in the New website wizard', function () {
    $this->get('/applications/create')->assertOk()
        ->assertSee('Static site')->assertSee('Next.js')->assertSee('value="static"', false)->assertSee('value="nextjs"', false)
        ->assertSee('dist/ (Vite, Vue, React with Vite)')->assertSee('out/ (Next.js static export)')->assertSee('Single-page app')
        ->assertSee('Memory limit');
});

it('creates a static website from Git with its build folder and fallback, and changes them later without a deployment', function () {
    newWebsite(['slug' => 'landing', 'type' => 'static', 'primary_domain' => 'landing.example.com', 'document_root' => 'dist', 'spa_fallback' => '1',
        'database' => '1', 'workers' => '2', 'environment' => 'VITE_API_URL=https://api.example.com'])->assertRedirect('/applications/landing');

    $create = callsOf($this->server, 'app.create')[0];
    expect($create)->toMatchArray(['type' => 'static', 'document_root' => 'dist', 'spa_fallback' => true])->not->toHaveKey('memory_mb')
        ->and($this->server->ops())->not->toContain('db.create') // nothing runs on the server: no database
        ->and($this->server->env['landing'])->toContain('VITE_API_URL=https://api.example.com');
    $site = Application::query()->where('slug', 'landing')->sole();
    expect($site->type)->toBe('static')->and($site->document_root)->toBe('dist')->and($site->initial_workers)->toBeNull();

    $this->get('/applications/landing')->assertOk()->assertSee('Static site')->assertSee('Publishing')->assertSee('dist/')
        ->assertSee('single-page app')->assertDontSee('Update the database structure');
    $this->get('/applications/landing/settings')->assertOk()->assertSee('Folder to publish')->assertSee('files only, by Nginx');
    $this->get('/applications/landing/logs')->assertOk()->assertSee('Nginx access')->assertDontSee('PHP errors')->assertDontSee('Node.js');
    $this->get('/applications/landing/environment')->assertOk()->assertSee('Read by the build only');

    // Another folder and no fallback: one app.update with exactly what changed.
    $this->put('/applications/landing/settings/hosting', ['document_root' => 'out'])->assertRedirect('/applications/landing/settings')
        ->assertSessionHas('status', 'Saved: public folder out/, single-page fallback off, live now.');
    expect(callsOf($this->server, 'app.update'))->toBe([['slug' => 'landing', 'document_root' => 'out', 'spa_fallback' => false]])
        ->and($site->fresh()->document_root)->toBe('out');
    $this->put('/applications/landing/settings/hosting', ['document_root' => 'out'])->assertSessionHas('status', 'Nothing changed.');
    expect(callsOf($this->server, 'app.update'))->toHaveCount(1);
    $this->put('/applications/landing/settings/hosting', ['document_root' => '../etc'])->assertSessionHasErrors('document_root');

    // A static website has neither a memory limit nor a restart.
    $this->post('/applications/landing/restart')->assertNotFound();
    $this->get('/applications/landing/database')->assertOk();
});

it('creates a Next.js website, deploys it, restarts it and changes its memory limit without downtime', function () {
    newWebsite(['slug' => 'store', 'type' => 'nextjs', 'primary_domain' => 'store.example.com', 'memory_mb' => '1024', 'spa_fallback' => '1',
        'document_root' => 'dist', 'environment' => "API_SECRET=s3cret\nNEXT_PUBLIC_SITE_NAME=Store"])->assertRedirect('/applications/store');

    $create = callsOf($this->server, 'app.create')[0];
    expect($create)->toMatchArray(['type' => 'nextjs', 'memory_mb' => 1024])->not->toHaveKey('spa_fallback')->not->toHaveKey('document_root')
        ->and($this->server->apps['store']['runtime'])->toBe(['port' => 42000, 'memory_mb' => 1024, 'active_slot' => ''])
        ->and($this->server->env['store'])->toContain('NEXT_PUBLIC_SITE_NAME=Store')->not->toContain('APP_KEY');

    $this->get('/applications/store')->assertOk()->assertSee('Next.js · Node.js')->assertSee('Node.js process')->assertSee('Not deployed yet')
        ->assertSee('next build')->assertDontSee('Skip the front-end build');
    $this->get('/applications/store/settings')->assertOk()->assertSee('Deploy the website first.')->assertSee('1 GB');
    $this->post('/applications/store/restart')->assertSessionHasErrors('runtime');

    // Deploy: the release starts on a slot and takes the traffic.
    $this->post('/applications/store/deployments')->assertRedirect();
    expect(Deployment::query()->latest('id')->first()->status)->toBe('successful')
        ->and($this->server->apps['store']['runtime']['active_slot'])->toBe('a');
    $this->get('/applications/store')->assertOk()->assertSee('Running')->assertSee('80 MB used')->assertSee('Restart');

    // Restart: the other slot takes over.
    $this->post('/applications/store/restart')->assertRedirect()->assertSessionHas('status', 'store restarted without downtime.');
    expect($this->server->apps['store']['runtime']['active_slot'])->toBe('b');

    // A new memory limit restarts it too.
    $this->put('/applications/store/settings/hosting', ['memory_mb' => '2048'])->assertRedirect('/applications/store/settings')
        ->assertSessionHas('status', 'Saved: memory limit 2048 MB (a running website restarted without downtime).');
    expect(callsOf($this->server, 'app.update'))->toBe([['slug' => 'store', 'memory_mb' => 2048]])
        ->and($this->server->apps['store']['runtime'])->toMatchArray(['memory_mb' => 2048, 'active_slot' => 'a']);
    $this->put('/applications/store/settings/hosting', ['memory_mb' => '300'])->assertSessionHasErrors('memory_mb');
    $this->put('/applications/store/settings/hosting', ['document_root' => 'out'])->assertSessionHasErrors('memory_mb');

    // The process log opens first; the environment page explains build-time values.
    $this->get('/applications/store/logs')->assertOk()->assertSee('Ready in 412ms')->assertDontSee('PHP errors');
    $this->get('/applications/store/environment')->assertOk()->assertSee('Saving restarts it without downtime');

    // Suspended: the process is stopped and the page says so.
    $this->post('/applications/store/suspend', ['confirm_suspend' => 'store'])->assertSessionHas('status');
    $this->get('/applications/store')->assertOk()->assertSee('its Node.js process is stopped')->assertSee('Suspended');
    $this->post('/applications/store/resume')->assertSessionHas('status');
    $this->get('/applications/store')->assertOk()->assertSee('Running');

    expect(ActivityEntry::query()->pluck('action')->all())->toContain('website.restart', 'website.hosting');
});

it('refuses options of another website type and keeps PHP websites as they were', function () {
    newWebsite(['slug' => 'blog', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'blog.example.com', 'document_root' => 'dist'])
        ->assertSessionHasErrors('document_root');
    newWebsite(['slug' => 'blog', 'type' => 'static', 'primary_domain' => 'blog.example.com'])->assertRedirect('/applications/blog');
    newWebsite(['slug' => 'shop', 'type' => 'laravel', 'primary_domain' => 'shop.example.com'])->assertSessionHasErrors('php_version');
    newWebsite(['slug' => 'shop', 'type' => 'nextjs', 'primary_domain' => 'shop.example.com', 'memory_mb' => '300'])->assertSessionHasErrors('memory_mb');
    newWebsite(['slug' => 'shop', 'type' => 'django', 'primary_domain' => 'shop.example.com'])->assertSessionHasErrors('type');

    newWebsite(['slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'primary_domain' => 'shop.example.com', 'spa_fallback' => '1', 'memory_mb' => '512'])
        ->assertRedirect('/applications/shop');
    expect(callsOf($this->server, 'app.create')[1])->not->toHaveKey('spa_fallback')->not->toHaveKey('memory_mb')
        ->and(callsOf($this->server, 'app.create')[1]['type'])->toBe('laravel');
    $this->put('/applications/shop/settings/hosting', ['memory_mb' => '512'])->assertNotFound();
    $this->post('/applications/shop/restart')->assertNotFound();
    $this->get('/applications/shop')->assertOk()->assertSee('Laravel · PHP 8.3')->assertSee('Skip the front-end build');
    $this->get('/applications/shop/logs')->assertOk()->assertSee('Laravel')->assertSee('PHP errors');
});

it('creates a Node.js app with a database, deploys it with npm start and restarts it without downtime', function () {
    $this->get('/applications/create')->assertOk()->assertSee('Node.js app')->assertSee('value="node"', false)->assertSee('npm start');

    newWebsite(['slug' => 'booklet', 'type' => 'node', 'primary_domain' => 'booklet.example.com', 'memory_mb' => '1024', 'database' => '1',
        'health_path' => '/api/health', 'spa_fallback' => '1', 'document_root' => 'dist', 'environment' => 'DB_SYNC=off'])->assertRedirect('/applications/booklet');

    expect(callsOf($this->server, 'app.create')[0])->toMatchArray(['type' => 'node', 'memory_mb' => 1024, 'health_path' => '/api/health'])
        ->not->toHaveKey('spa_fallback')->not->toHaveKey('document_root')
        ->and($this->server->ops())->toContain('db.create')
        ->and($this->server->env['booklet'])->toContain('DB_SYNC=off')->not->toContain('APP_KEY');

    $this->get('/applications/booklet')->assertOk()->assertSee('Node.js app')->assertSee('Node.js process')->assertSee('npm start')->assertSee('Not deployed yet');
    $this->post('/applications/booklet/deployments')->assertRedirect();
    $this->get('/applications/booklet')->assertOk()->assertSee('Running');
    $this->get('/applications/booklet/settings')->assertOk()->assertSee('npm start, behind Nginx')->assertSee('Restart the website');
    $this->post('/applications/booklet/restart')->assertSessionHas('status', 'booklet restarted without downtime.');
    $this->put('/applications/booklet/settings/hosting', ['memory_mb' => '512'])->assertSessionHas('status');
    expect(callsOf($this->server, 'app.update'))->toBe([['slug' => 'booklet', 'memory_mb' => 512]]);
    $this->get('/applications/booklet/logs')->assertOk()->assertSee('Node.js')->assertDontSee('PHP errors');
    $this->get('/applications/booklet/environment')->assertOk()->assertSee('Read by the running app');
});

it('marks a Next.js website unhealthy when its process is not running', function () {
    newWebsite(['slug' => 'store', 'type' => 'nextjs', 'primary_domain' => 'store.example.com'])->assertRedirect();
    Http::fake(['*' => Http::response('ok', 200)]);
    $site = Application::query()->where('slug', 'store')->sole();

    $check = app(Monitor::class)->check($site);
    expect($check->healthy)->toBeFalse()->and($check->detail)->toBe('not deployed yet');

    $this->post('/applications/store/deployments')->assertRedirect();
    expect(app(Monitor::class)->check($site)->healthy)->toBeTrue();
});

it('publishes a ZIP of HTML files as a static website, with no PHP', function () {
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('landing/index.html', '<h1>Landing</h1>');
    $zip->addFromString('landing/assets/app.css', 'body{}');
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);
    $id = $this->postJson('/applications/import/uploads', ['name' => 'landing.zip', 'size' => strlen($bytes)])->assertOk()->json('upload');
    $this->call('POST', "/applications/import/uploads/{$id}?offset=0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $bytes)->assertOk();
    $this->postJson("/applications/import/uploads/{$id}/finish")->assertOk();

    $this->get("/applications/import/{$id}")->assertOk()->assertSee('Static website (HTML, no PHP)');
    $this->post("/applications/import/{$id}", ['slug' => 'landing', 'type' => 'static', 'document_root' => '.', 'primary_domain' => 'landing.example.com', 'database' => '1'])
        ->assertRedirect();
    expect(callsOf($this->server, 'app.create')[0])->toMatchArray(['type' => 'static', 'source' => 'upload', 'document_root' => '.'])
        ->and($this->server->ops())->not->toContain('db.create')
        ->and(Application::query()->where('slug', 'landing')->sole()->status)->toBe('deployed');
});
