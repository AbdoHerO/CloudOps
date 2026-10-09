<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Deployments\Deployer;
use App\Domains\DnsCheck;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->actingAs(User::factory()->create());
    $this->shop = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'shop', 'name' => 'Shop', 'type' => 'laravel', 'php_version' => '8.3', 'repository_url' => 'git@github.com:example/shop.git',
        'repository_branch' => 'main', 'health_path' => '/up', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
        'current_release' => '20261008T120000Z',
    ]);
    $this->shop->hostnames()->create(['hostname' => 'shop.example.com', 'is_primary' => true]);
    $this->shop->hostnames()->create(['hostname' => 'www.shop.example.com', 'is_primary' => false]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function agentApplication(array $overrides = []): array
{
    return $overrides + [
        'slug' => 'shop', 'type' => 'laravel', 'php_version' => '8.3', 'node_version' => null,
        'hostnames' => ['shop.example.com', 'www.shop.example.com'], 'document_root' => 'public', 'health_path' => '/up',
        'repository' => ['url' => 'git@github.com:example/shop.git', 'branch' => 'main'], 'linux_user' => 'co-shop',
        'created_at' => '2026-10-08T00:00:00Z', 'current_release' => '20261008T120000Z', 'database' => null,
        'workers' => ['count' => 0, 'queues' => []], 'scheduler' => false,
    ];
}

function createForm(array $overrides = []): array
{
    return $overrides + [
        'name' => 'Blog', 'slug' => 'blog', 'type' => 'laravel', 'php_version' => '8.3',
        'primary_domain' => 'blog.example.com', 'additional_domains' => 'www.blog.example.com, blog.example.org',
        'repository_url' => 'git@github.com:example/blog.git', 'branch' => 'main',
    ];
}

function opsCalled(RecordingAgent $agent): array
{
    return array_column($agent->calls, 'op');
}

it('creates an application with domains, database, environment, workers and scheduler', function () {
    $this->agent->answer('app.create', ['application' => agentApplication([
        'slug' => 'blog', 'hostnames' => ['blog.example.com', 'www.blog.example.com', 'blog.example.org'],
        'repository' => ['url' => 'git@github.com:example/blog.git', 'branch' => 'main'], 'linux_user' => 'co-blog', 'current_release' => null,
    ]), 'deploy_key' => ['public_key' => 'ssh-ed25519 AAAA cloudops-blog', 'fingerprint' => 'SHA256:def']])
        ->answer('db.create', ['database' => 'co_blog', 'user' => 'co_blog', 'env_updated' => true])
        ->answer('app.env.read', ['exists' => true, 'content' => "APP_NAME=blog\nAPP_KEY=***\nDB_PASSWORD=***\n", 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']])
        ->answer('app.env.write', ['bytes' => 80, 'refreshed' => false]);

    $this->post('/applications', createForm([
        'health_path' => '/healthz', 'document_root' => 'public', 'database' => '1', 'migrate_on_deploy' => '1',
        'workers' => '2', 'scheduler' => '1', 'environment' => "MAIL_HOST=smtp.example.com\nAPP_NAME=\"The Blog\"",
    ]))->assertRedirect('/applications/blog')->assertSessionHasNoErrors();

    expect(opsCalled($this->agent))->toBe(['app.create', 'db.create', 'app.env.read', 'app.env.write']);
    $create = $this->agent->calls[0]['params'];
    expect($create['hostnames'])->toBe(['blog.example.com', 'www.blog.example.com', 'blog.example.org'])
        ->and($create['health_path'])->toBe('/healthz')->and($create['document_root'])->toBe('public');
    $write = $this->agent->calls[3]['params'];
    expect($write['preserve_masked'])->toBeTrue()
        ->and($write['content'])->toBe("APP_NAME=\"The Blog\"\nAPP_KEY=***\nDB_PASSWORD=***\nMAIL_HOST=smtp.example.com\n");

    $blog = Application::query()->where('slug', 'blog')->sole();
    expect($blog->name)->toBe('Blog')->and($blog->migrate_on_deploy)->toBeTrue()
        ->and($blog->initial_workers)->toBe(2)->and($blog->initial_scheduler)->toBeTrue()
        ->and($blog->hostnames()->where('is_primary', true)->value('hostname'))->toBe('blog.example.com')
        ->and($blog->hostnames()->count())->toBe(3);
});

it('keeps the application and reports a follow-up the agent refused', function () {
    $this->agent->answer('app.create', ['application' => agentApplication(['slug' => 'blog', 'hostnames' => ['blog.example.com'], 'linux_user' => 'co-blog']),
        'deploy_key' => ['public_key' => 'ssh-ed25519 AAAA cloudops-blog', 'fingerprint' => 'SHA256:def']])
        ->answer('db.create', new AgentError('denied_resource', 'a MySQL database or user with this name already exists'));

    $this->post('/applications', createForm(['additional_domains' => '', 'database' => '1']))
        ->assertRedirect('/applications/blog')->assertSessionHasErrors('create');
    expect(Application::query()->where('slug', 'blog')->exists())->toBeTrue();
});

it('refuses unsafe creation input before calling the agent', function (array $override, string $field) {
    $this->post('/applications', createForm($override))->assertSessionHasErrors($field);
    expect($this->agent->calls)->toBe([]);
})->with([
    'credentials in the URL' => [['repository_url' => 'https://user:token@github.com/example/blog.git'], 'repository_url'],
    'file URL' => [['repository_url' => 'file:///etc/passwd'], 'repository_url'],
    'option-like branch' => [['branch' => '--upload-pack=x'], 'branch'],
    'upper-case domain' => [['primary_domain' => 'Blog.Example.com'], 'primary_domain'],
    'bad additional domain' => [['additional_domains' => 'ok.example.com bad_domain'], 'additional_domains'],
    'too many domains' => [['additional_domains' => implode(' ', array_map(fn (int $i): string => "d{$i}.example.com", range(1, 10)))], 'additional_domains'],
    'APP_KEY given' => [['environment' => 'APP_KEY=base64:abc'], 'environment'],
    'malformed env line' => [['environment' => 'not an assignment'], 'environment'],
    'traversing health path' => [['health_path' => '/../etc'], 'health_path'],
    'unknown document root' => [['document_root' => '/etc'], 'document_root'],
    'too many workers' => [['workers' => '9'], 'workers'],
]);

it('shows the domains with DNS instructions and where each record points', function () {
    config(['cloudops.server.public_ip' => '203.0.113.10']);
    app()->instance(DnsCheck::class, new DnsCheck(fn (string $h): array => match ($h) {
        'shop.example.com' => ['203.0.113.10'],
        'www.shop.example.com' => ['104.16.1.1'],
        default => [],
    }));
    $this->agent->answer('app.read', ['application' => agentApplication(['tls' => [
        'shop.example.com' => ['method' => 'origin_ca', 'not_after' => '2027-10-08T00:00:00Z', 'certificate' => 'zone-example.com'],
    ]])])->answer('tls.status', RecordingAgent::tlsStatusSample([
        ['hostname' => 'shop.example.com', 'slug' => 'shop', 'zone' => 'example.com', 'certificate' => 'zone-example.com', 'status' => 'https'],
        ['hostname' => 'www.shop.example.com', 'slug' => 'shop', 'zone' => 'example.com', 'certificate' => null, 'status' => 'pending'],
    ]));

    $this->get('/applications/shop/domains')->assertOk()
        ->assertSee('primary')->assertSee('points here')->assertSee('proxied by Cloudflare')
        ->assertSee('203.0.113.10')->assertSee('A record')
        ->assertSee('*.example.com certificate')->assertSee('until 2027-10-08')->assertSee('HTTPS pending')->assertSee('Enable now')
        ->assertSee('Make primary');
});

it('adds, re-orders and removes domains through the agent', function () {
    $this->agent->answer('app.hostnames.set', ['application' => agentApplication(['hostnames' => ['shop.example.com', 'www.shop.example.com', 'shop.example.org']])])
        ->answer('app.hostnames.set', ['application' => agentApplication(['hostnames' => ['www.shop.example.com', 'shop.example.com', 'shop.example.org']])])
        ->answer('app.hostnames.set', ['application' => agentApplication(['hostnames' => ['www.shop.example.com', 'shop.example.org']])]);

    $this->post('/applications/shop/domains', ['hostname' => 'shop.example.org'])->assertRedirect('/applications/shop/domains')->assertSessionHas('status');
    expect($this->agent->calls[0]['params']['hostnames'])->toBe(['shop.example.com', 'www.shop.example.com', 'shop.example.org']);

    $this->post('/applications/shop/domains/primary', ['hostname' => 'www.shop.example.com'])->assertSessionHas('status');
    expect($this->agent->calls[1]['params']['hostnames'])->toBe(['www.shop.example.com', 'shop.example.com', 'shop.example.org'])
        ->and($this->shop->hostnames()->where('is_primary', true)->value('hostname'))->toBe('www.shop.example.com');

    $this->delete('/applications/shop/domains', ['hostname' => 'shop.example.com'])->assertSessionHas('status');
    expect($this->shop->hostnames()->pluck('hostname')->sort()->values()->all())->toBe(['shop.example.org', 'www.shop.example.com']);
});

it('refuses domain changes the agent or the rules do not allow', function () {
    $this->delete('/applications/shop/domains', ['hostname' => 'shop.example.com'])->assertSessionHasErrors('hostname');
    $this->post('/applications/shop/domains', ['hostname' => 'www.shop.example.com'])->assertSessionHasErrors('hostname');
    $this->post('/applications/shop/domains', ['hostname' => 'not a host'])->assertSessionHasErrors('hostname');
    expect($this->agent->calls)->toBe([]);

    $this->agent->answer('app.hostnames.set', new AgentError('conflict', 'hostname taken.example.com is already served by /etc/nginx/sites-enabled/other'));
    $this->post('/applications/shop/domains', ['hostname' => 'taken.example.com'])->assertSessionHasErrors('hostname');
    expect($this->shop->hostnames()->count())->toBe(2);
});

it('edits the environment masked and keeps the secrets on the server', function () {
    $masked = "APP_NAME=Shop\nAPP_KEY=***\nDB_PASSWORD=***\n";
    $this->agent->answer('app.env.read', ['exists' => true, 'content' => $masked, 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']]);
    $this->get('/applications/shop/environment')->assertOk()->assertSee('APP_KEY=***')->assertSee('Hidden: ');

    $this->agent->answer('app.env.read', ['exists' => true, 'content' => $masked, 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']])
        ->answer('app.env.write', ['bytes' => 64, 'refreshed' => true]);
    $this->put('/applications/shop/environment', ['content' => "APP_NAME=Store\r\nAPP_KEY=***\r\nDB_PASSWORD=***\r\n"])
        ->assertRedirect('/applications/shop/environment')->assertSessionHas('status');
    expect($this->agent->calls[2]['params'])->toBe(['slug' => 'shop', 'content' => "APP_NAME=Store\nAPP_KEY=***\nDB_PASSWORD=***\n", 'preserve_masked' => true]);

    $this->agent->answer('app.env.read', ['exists' => true, 'content' => $masked, 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']]);
    $this->put('/applications/shop/environment', ['content' => "APP_NAME=Store\n"])->assertSessionHasErrors('content');
    $this->agent->answer('app.env.read', ['exists' => true, 'content' => $masked, 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']]);
    $this->put('/applications/shop/environment', ['content' => "APP_KEY=***\nexport FOO=bar\n"])->assertSessionHasErrors('content');
    expect(array_count_values(opsCalled($this->agent))['app.env.write'])->toBe(1);
});

it('adds, changes and removes one setting and keeps the hidden values', function () {
    $masked = "APP_NAME=Shop\nAPP_KEY=***\nDB_PASSWORD=***\nMAIL_HOST=old\n";
    $read = ['exists' => true, 'content' => $masked, 'masked_keys' => ['APP_KEY', 'DB_PASSWORD']];

    $this->agent->answer('app.env.read', $read);
    $this->get('/applications/shop/environment')->assertOk()->assertSee('MAIL_HOST')->assertSee('hidden')->assertSee('Remove MAIL_HOST')
        ->assertDontSee('Remove APP_KEY');

    $this->agent->answer('app.env.read', $read)->answer('app.env.write', ['bytes' => 64, 'refreshed' => true]);
    $this->post('/applications/shop/environment/variable', ['key' => 'MAIL_HOST', 'value' => 'smtp.example.com'])
        ->assertRedirect('/applications/shop/environment')->assertSessionHas('status', 'MAIL_HOST saved. The website uses it now.');
    expect($this->agent->calls[2]['params'])->toBe(['slug' => 'shop', 'content' => "APP_NAME=Shop\nAPP_KEY=***\nDB_PASSWORD=***\nMAIL_HOST=smtp.example.com\n", 'preserve_masked' => true]);

    $this->agent->answer('app.env.read', $read)->answer('app.env.write', ['bytes' => 64, 'refreshed' => false]);
    $this->post('/applications/shop/environment/variable', ['key' => 'MAIL_FROM_NAME', 'value' => 'My Shop'])->assertSessionHas('status');
    expect($this->agent->calls[4]['params']['content'])->toEndWith("MAIL_HOST=old\nMAIL_FROM_NAME='My Shop'\n");

    $this->agent->answer('app.env.read', $read)->answer('app.env.write', ['bytes' => 64, 'refreshed' => true]);
    $this->delete('/applications/shop/environment/variable', ['key' => 'MAIL_HOST'])->assertSessionHas('status', 'MAIL_HOST removed. The website uses it now.');
    expect($this->agent->calls[6]['params']['content'])->toBe("APP_NAME=Shop\nAPP_KEY=***\nDB_PASSWORD=***\n");

    $before = count($this->agent->calls);
    $this->post('/applications/shop/environment/variable', ['key' => 'APP_KEY', 'value' => 'base64:x'])->assertSessionHasErrors('key');
    $this->delete('/applications/shop/environment/variable', ['key' => 'APP_KEY'])->assertSessionHasErrors('key');
    $this->post('/applications/shop/environment/variable', ['key' => 'DB_PASSWORD', 'value' => '***'])->assertSessionHasErrors('value');
    $this->post('/applications/shop/environment/variable', ['key' => 'lower', 'value' => 'x'])->assertSessionHasErrors('key');
    $this->post('/applications/shop/environment/variable', ['key' => 'A', 'value' => "x\nAPP_DEBUG=true"])->assertSessionHasErrors('value');
    expect(count($this->agent->calls))->toBe($before);
});

it('saves settings through the agent and refuses a repository with credentials', function () {
    $this->agent->answer('app.read', ['application' => agentApplication()]);
    $this->get('/applications/shop/settings')->assertOk()->assertSee('git@github.com:example/shop.git')->assertSee('Delete website');

    $this->agent->answer('app.update', ['application' => agentApplication()]);
    $this->put('/applications/shop/settings', [
        'name' => 'The Shop', 'repository_url' => 'https://github.com/example/shop.git', 'branch' => 'release', 'health_path' => '/up', 'migrate_on_deploy' => '1',
    ])->assertRedirect('/applications/shop/settings')->assertSessionHasNoErrors();
    expect($this->agent->calls[1]['params'])->toBe(['slug' => 'shop', 'repository' => ['url' => 'https://github.com/example/shop.git', 'branch' => 'release']]);
    $this->shop->refresh();
    expect($this->shop->name)->toBe('The Shop')->and($this->shop->repository_branch)->toBe('release')->and($this->shop->migrate_on_deploy)->toBeTrue();

    $this->put('/applications/shop/settings', [
        'repository_url' => 'https://x:y@github.com/example/shop.git', 'branch' => 'main', 'health_path' => '/up',
    ])->assertSessionHasErrors('repository_url');
    expect($this->agent->calls)->toHaveCount(2);
});

it('deletes an application with its workers, scheduler, database and backups in order', function () {
    $this->agent->answer('app.read', ['application' => agentApplication(['workers' => ['count' => 2, 'queues' => []], 'scheduler' => true,
        'database' => ['name' => 'co_shop', 'user' => 'co_shop']])]);
    $this->delete('/applications/shop', ['confirm' => 'shop'])->assertSessionHasErrors('confirm');
    expect(opsCalled($this->agent))->toBe(['app.read']);

    $this->agent->answer('app.read', ['application' => agentApplication(['workers' => ['count' => 2, 'queues' => []], 'scheduler' => true,
        'database' => ['name' => 'co_shop', 'user' => 'co_shop']])])
        ->answer('worker.apply', ['count' => 0, 'active' => 0])
        ->answer('scheduler.apply', ['enabled' => false])
        ->answer('db.delete', ['deleted' => true])
        ->answer('app.delete', ['deleted' => true, 'removed' => ['/srv/cloudops/apps/shop', '/var/lib/cloudops/backups/shop']]);
    $this->delete('/applications/shop', ['confirm' => 'shop', 'drop_database' => '1', 'delete_backups' => '1'])->assertRedirect('/applications');

    expect(array_slice(opsCalled($this->agent), 1))->toBe(['app.read', 'worker.apply', 'scheduler.apply', 'db.delete', 'app.delete'])
        ->and($this->agent->calls[5]['params'])->toBe(['slug' => 'shop', 'confirm' => 'shop', 'delete_backups' => true])
        ->and(Application::query()->where('slug', 'shop')->exists())->toBeFalse();
});

it('starts the workers and scheduler chosen at creation after the first successful deployment', function () {
    $this->shop->update(['initial_workers' => 2, 'initial_scheduler' => true]);
    $deployment = app(Deployer::class)->pending($this->shop, 'manual', 'user:1');
    $this->agent->answer('deploy.run', ['deployment' => [
        'id' => '20261008T130000Z', 'slug' => 'shop', 'status' => 'successful', 'trigger' => 'manual', 'ref' => 'main', 'commit' => str_repeat('c', 40),
        'release' => '20261008T130000Z', 'previous_release' => null, 'started_at' => '2026-10-08T13:00:00Z', 'finished_at' => '2026-10-08T13:01:05Z',
        'steps' => [], 'error' => null,
    ]])->answer('worker.apply', ['count' => 2, 'active' => 2])->answer('scheduler.apply', ['enabled' => true]);

    app(Deployer::class)->run($deployment);

    expect(opsCalled($this->agent))->toBe(['deploy.run', 'worker.apply', 'scheduler.apply'])
        ->and($this->agent->calls[1]['params'])->toBe(['slug' => 'shop', 'count' => 2]);
    $this->shop->refresh();
    expect($this->shop->initial_workers)->toBeNull()->and($this->shop->initial_scheduler)->toBeNull();
});

it('shows deployments with actor, duration and rollback', function () {
    $this->shop->deployments()->create(['status' => 'successful', 'trigger' => 'manual', 'ref' => 'main', 'release' => '20261007T120000Z',
        'requested_by' => 'user:7', 'started_at' => '2026-10-07 12:00:00', 'finished_at' => '2026-10-07 12:03:05', 'agent_deployment_id' => '20261007T120000Z']);
    $this->shop->deployments()->create(['status' => 'successful', 'trigger' => 'webhook', 'ref' => 'main', 'release' => '20261008T120000Z',
        'requested_by' => 'webhook:github', 'started_at' => '2026-10-08 12:00:00', 'finished_at' => '2026-10-08 12:00:42', 'agent_deployment_id' => '20261008T120000Z']);
    $this->agent->answer('deploy.list', ['current_release' => '20261008T120000Z', 'releases' => ['20261007T120000Z', '20261008T120000Z'], 'deployments' => []]);

    $this->get('/applications/shop/deployments')->assertOk()
        ->assertSee('A former user')->assertSee('GitHub push')->assertSee('3 min 05 s')->assertSee('42 s')
        ->assertSee('Roll back to this')->assertSee('Live')->assertDontSee('user:7');
});

it('rolls back to the previous release when none is named', function () {
    $this->agent->answer('deploy.revert', ['deployment' => [
        'id' => '20261008T140000Z', 'slug' => 'shop', 'status' => 'successful', 'trigger' => 'revert', 'ref' => 'main', 'commit' => null,
        'release' => '20261007T120000Z', 'previous_release' => '20261008T120000Z', 'started_at' => '2026-10-08T14:00:00Z',
        'finished_at' => '2026-10-08T14:00:01Z', 'steps' => [], 'error' => null,
    ]]);
    $this->post('/applications/shop/revert')->assertRedirect()->assertSessionHas('status');
    expect($this->agent->calls[0]['params'])->toBe(['slug' => 'shop']);
});

it('renders the database, workers, backups and logs pages', function () {
    $this->agent->answer('db.status', ['exists' => true, 'database' => 'co_shop', 'user' => 'co_shop', 'tables' => 12, 'size_bytes' => 3145728]);
    $this->get('/applications/shop/database')->assertOk()->assertSee('co_shop')->assertSee('3306')->assertSee('Reset password')->assertSee('Delete database');

    $this->agent->answer('worker.status', ['workers' => [['unit' => 'cloudops-shop-worker@1.service', 'active' => 'active']], 'scheduler' => true])
        ->answer('app.read', ['application' => agentApplication(['workers' => ['count' => 1, 'queues' => ['emails']]])]);
    $this->get('/applications/shop/workers')->assertOk()->assertSee('cloudops-shop-worker@1.service')->assertSee('Turn off')->assertSee('emails');

    $this->agent->answer('backup.list', ['backups' => [['id' => '20261008T030000Z', 'slug' => 'shop', 'created_at' => '2026-10-08T03:00:00Z',
        'database' => true, 'files' => true, 'size_bytes' => 2097152, 'sha256' => str_repeat('a', 64), 'location' => 'local']],
        'destination' => ['kind' => 'local', 'off_server' => false]]);
    $this->get('/applications/shop/backups')->assertOk()->assertSee('20261008T030000Z')->assertSee('kept on this server only')->assertSee('Back up now');

    $this->agent->answer('logs.read', ['lines' => ['GET /up 200'], 'truncated' => false]);
    $this->get('/applications/shop/logs')->assertOk()->assertSee('GET /up 200')->assertSee('Deployments');
});

it('warns on the create form when the server is at its application limit', function () {
    $this->agent->answer('system.capacity.read', RecordingAgent::capacitySample(20))->answer('tls.status', RecordingAgent::tlsStatusSample([]));
    $this->get('/applications/create')->assertOk()->assertSee('set up for 20 websites')->assertSee('my-site</span>.abdocloud.com', false);
});

it('never shows a deployment history of another application', function () {
    $other = Server::query()->firstOrFail()->applications()->create([
        'slug' => 'other', 'type' => 'php', 'php_version' => '8.3', 'repository_url' => 'https://github.com/example/other.git',
        'repository_branch' => 'main', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $other->deployments()->create(['status' => 'failed', 'trigger' => 'manual', 'ref' => 'main', 'requested_by' => 'user:99']);
    $this->agent->answer('deploy.list', ['current_release' => null, 'releases' => [], 'deployments' => []]);
    $this->get('/applications/shop/deployments')->assertOk()->assertDontSee('A former user');
    expect(Deployment::query()->count())->toBe(1);
});
