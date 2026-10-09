<?php

use App\Agent\Agent;
use App\Domains\DnsCheck;
use App\Domains\DomainChecker;
use App\Http\Middleware\AuthorizeWebsite;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\HostingJob;
use App\Models\Server;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\DownAgent;
use Tests\Support\RecordingAgent;

/*
 * Hosting accounts (M10): customer A's people never reach customer B's websites, and each role
 * gets exactly what ApplicationPolicy says. A refused request never reaches the agent.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->agent = new DownAgent;
    app()->instance(Agent::class, $this->agent);
    $server = Server::query()->firstOrFail();
    $this->shopCo = HostingAccount::query()->create(['name' => 'Shop Co']);
    $this->blogCo = HostingAccount::query()->create(['name' => 'Blog Co']);
    $make = function (string $slug, HostingAccount $account, string $hostname) use ($server): Application {
        $app = $server->applications()->create([
            'hosting_account_id' => $account->id, 'slug' => $slug, 'type' => 'laravel', 'php_version' => '8.3',
            'repository_url' => "git@github.com:example/{$slug}.git", 'repository_branch' => 'main',
            'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
        ]);
        $app->hostnames()->create(['hostname' => $hostname, 'is_primary' => true]);

        return $app;
    };
    $this->shop = $make('shop', $this->shopCo, 'www.shopco.test');
    $this->blog = $make('blog', $this->blogCo, 'www.blogco.test');
    $member = function (string $name, ?HostingAccount $account, string $role): User {
        $user = User::factory()->create(['name' => $name, 'is_admin' => false]);
        $account?->users()->attach($user->id, ['role' => $role]);

        return $user;
    };
    $this->alice = $member('Alice', $this->shopCo, 'owner');
    $this->dave = $member('Dave', $this->shopCo, 'developer');
    $this->carol = $member('Carol', $this->shopCo, 'viewer');
    $this->bob = $member('Bob', $this->blogCo, 'owner');
    $this->admin = User::factory()->create(['name' => 'Admin', 'is_admin' => true]);

    $this->deployment = Deployment::query()->create(['application_id' => $this->shop->id, 'status' => 'successful', 'trigger' => 'manual', 'ref' => 'main', 'requested_by' => "user:{$this->alice->id}"]);
    $this->job = HostingJob::query()->create(['application_id' => $this->shop->id, 'type' => 'file.copy', 'status' => 'queued', 'resource' => 'shop', 'stage' => 'Waiting to start', 'requested_by' => "user:{$this->alice->id}"]);
    $this->domain = Domain::query()->create(['hosting_account_id' => $this->shopCo->id, 'name' => 'shopco.test', 'verified_at' => now()]);
    Domain::query()->create(['hosting_account_id' => $this->blogCo->id, 'name' => 'blogco.test', 'verified_at' => now()]);
    app()->instance(DnsCheck::class, new DnsCheck(fn (): array => []));
    app()->bind(DomainChecker::class, fn ($app) => new DomainChecker($app->make(Agent::class), new DnsCheck(fn (): array => []), fn (): array => []));
    $this->serverJob = HostingJob::query()->create(['type' => 'certificates.renew', 'status' => 'queued', 'resource' => 'all certificates', 'stage' => 'Waiting to start', 'requested_by' => "user:{$this->admin->id}"]);
});

/**
 * Every route about one website, deployment or job, with its parameters filled in for shop.
 *
 * @return list<array{0: string, 1: string, 2: string}> method, url, route name
 */
function websiteRoutes(object $test): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RouteDefinition $route */
        $params = $route->parameterNames();
        if (array_intersect($params, ['application', 'deployment', 'job', 'domain']) === []) {
            continue;
        }
        $url = '/'.ltrim(strtr($route->uri(), [
            '{application}' => 'shop', '{upload}' => str_repeat('ab', 16), '{operation}' => 'copy',
            '{deployment}' => (string) $test->deployment->id, '{job}' => (string) $test->job->id, '{domain}' => 'shopco.test',
        ]), '/');
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $routes[] = [$method, $url, (string) $route->getName()];
        }
    }

    return $routes;
}

it('lists every website route in the account boundary (new routes are closed until listed)', function () {
    foreach (websiteRoutes($this) as [, $url, $name]) {
        expect(AuthorizeWebsite::ability($name))->not->toBeNull("{$name} ({$url}) has no ability in AuthorizeWebsite::ABILITIES");
    }
});

