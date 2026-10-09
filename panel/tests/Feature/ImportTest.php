<?php

use App\Agent\Agent;
use App\Files\ZipInspector;
use App\Jobs\RunDeployment;
use App\Models\Application;
use App\Models\HostingJob;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FileAgent;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cloudops-import-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $this->dir]);
    $this->agent = new FileAgent($this->dir);
    app()->instance(Agent::class, $this->agent);
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

/**
 * @param  array<string, string>  $files  name => content ("" for a folder entry ending in /)
 */
function makeZip(array $files): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
        str_ends_with($name, '/') ? $zip->addEmptyDir(rtrim($name, '/')) : $zip->addFromString($name, $content);
    }
    $zip->close();

    return $path;
}

function laravelZip(): string
{
    return makeZip([
        'shop-main/artisan' => '#!/usr/bin/env php', 'shop-main/composer.json' => '{"name":"acme/shop","require":{"php":"^8.2","laravel/framework":"^12.0"}}',
        'shop-main/public/index.php' => '<?php', 'shop-main/package.json' => '{}', 'shop-main/.env' => 'APP_KEY=leaked',
        'shop-main/app/Http/Kernel.php' => '<?php',
    ]);
}

it('recognises Laravel, PHP and static websites inside a ZIP without extracting it', function () {
    $laravel = ZipInspector::inspect(laravelZip(), 'shop-main.zip');
    expect($laravel)->toMatchArray(['type' => 'laravel', 'document_root' => 'public', 'root' => 'shop-main', 'php' => '^8.2', 'framework' => '^12.0',
        'name' => 'shop', 'database' => true, 'package_json' => true, 'exposed_secrets' => ['.env']]);

    $php = ZipInspector::inspect(makeZip(['index.php' => '<?php', 'composer.json' => '{}', '.env.example' => "DB_CONNECTION=mysql\n"]), 'site.zip');
    expect($php)->toMatchArray(['type' => 'php', 'document_root' => '.', 'root' => '', 'database' => true, 'name' => 'site'])
        ->and($php['notes'])->toHaveCount(1);

    $static = ZipInspector::inspect(makeZip(['public/index.html' => '<h1>hi</h1>', 'public/app.css' => 'body{}']), 'landing.zip');
    expect($static)->toMatchArray(['type' => 'static', 'document_root' => 'public', 'root' => '', 'database' => false]);

    expect(ZipInspector::inspect(makeZip(['README.md' => 'nothing']), 'x.zip')['type'])->toBe('unknown');
});

it('refuses unsafe, empty and fake archives', function () {
    $evil = makeZip(['ok.txt' => 'fine']);
    $zip = new ZipArchive;
    $zip->open($evil);
    $zip->addFromString('../../etc/cron.d/evil', '* * * * * root id');
    $zip->close();
    expect(fn () => ZipInspector::inspect($evil, 'evil.zip'))->toThrow(RuntimeException::class, 'unsafe');
    $fake = tempnam(sys_get_temp_dir(), 'fake');
    file_put_contents($fake, 'not a zip');
    expect(fn () => ZipInspector::inspect($fake, 'fake.zip'))->toThrow(RuntimeException::class, 'not a ZIP');
});

it('uploads a ZIP, shows what it found, then creates the website and imports it', function () {
    Queue::fake([RunDeployment::class]);
    $zip = file_get_contents(laravelZip());
    $this->postJson('/applications/import/uploads', ['name' => 'notes.txt', 'size' => 10])->assertStatus(422);
    $id = $this->postJson('/applications/import/uploads', ['name' => 'shop-main.zip', 'size' => strlen($zip)])->assertOk()->json('upload');
    $this->call('POST', "/applications/import/uploads/{$id}?offset=0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $zip)
        ->assertOk()->assertJson(['received' => strlen($zip)]);
    $this->postJson("/applications/import/uploads/{$id}/finish")->assertOk()->assertJson(['redirect' => route('import.review', $id)]);

    $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([]));
    $this->get("/applications/import/{$id}")->assertOk()->assertSee('Laravel application detected')->assertSee('shop-main/')
        ->assertSee('The ZIP contains .env.')->assertSee('shop.abdocloud.com', false);

    $this->agent->answer('app.create', ['application' => [
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'node_version' => null, 'hostnames' => ['shop.abdocloud.com'],
        'document_root' => 'public', 'health_path' => '/up', 'source' => 'upload', 'repository' => null, 'linux_user' => 'co-shop',
        'created_at' => '2026-10-09T08:00:00Z', 'current_release' => null, 'database' => null, 'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false,
    ], 'deploy_key' => ['public_key' => 'ssh-ed25519 AAAA test', 'fingerprint' => 'SHA256:x']])
        ->answer('db.create', ['database' => 'co_shop', 'user' => 'co_shop', 'env_updated' => true])
        ->answer('filesystem.upload', ['path' => '.cloudops-import-x.zip', 'size' => strlen($zip), 'sha256' => str_repeat('a', 64), 'replaced' => false])
        ->answer('filesystem.extract', ['to' => '', 'files' => 5, 'folders' => 3, 'bytes' => 400, 'skipped' => ['.env (protected: .env)']])
        ->answer('filesystem.delete', ['deleted' => ['.cloudops-import-x.zip']])
        ->answer('filesystem.detect', ['type' => 'laravel', 'document_root' => 'public', 'root' => '', 'php' => '^8.2', 'framework' => '^12.0', 'composer' => true,
            'package_json' => true, 'env_example' => false, 'database' => true, 'exposed_secrets' => [], 'notes' => []]);
    $response = $this->post("/applications/import/{$id}", ['name' => 'Shop', 'slug' => 'shop', 'type' => 'laravel', 'document_root' => 'public',
        'php_version' => '8.3', 'primary_domain' => 'shop.abdocloud.com', 'database' => '1', 'migrate' => '1']);
    $job = HostingJob::query()->sole();
    $response->assertRedirect("/jobs/{$job->id}");

    $app = Application::query()->sole();
    $create = collect($this->agent->calls)->firstWhere('op', 'app.create')['params'];
    expect($create)->toMatchArray(['slug' => 'shop', 'source' => 'upload', 'document_root' => 'public'])->not->toHaveKey('repository')
        ->and($app->source)->toBe('upload')->and($app->isUploaded())->toBeTrue()->and($app->repository_url)->toBe('');
    $upload = collect($this->agent->calls)->firstWhere('op', 'filesystem.upload');
    expect($upload['transfer'])->toBe($zip)->and($upload['params']['area'])->toBe('source')
        ->and(collect($this->agent->calls)->firstWhere('op', 'filesystem.extract')['params'])->toMatchArray(['to' => '', 'strip_root' => true])
        ->and($job->status)->toBe('successful')->and($job->result['deployment_id'])->toBe($app->deployments()->sole()->id)
        ->and($app->deployments()->sole()->migrate)->toBeTrue()
        ->and(glob($this->dir.'/*'))->toBe([]); // the transfer file is gone
    Queue::assertPushed(RunDeployment::class);
    $this->get("/jobs/{$job->id}")->assertOk()->assertSee('Follow the deployment');
});

