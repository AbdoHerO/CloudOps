<?php

use App\Agent\Agent;
use App\Domains\DnsCheck;
use App\Domains\DomainChecker;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\BackupRun;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\HostingJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Support\SimulatedServer;

/*
 * M12: the master plan's non-technical acceptance test (section 52), through the panel's own pages
 * and forms only, against a simulated server that speaks the agent's contracts. Starting with a
 * domain and a ZIP, the owner reaches a managed Laravel website over HTTPS, then manages it.
 * No SSH, no FileZilla, no terminal, no Cloudflare dashboard, no phpMyAdmin.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/cloudops-accept-'.bin2hex(random_bytes(4));
    config(['cloudops.files.transfer_dir' => $this->dir, 'cloudops.server.public_ip' => '51.170.131.166']);
    $this->server = new SimulatedServer($this->dir);
    app()->instance(Agent::class, $this->server);
    app()->bind(DomainChecker::class, fn ($app) => new DomainChecker($app->make(Agent::class), new DnsCheck(fn (): array => []),
        fn (string $d): array => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'])); // the domain already uses Cloudflare's nameservers
    $this->actingAs(User::factory()->create(['name' => 'Salma']));
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($this->dir);
});

function shopZip(): string
{
    $path = tempnam(sys_get_temp_dir(), 'zip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ([
        'myshop-main/artisan' => "#!/usr/bin/env php\n<?php\n", 'myshop-main/composer.json' => '{"name":"salma/myshop","require":{"php":"^8.2","laravel/framework":"^12.0"}}',
        'myshop-main/public/index.php' => "<?php\nrequire __DIR__.'/../vendor/autoload.php';\n", 'myshop-main/routes/web.php' => "<?php\nRoute::view('/', 'welcome');\n",
        'myshop-main/.env.example' => "APP_NAME=Laravel\nDB_CONNECTION=mysql\n", 'myshop-main/.env' => "APP_KEY=base64:leaked\n",
        'myshop-main/resources/views/welcome.blade.php' => '<h1>My shop</h1>',
    ] as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();

    return (string) file_get_contents($path);
}

it('takes a non-technical owner from a domain and a ZIP to a managed Laravel website, in the browser only', function () {
    // 1. Add the domain.
    $this->post('/domains', ['name' => 'myshop.com'])->assertRedirect('/domains/myshop.com');

    // 2. Verify it: on Cloudflare already; the next step offered is HTTPS.
    $this->get('/domains/myshop.com')->assertOk()->assertSee('On Cloudflare')->assertSee('Secure with HTTPS')->assertSee('Connect');

    // 3. Configure DNS: a token for this domain only, pasted once; CloudOps creates the records.
    $this->post('/domains/myshop.com/dns', ['token' => 'Zt0kenForMyshopOnly_abcdefghijkl'])->assertRedirect('/domains/myshop.com');
    // 10 (first half). Receive SSL for the domain: the certificate job.
    $this->post('/domains/myshop.com/secure')->assertRedirect();
    expect(HostingJob::query()->where('type', 'domain.secure')->sole()->status)->toBe('successful')
        ->and($this->server->zones)->toBe(['myshop.com']);

    // 4-5. Create the website by uploading its ZIP (in chunks, as the browser does).
    $zip = shopZip();
    $id = $this->postJson('/applications/import/uploads', ['name' => 'myshop-main.zip', 'size' => strlen($zip)])->assertOk()->json('upload');
    foreach (str_split($zip, 1500) as $i => $chunk) {
        $this->call('POST', "/applications/import/uploads/{$id}?offset=".($i * 1500), [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $chunk)->assertOk();
    }
    $this->postJson("/applications/import/uploads/{$id}/finish")->assertOk();

    // 6. Laravel is recognised before anything is created.
    $this->get("/applications/import/{$id}")->assertOk()->assertSee('Laravel application detected')->assertSee('The ZIP contains .env.');

    // 7-9. Create it with a database and its settings; the first deployment follows by itself.
    $this->post("/applications/import/{$id}", ['name' => 'My Shop', 'slug' => 'myshop', 'type' => 'laravel', 'document_root' => 'public', 'php_version' => '8.3',
        'primary_domain' => 'www.myshop.com', 'database' => '1', 'migrate' => '1', 'environment' => "MAIL_HOST=smtp.myshop.com\nMAIL_FROM_ADDRESS=hello@myshop.com"])->assertRedirect();
    $site = Application::query()->where('slug', 'myshop')->sole();
    $import = HostingJob::query()->where('type', 'application.import')->sole();
    expect($import->status)->toBe('successful')
        ->and($site->deployments()->sole()->status)->toBe('successful')
        ->and($this->server->apps['myshop']['database'])->toBe(['name' => 'co_myshop', 'user' => 'co_myshop'])
        ->and($this->server->env['myshop'])->toContain('MAIL_HOST=smtp.myshop.com')
        ->and($this->server->files['myshop']['source'])->toHaveKey('artisan')->not->toHaveKey('.env'); // the ZIP's .env is left out

    // 8. Configure the environment later, in plain fields.
    $this->post('/applications/myshop/environment/variable', ['key' => 'MAIL_FROM_NAME', 'value' => 'My Shop'])->assertSessionHas('status');
    expect($this->server->env['myshop'])->toContain("MAIL_FROM_NAME='My Shop'");

    // 3 (second half). The address's DNS record, created from the domain page.
    $this->get('/domains/myshop.com')->assertOk()->assertSee('www.myshop.com')->assertSee('Create record');
    $this->post('/domains/myshop.com/records', ['hostname' => 'www.myshop.com'])->assertSessionHas('status');
    $this->get('/domains/myshop.com')->assertOk()->assertSee('Ready')->assertDontSee('Create record');
    expect(Domain::query()->sole()->status)->toBe('active')
        ->and($this->server->records['myshop.com'][0])->toMatchArray(['type' => 'A', 'name' => 'www.myshop.com', 'content' => '51.170.131.166', 'proxied' => true, 'managed' => true]);

    // 10-11. HTTPS: the website opens at https://www.myshop.com.
    $this->get('/applications/myshop')->assertOk()->assertSee('https://www.myshop.com/', false)->assertSee('Online');

    // 12. The File Manager.
    $this->get('/applications/myshop/files?area=source')->assertOk()->assertSee('artisan')->assertSee('routes');

    // 13. Edit a file in the browser.
    $this->get('/applications/myshop/files/edit?area=source&path=routes/web.php')->assertOk()->assertSee("Route::view('/', 'welcome');");
    $sha = hash('sha256', $this->server->files['myshop']['source']['routes/web.php']);
    $this->putJson('/applications/myshop/files/content', ['area' => 'source', 'path' => 'routes/web.php', 'content' => "<?php\nRoute::view('/', 'shop');\n", 'sha256' => $sha])->assertOk();
    expect($this->server->files['myshop']['source']['routes/web.php'])->toContain("'shop'");

    // 16. Create a folder, then 14. upload an image into it.
    $this->post('/applications/myshop/files/folder', ['area' => 'source', 'dir' => 'public', 'name' => 'img'])->assertSessionHas('status');
    $this->post('/applications/myshop/files/upload', ['area' => 'source', 'dir' => 'public/img', 'files' => [UploadedFile::fake()->createWithContent('logo.png', "\x89PNG\r\n\x1a\nlogo")]])
        ->assertSessionHas('status');
    expect($this->server->files['myshop']['source'])->toHaveKey('public/img/')->toHaveKey('public/img/logo.png');

    // 15. Delete the image.
    $this->post('/applications/myshop/files/delete', ['area' => 'source', 'dir' => 'public/img', 'paths' => ['public/img/logo.png']])->assertRedirect();
    expect($this->server->files['myshop']['source'])->not->toHaveKey('public/img/logo.png');

    // 17. Deploy another release.
    $this->post('/applications/myshop/deployments')->assertRedirect();
    expect($site->deployments()->count())->toBe(2)->and(Deployment::query()->latest('id')->first()->status)->toBe('successful');
    $second = $this->server->apps['myshop']['current_release'];

    // 18. Roll back to the previous release.
    $this->post('/applications/myshop/revert')->assertRedirect()->assertSessionHas('status');
    expect($this->server->apps['myshop']['current_release'])->not->toBe($second)->toBe($this->server->deployments['myshop'][0]['release']);

    // 19. View the logs.
    $this->get('/applications/myshop/logs')->assertOk()->assertSee('Order 1001 paid');

    // 20. Create a backup, then 21. restore it (a safety backup comes first).
    $this->from('/applications/myshop/backups')->post('/applications/myshop/backups')->assertSessionHas('status');
    $backup = BackupRun::query()->where('kind', 'backup')->sole();
    expect($backup->status)->toBe('successful');
    $this->from('/applications/myshop/backups')->post('/applications/myshop/backups/restore', ['backup_id' => $backup->backup_id, 'confirm_restore' => 'myshop'])->assertSessionHas('status');
    expect(BackupRun::query()->where('kind', 'restore')->sole()->status)->toBe('successful')
        ->and(collect($this->server->backups['myshop'])->where('label', 'safety'))->toHaveCount(1);

    // Everything above went through the agent's contracts, and the audit log tells the story in plain words.
    expect($this->server->ops())->not->toContain('exec')
        ->and(ActivityEntry::query()->pluck('action')->unique()->values()->all())->toContain(
            'domain.create', 'domain.dns', 'website.import', 'env.set', 'files.edit', 'files.mkdir', 'files.upload', 'deploy.start', 'deploy.rollback', 'backup.start', 'backup.restore',
        );
    $this->get('/activity/log')->assertOk()->assertSee('Salma')->assertDontSee('Zt0kenForMyshopOnly')->assertDontSee('Gen3rated-Db-Passw0rd');
});