it("answers 404 for every route of another account's website, without reaching the agent", function () {
    $this->actingAs($this->bob);
    $routes = websiteRoutes($this);
    expect(count($routes))->toBeGreaterThan(40);
    foreach ($routes as [$method, $url, $name]) {
        $status = $this->call($method, $url)->status();
        expect($status)->toBe(404, "{$method} {$url} ({$name}) answered {$status} to a member of another account");
    }
    expect($this->agent->calls)->toBe([]);
});

it('gives a viewer the read-only sections and refuses every change', function () {
    $this->actingAs($this->carol);
    foreach (websiteRoutes($this) as [$method, $url, $name]) {
        $ability = AuthorizeWebsite::ability($name);
        $status = $this->call($method, $url)->status();
        if ($ability === 'view') {
            expect($status)->not->toBeIn([403, 404], "{$method} {$url} ({$name}) refused a viewer")
                ->and($status)->toBeLessThan(500, "{$method} {$url} ({$name}) failed for a viewer");
        } else {
            expect($status)->toBe(403, "{$method} {$url} ({$name}) answered {$status} to a viewer");
        }
    }
    $this->get('/applications/shop/deployments')->assertOk()->assertSee('View only')->assertDontSee('Deploy now')
        ->assertDontSee('href="'.route('files.index', $this->shop).'"', false)->assertDontSee('href="'.route('environment.edit', $this->shop).'"', false);
});

it('lets a developer change but not delete, and an owner delete', function () {
    $this->actingAs($this->dave);
    foreach (websiteRoutes($this) as [$method, $url, $name]) {
        $status = $this->call($method, $url)->status();
        if (in_array(AuthorizeWebsite::ability($name), ['delete', 'admin'], true)) {
            expect($status)->toBe(403, "{$method} {$url} ({$name}) let a developer delete or administer");
        } else {
            // (a 404 here comes from the page itself: these requests carry no file, path or upload)
            expect($status)->not->toBe(403, "{$method} {$url} ({$name}) refused a developer");
        }
    }
    $this->actingAs($this->alice);
    $this->delete('/applications/shop', ['confirm' => 'not-the-slug'])->assertRedirect()->assertSessionHasErrors('confirm');
    $this->delete('/applications/blog', ['confirm' => 'blog'])->assertNotFound();
    expect(Application::query()->whereIn('slug', ['shop', 'blog'])->count())->toBe(2);
});

it("hides another account's deployments, jobs and server jobs", function () {
    $this->actingAs($this->bob);
    $this->get("/deployments/{$this->deployment->id}")->assertNotFound();
    $this->get("/jobs/{$this->job->id}")->assertNotFound();
    $this->get("/jobs/{$this->job->id}/status")->assertNotFound();
    $this->post("/jobs/{$this->job->id}/cancel")->assertNotFound();
    $this->get("/jobs/{$this->serverJob->id}")->assertNotFound(); // the administrator's renewal
    expect(HostingJob::query()->whereKey($this->job->id)->value('status'))->toBe('queued');

    $this->actingAs($this->carol);
    $this->get("/jobs/{$this->job->id}/status")->assertOk();
    $this->post("/jobs/{$this->job->id}/cancel")->assertForbidden();
    $this->actingAs($this->admin);
    $this->get("/jobs/{$this->serverJob->id}/status")->assertOk();
});

it("keeps every list to the user's accounts", function () {
    Activity::log('files.upload', 'Uploaded shop-secret-plan.pdf', $this->shop);
    Activity::log('files.upload', 'Uploaded blog-banner.png', $this->blog);

    $this->actingAs($this->bob);
    foreach (['/', '/applications', '/activity', '/activity/log', '/https'] as $page) {
        $this->get($page)->assertOk()->assertDontSee('www.shopco.test')->assertDontSee('shop-secret-plan')->assertDontSee('Shop Co');
    }
    $this->get('/applications')->assertSee('www.blogco.test');
    $this->get('/activity/log')->assertSee('blog-banner.png');
    $active = $this->getJson('/activity/active')->assertOk()->json();
    expect($active['count'])->toBe(0)->and($active['jobs'])->toBe([]);

    $this->actingAs($this->alice);
    $this->get('/activity')->assertOk()->assertSee('Deployment #'.$this->deployment->id);
    $this->get('/activity/log')->assertSee('shop-secret-plan')->assertDontSee('blog-banner');
    expect($this->getJson('/activity/active')->json('count'))->toBe(1); // shop's queued job, not the server renewal

    $this->actingAs($this->admin);
    $this->get('/applications')->assertSee('www.shopco.test')->assertSee('www.blogco.test');
    $this->get('/activity/log')->assertSee('shop-secret-plan')->assertSee('blog-banner');
});