it('refuses an archive without a website, and keeps uploads to their owner', function () {
    $zip = file_get_contents(makeZip(['README.md' => 'nothing']));
    $id = $this->postJson('/applications/import/uploads', ['name' => 'docs.zip', 'size' => strlen($zip)])->json('upload');
    $this->call('POST', "/applications/import/uploads/{$id}?offset=0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $zip);
    $this->postJson("/applications/import/uploads/{$id}/finish")->assertOk();
    $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([]));
    $this->get("/applications/import/{$id}")->assertOk()->assertSee('No website found in this archive')->assertDontSee('Create and publish');
    $this->post("/applications/import/{$id}", ['slug' => 'docs'])->assertRedirect('/applications/import');
    expect(Application::query()->count())->toBe(0);

    $this->actingAs(User::factory()->create());
    $this->get("/applications/import/{$id}")->assertNotFound();
    $this->deleteJson("/applications/import/uploads/{$id}")->assertNotFound();
});

it('keeps Git-only features away from an uploaded website', function () {
    $shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'type' => 'php', 'php_version' => '8.3', 'source' => 'upload', 'repository_url' => '', 'repository_branch' => 'upload',
        'webhook_secret' => Application::newWebhookSecret(), 'status' => 'created',
    ]);
    $this->agent->answer('app.read', ['application' => ['slug' => 'shop']]);
    $this->get('/applications/shop/settings')->assertOk()->assertSee('Website files')->assertDontSee('id="repository_url"', false);
    $this->agent->answer('app.read', ['application' => ['slug' => 'shop']]);
    $this->put('/applications/shop/settings', ['health_path' => '/', 'repository_url' => 'https://github.com/x/y.git'])->assertSessionHasErrors('repository_url');
    $this->agent->answer('app.update', ['application' => ['slug' => 'shop']]);
    $this->put('/applications/shop/settings', ['health_path' => '/health'])->assertSessionHasNoErrors();
    expect($shop->fresh()->health_path)->toBe('/health');

    $this->agent->answer('filesystem.list', ['area' => 'source', 'path' => '', 'exists' => true, 'entries' => [], 'total' => 0, 'truncated' => false]);
    $this->get('/applications/shop/files')->assertOk()->assertSee('Publish changes');
});

it('reserves the identifiers of the panel pages', function () {
    $this->post('/applications', ['slug' => 'import', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'x.example.com',
        'repository_url' => 'https://github.com/x/y.git', 'branch' => 'main'])->assertSessionHasErrors('slug');
});

it('refuses to create Laravel tables without a database', function () {
    $zip = file_get_contents(laravelZip());
    $id = $this->postJson('/applications/import/uploads', ['name' => 'shop.zip', 'size' => strlen($zip)])->json('upload');
    $this->call('POST', "/applications/import/uploads/{$id}?offset=0", [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $zip);
    $this->postJson("/applications/import/uploads/{$id}/finish")->assertOk();
    $this->post("/applications/import/{$id}", ['slug' => 'shop', 'type' => 'laravel', 'document_root' => 'public', 'php_version' => '8.3',
        'primary_domain' => 'shop.example.com', 'migrate' => '1'])->assertSessionHasErrors('database');
    expect(Application::query()->count())->toBe(0)->and($this->agent->calls)->toBe([]);
});