it("refuses another website's hostname without naming a website the user cannot see", function () {
    $this->actingAs($this->bob);
    $this->post('/applications/blog/domains', ['hostname' => 'www.shopco.test'])
        ->assertSessionHasErrors(['hostname' => 'www.shopco.test is already used by another website on this server.']);
    $this->post('/applications', ['slug' => 'blog2', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'www.shopco.test',
        'repository_url' => 'git@github.com:example/b.git', 'branch' => 'main'])
        ->assertSessionHasErrors(['primary_domain' => 'www.shopco.test is already used by another website on this server.']);
    expect($this->agent->calls)->toBe([]);

    $this->actingAs($this->admin);
    $this->post('/applications/blog/domains', ['hostname' => 'www.shopco.test'])
        ->assertSessionHasErrors(['hostname' => 'www.shopco.test is already a domain of the website shop: remove it there first.']);
});

it('creates websites only in an account where the user may', function () {
    $this->actingAs($this->bob);
    $this->post('/applications', ['account' => $this->shopCo->id, 'slug' => 'intruder', 'type' => 'php', 'php_version' => '8.3',
        'primary_domain' => 'intruder.blogco.test', 'repository_url' => 'git@github.com:example/i.git', 'branch' => 'main'])
        ->assertSessionHasErrors(['account' => 'Choose one of your hosting accounts.']);
    expect($this->agent->calls)->toBe([]);

    $this->actingAs($this->carol); // a viewer only
    $this->get('/applications/create')->assertForbidden();
    $this->get('/applications/import')->assertForbidden();
    $this->get('/applications')->assertOk()->assertDontSee('New website');

    // bob's website goes to his only account
    $recording = (new RecordingAgent)->answer('app.create', ['application' => ['slug' => 'blog2', 'type' => 'php', 'php_version' => '8.3', 'node_version' => '20',
        'document_root' => 'public', 'health_path' => '/', 'repository' => ['url' => 'git@github.com:example/b.git', 'branch' => 'main'], 'linux_user' => 'co-blog2'],
        'deploy_key' => ['public_key' => 'ssh-ed25519 AAAA', 'fingerprint' => 'SHA256:x']]);
    app()->instance(Agent::class, $recording);
    $this->actingAs($this->bob);
    $this->post('/applications', ['slug' => 'blog2', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'two.blogco.test',
        'repository_url' => 'git@github.com:example/b.git', 'branch' => 'main'])->assertRedirect('/applications/blog2');
    expect(Application::query()->where('slug', 'blog2')->value('hosting_account_id'))->toBe($this->blogCo->id);
});

it('keeps the HTTPS page to the user\'s hostnames and the server-wide actions to administrators', function () {
    app()->instance(Agent::class, (new RecordingAgent)->answer('tls.status', RecordingAgent::tlsStatusSample([
        ['hostname' => 'www.shopco.test', 'slug' => 'shop', 'zone' => null, 'status' => 'http'],
        ['hostname' => 'www.blogco.test', 'slug' => 'blog', 'zone' => null, 'status' => 'http'],
    ])));
    $this->actingAs($this->bob);
    $this->get('/https')->assertOk()->assertSee('www.blogco.test')->assertDontSee('www.shopco.test')
        ->assertDontSee('zone-abdocloud.com')->assertDontSee('Add a domain');
    $this->post('/https/domains', ['zone' => 'blogco.test'])->assertForbidden();
    $this->post('/https/renew')->assertForbidden();
    expect(HostingJob::query()->count())->toBe(2);
});

it('lets only administrators manage accounts, and moving a website moves who can reach it', function () {
    $this->actingAs($this->alice);
    $this->get('/accounts')->assertForbidden();
    $this->post('/accounts', ['name' => 'Mine'])->assertForbidden();
    $this->post('/accounts/move', ['website' => 'blog', 'account' => $this->shopCo->id])->assertForbidden();
    expect($this->blog->fresh()->hosting_account_id)->toBe($this->blogCo->id);

    $this->actingAs($this->admin);
    $this->get('/accounts')->assertOk()->assertSee('Shop Co')->assertSee('Blog Co')->assertSee('Alice');
    $this->post('/accounts', ['name' => 'Agency'])->assertRedirect();
    $agency = HostingAccount::query()->where('name', 'Agency')->sole();
    $this->post("/accounts/{$agency->id}/members", ['email' => $this->bob->email, 'role' => 'viewer'])->assertRedirect();
    // its address under Shop Co's domain stays with Shop Co: refused until it is removed
    $this->post('/accounts/move', ['website' => 'shop', 'account' => $agency->id])
        ->assertSessionHasErrors(['website' => 'www.shopco.test is under shopco.test, a domain of another account: remove that address or move the domain first.']);
    $this->shop->hostnames()->delete();
    $this->post('/accounts/move', ['website' => 'shop', 'account' => $agency->id])->assertRedirect()->assertSessionHasNoErrors();
    $this->delete("/accounts/{$agency->id}")->assertSessionHasErrors('account'); // it has a website now

    $this->actingAs($this->bob->fresh());
    $this->get('/applications/shop/deployments')->assertOk()->assertSee('View only');
    $this->actingAs($this->alice->fresh());
    $this->get('/applications/shop/deployments')->assertNotFound();
    expect(ActivityEntry::query()->where('action', 'like', 'account.%')->pluck('summary')->all())->toBe([
        'Created the hosting account Agency', "Gave {$this->bob->email} the role Viewer in Agency", 'Moved the website shop to Agency',
    ]);
});

it("shows a member the account's history, deleted websites included, and their own sign-ins only", function () {
    Activity::log('files.upload', 'Uploaded shop-logo.png', $this->shop);
    $this->shop->delete();
    $this->actingAs($this->bob);
    Activity::log('auth.signin', 'Signed in');
    $this->actingAs($this->alice);
    Activity::log('auth.signin', 'Signed in');

    $this->get('/activity/log')->assertOk()->assertSee('shop-logo.png');
    expect(ActivityEntry::query()->visibleTo($this->alice)->where('action', 'auth.signin')->pluck('user_id')->all())->toBe([$this->alice->id]);
    $this->actingAs($this->bob);
    $this->get('/activity/log')->assertOk()->assertDontSee('shop-logo.png');
    expect(ActivityEntry::query()->visibleTo($this->bob)->count())->toBe(1);
});

it('moves an existing server into a first account, its people becoming owners and administrators', function () {
    // Invitations and managed domains first (they reference the accounts), then the accounts.
    Domain::query()->delete();
    foreach (['2026_10_12_000100_create_invitations_table.php', '2026_10_09_000500_create_domains_table.php', '2026_10_09_000400_create_hosting_accounts.php'] as $migration) {
        $this->artisan('migrate:rollback', ['--path' => 'database/migrations/'.$migration])->assertSuccessful();
    }
    expect(Schema::hasTable('hosting_accounts'))->toBeFalse();
    $owner = DB::table('users')->insertGetId(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('migrate')->assertSuccessful();

    $main = HostingAccount::query()->where('name', 'Main')->sole();
    $user = User::query()->findOrFail($owner);
    expect($user->is_admin)->toBeTrue()->and($user->roleIn($main->id))->toBe('owner')
        ->and(Application::query()->whereNull('hosting_account_id')->count())->toBe(0)
        ->and(Application::query()->pluck('hosting_account_id')->unique()->all())->toBe([$main->id]);
});

it('creates panel users only into an account that exists, with a known role', function () {
    $this->artisan('cloudops:user:create', ['email' => 'new@example.com', '--role' => 'superuser'])->assertFailed();
    $this->artisan('cloudops:user:create', ['email' => $this->alice->email, '--account' => 'Shop Co'])->assertFailed();
    $this->artisan('cloudops:user:create', ['email' => 'new@example.com', '--account' => 'Nobody Inc'])->assertFailed();
    expect(User::query()->where('email', 'new@example.com')->exists())->toBeFalse();
});
