<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Domains\DnsCheck;
use App\Domains\DomainChecker;
use App\Models\ActivityEntry;
use App\Models\Application;
use App\Models\AuditEvent;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\HostingJob;
use App\Models\Server;
use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RecordingAgent;

/*
 * Managed domains (M4): independent domains owned by hosting accounts, their Cloudflare setup,
 * certificate, DNS records and addresses. The Cloudflare token goes to the agent and nowhere else.
 */

uses(RefreshDatabase::class);

const DNS_TOKEN = 'Zt0kenForMyshopOnly_abcdefghijkl';

beforeEach(function () {
    Queue::fake();
    config(['cloudops.server.public_ip' => '51.170.131.166']);
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->ns = ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'];
    app()->bind(DomainChecker::class, fn ($app) => new DomainChecker($app->make(Agent::class), new DnsCheck(fn (): array => []), fn (): array => $this->ns));
    $this->account = HostingAccount::query()->create(['name' => 'Shop Co']);
    $this->other = HostingAccount::query()->create(['name' => 'Client Co']);
    $this->owner = User::factory()->create(['name' => 'Owner', 'is_admin' => false]);
    $this->account->users()->attach($this->owner->id, ['role' => 'owner']);
    $this->actingAs($this->owner);
    $server = Server::query()->firstOrFail();
    $make = fn (string $slug, HostingAccount $account) => $server->applications()->create([
        'hosting_account_id' => $account->id, 'slug' => $slug, 'type' => 'php', 'php_version' => '8.3', 'repository_url' => '',
        'repository_branch' => 'upload', 'source' => 'upload', 'webhook_secret' => Application::newWebhookSecret(), 'status' => 'deployed',
    ]);
    $this->shop = $make('shop', $this->account);
    $this->shop->hostnames()->create(['hostname' => 'shop.abdocloud.com', 'is_primary' => true]);
    $this->blog = $make('blog', $this->account);
    $this->blog->hostnames()->create(['hostname' => 'blog.abdocloud.com', 'is_primary' => true]);
    $this->client = $make('client', $this->other);
    $this->client->hostnames()->create(['hostname' => 'www.client.ma', 'is_primary' => true]);
});

/** The answers the domain page needs: certificate, DNS token state and records. */
function domainAnswers(RecordingAgent $agent, string $zone, bool $secured = true, ?array $records = null): void
{
    $tls = RecordingAgent::tlsStatusSample([]);
    $tls['zones'] = $secured ? [$zone] : [];
    $tls['certificates'] = $secured ? [['name' => "zone-{$zone}", 'names' => [$zone, "*.{$zone}"], 'not_before' => '2026-10-08T00:00:00Z',
        'not_after' => '2027-10-08T00:00:00Z', 'days_left' => 365, 'status' => 'valid', 'in_use' => true]] : [];
    $agent->answer('tls.status', $tls)->answer('dns.zone.status', ['zones' => [[
        'zone' => $zone, 'connected' => $records !== null, 'token' => $records !== null ? 'ok' : 'missing', 'zone_id' => $records !== null ? str_repeat('a', 32) : null,
        'status' => $records !== null ? 'active' : null, 'name_servers' => $records !== null ? ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'] : [],
    ]]]);
    if ($records !== null) {
        $agent->answer('dns.records.list', ['zone' => $zone, 'records' => $records]);
    }
}

it('adds an independent domain to the hosting account, and refuses overlaps', function () {
    foreach (range(1, 6) as $i) {
        $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([])); // the server secures abdocloud.com
    }
    $this->post('/domains', ['name' => 'myshop.com'])->assertRedirect('/domains/myshop.com');
    $domain = Domain::query()->where('name', 'myshop.com')->sole();
    expect($domain->hosting_account_id)->toBe($this->account->id)->and($domain->status)->toBe('pending')
        ->and($domain->verified_at)->toBeNull(); // a member proves control before the domain counts
    $domain->update(['verified_at' => now()]);
    expect(ActivityEntry::query()->where('action', 'domain.create')->value('summary'))->toBe('Added the managed domain myshop.com')
        ->and(ActivityEntry::query()->where('action', 'domain.create')->value('hosting_account_id'))->toBe($this->account->id); // the account's history

    $this->post('/domains', ['name' => 'myshop.com'])->assertSessionHasErrors(['name' => 'myshop.com is already managed on this server.']);
    $this->post('/domains', ['name' => 'shop.myshop.com'])->assertSessionHasErrors(['name' => 'shop.myshop.com is under myshop.com, already managed: add it as a hostname of myshop.com.']);
    $this->post('/domains', ['name' => 'Bad_Domain'])->assertSessionHasErrors('name');
    // client.ma's addresses belong to another account's website
    $this->post('/domains', ['name' => 'client.ma'])->assertSessionHasErrors(['name' => 'Websites of another hosting account already use addresses under client.ma.']);
    // a domain of another account: its subdomains are not named
    Domain::query()->create(['hosting_account_id' => $this->other->id, 'name' => 'agency.example', 'verified_at' => now()]);
    $this->post('/domains', ['name' => 'www.agency.example'])->assertSessionHasErrors(['name' => 'www.agency.example is under a domain already managed on this server.']);
    // shared suffixes and the server's own domains are nobody's to claim
    $this->post('/domains', ['name' => 'co.ma'])->assertSessionHasErrors(['name' => 'co.ma is shared by many owners: add your own domain under it, such as myshop.co.ma.']);
    $this->post('/domains', ['name' => 'abdocloud.com'])->assertSessionHasErrors(['name' => 'abdocloud.com is already managed on this server.']);
    $this->post('/domains', ['name' => 'panel.abdocloud.com'])->assertSessionHasErrors(['name' => 'panel.abdocloud.com is already managed on this server.']);
    expect(Domain::query()->count())->toBe(2);
});

it('gives a member no address outside a verified domain of the account', function () {
    $this->post('/applications/shop/domains', ['hostname' => 'www.someone-else.com'])
        ->assertSessionHasErrors(['hostname' => 'www.someone-else.com is not under a domain of this hosting account: add the domain under Domains & SSL first.']);
    $claim = Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com']); // not verified
    $this->post('/applications/shop/domains', ['hostname' => 'www.myshop.com'])
        ->assertSessionHasErrors(['hostname' => "www.myshop.com is under myshop.com, which is not verified yet: connect its Cloudflare DNS on the domain's page first."]);
    $this->post('/domains/myshop.com/secure')->assertSessionHasErrors('domain');

    // an unverified claim blocks nobody: another account may still verify and use the name's subdomain
    $other = User::factory()->create(['is_admin' => false]);
    $this->other->users()->attach($other->id, ['role' => 'owner']);
    expect(Access::domainRefusal(['www.myshop.com'], $this->other->id))->not->toContain('another hosting account');

    // stopping an unverified claim never touches the server's certificates
    $this->delete('/domains/myshop.com', ['confirm' => 'myshop.com'])->assertRedirect('/domains');
    expect($this->agent->calls)->toBe([])->and(Domain::query()->whereKey($claim->id)->exists())->toBeFalse();

    // the administrator approves a claim; the server's own domains are taken back from claims
    $claim = Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com']);
    $squat = Domain::query()->create(['hosting_account_id' => $this->other->id, 'name' => 'abdocloud.com']);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->post('/domains/myshop.com/verify')->assertSessionHas('status');
    expect($claim->fresh()->verified_at)->not->toBeNull();
    $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([]));
    $this->artisan('cloudops:domains:adopt')->assertSuccessful();
    expect($squat->fresh()->hosting_account_id)->toBe(HostingAccount::main()->id)->and($squat->fresh()->verified_at)->not->toBeNull();
});

it("never names another account's website on a domain page", function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'client.ma', 'verified_at' => now()]); // www.client.ma is the other account's
    domainAnswers($this->agent, 'client.ma', true, []);
    $this->get('/domains/client.ma')->assertOk()->assertSee('www.client.ma')->assertSee('another hosting account')->assertDontSee('/applications/client');
});

it('shows a ready domain: on Cloudflare, secured, every address pointing here', function () {
    $domain = Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'abdocloud.com', 'verified_at' => now()]);
    domainAnswers($this->agent, 'abdocloud.com', true, [
        ['id' => str_repeat('1', 32), 'type' => 'A', 'name' => 'shop.abdocloud.com', 'content' => '51.170.131.166', 'proxied' => true, 'ttl' => 1, 'managed' => true],
        ['id' => str_repeat('2', 32), 'type' => 'A', 'name' => 'blog.abdocloud.com', 'content' => '51.170.131.166', 'proxied' => true, 'ttl' => 1, 'managed' => false],
        ['id' => str_repeat('3', 32), 'type' => 'MX', 'name' => 'abdocloud.com', 'content' => 'mail.example.net', 'proxied' => false, 'ttl' => 1, 'managed' => false],
    ]);
    $this->get('/domains/abdocloud.com')->assertOk()->assertSee('Ready')->assertSee('shop.abdocloud.com')->assertSee('blog.abdocloud.com')
        ->assertSee('mail.example.net')->assertSee('valid until 2027-10-08', false)->assertDontSee('Secure with HTTPS')->assertDontSee(DNS_TOKEN);
    $domain->refresh();
    expect($domain->status)->toBe('active')->and($domain->ssl_status)->toBe('active')->and($domain->dns_status)->toBe('ok')
        ->and($domain->dns_connected)->toBeTrue()->and($domain->nameserver_status)->toBe('cloudflare');
});

it('explains what to do when the domain is not on Cloudflare yet, or an address points elsewhere', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'abdocloud.com', 'verified_at' => now()]);
    $this->ns = ['ns1.registrar.example', 'ns2.registrar.example'];
    domainAnswers($this->agent, 'abdocloud.com', false);
    $this->get('/domains/abdocloud.com')->assertOk()->assertSee('Not on Cloudflare yet')->assertSee('ns1.registrar.example')
        ->assertSee('Secure with HTTPS')->assertSee('Connect');
    expect(Domain::query()->value('status'))->toBe('cloudflare_error');

    $this->ns = ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com'];
    domainAnswers($this->agent, 'abdocloud.com', true, [
        ['id' => str_repeat('1', 32), 'type' => 'A', 'name' => 'shop.abdocloud.com', 'content' => '203.0.113.50', 'proxied' => false, 'ttl' => 1, 'managed' => false],
    ]);
    $this->get('/domains/abdocloud.com')->assertOk()->assertSee('DNS needs attention')->assertSee('Points elsewhere')->assertSee('Missing')->assertSee('Create record');
    expect(Domain::query()->value('status'))->toBe('dns_error');
});

it('works with an agent that does not manage DNS yet', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'abdocloud.com', 'verified_at' => now()]);
    $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([]))->answer('dns.zone.status', new AgentError('unknown_operation', 'unknown operation dns.zone.status'));
    $this->get('/domains/abdocloud.com')->assertOk()->assertSee('needs agent 0.13 or later');
});

it('hands the Cloudflare token to the agent and nowhere else', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com']);
    $this->agent->answer('dns.zone.connect', new AgentError('invalid_params', 'the token reaches more than this domain: make one restricted to this domain only'));
    $this->post('/domains/myshop.com/dns', ['token' => DNS_TOKEN])
        ->assertSessionHasErrors(['token' => 'the token reaches more than this domain: make one restricted to this domain only']);
    expect(session()->getOldInput('token'))->toBeNull();

    $this->agent->answer('dns.zone.connect', ['zone' => 'myshop.com', 'zone_id' => str_repeat('a', 32), 'status' => 'active', 'name_servers' => ['ada.ns.cloudflare.com']]);
    $this->post('/domains/myshop.com/dns', ['token' => DNS_TOKEN])->assertRedirect('/domains/myshop.com')->assertSessionHas('status');
    expect($this->agent->calls[1])->toBe(['op' => 'dns.zone.connect', 'params' => ['zone' => 'myshop.com', 'token' => DNS_TOKEN]])
        ->and(Domain::query()->value('dns_connected'))->toBeTrue()
        ->and(Domain::query()->value('verified_at'))->not->toBeNull(); // Cloudflare accepting a zone-only token is the proof

    // nowhere in the panel's database or session
    $stored = json_encode([ActivityEntry::query()->get()->toArray(), AuditEvent::query()->get()->toArray(), Domain::query()->get()->toArray(), session()->all()]);
    expect($stored)->not->toContain(DNS_TOKEN)->and($stored)->not->toContain('Zt0ken');

    $this->post('/domains/myshop.com/dns', ['token' => 'short'])->assertSessionHasErrors('token');
    expect(count($this->agent->calls))->toBe(2);
});

it('keeps the token to the owner of the domain\'s account', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com', 'verified_at' => now()]);
    $dev = User::factory()->create(['is_admin' => false]);
    $this->account->users()->attach($dev->id, ['role' => 'developer']);
    $this->actingAs($dev);
    $this->post('/domains/myshop.com/dns', ['token' => DNS_TOKEN])->assertForbidden();
    $this->delete('/domains/myshop.com/dns')->assertForbidden();
    $this->delete('/domains/myshop.com', ['confirm' => 'myshop.com'])->assertForbidden();
    $stranger = User::factory()->create(['is_admin' => false]);
    $this->other->users()->attach($stranger->id, ['role' => 'owner']);
    $this->actingAs($stranger);
    $this->get('/domains/myshop.com')->assertNotFound();
    $this->post('/domains/myshop.com/dns', ['token' => DNS_TOKEN])->assertNotFound();
    expect($this->agent->calls)->toBe([]);
});

it('gives a website an address under the domain, with its DNS record when connected', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com', 'dns_connected' => true, 'verified_at' => now()]);
    $this->agent->answer('app.hostnames.set', ['application' => ['hostnames' => ['shop.abdocloud.com', 'www.myshop.com']]])
        ->answer('dns.record.set', ['action' => 'created', 'record' => ['id' => str_repeat('4', 32), 'type' => 'A', 'name' => 'www.myshop.com', 'content' => '51.170.131.166', 'proxied' => true, 'ttl' => 1, 'managed' => true]]);
    $this->post('/domains/myshop.com/hostnames', ['label' => 'www', 'website' => 'shop'])->assertRedirect('/domains/myshop.com')->assertSessionHas('status');
    expect($this->agent->calls[0]['params'])->toBe(['slug' => 'shop', 'hostnames' => ['shop.abdocloud.com', 'www.myshop.com']])
        ->and($this->agent->calls[1]['params'])->toBe(['zone' => 'myshop.com', 'name' => 'www.myshop.com', 'type' => 'A', 'content' => '51.170.131.166', 'proxied' => true])
        ->and($this->shop->hostnames()->pluck('hostname')->all())->toContain('www.myshop.com');

    // another account's website cannot take an address under it, nor can a website of this account get one twice
    $this->post('/domains/myshop.com/hostnames', ['label' => 'api', 'website' => 'client'])->assertSessionHasErrors('website');
    $this->post('/domains/myshop.com/hostnames', ['label' => 'www', 'website' => 'blog'])->assertSessionHasErrors(['label' => 'www.myshop.com is already a domain of the website shop: remove it there first.']);
    expect(count($this->agent->calls))->toBe(2);
});

it('moves an address to another website of the account, and puts it back if that fails', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com', 'verified_at' => now()]);
    $this->shop->hostnames()->create(['hostname' => 'www.myshop.com', 'is_primary' => false]);
    $this->agent->answer('app.hostnames.set', ['application' => ['hostnames' => ['shop.abdocloud.com']]])
        ->answer('app.hostnames.set', ['application' => ['hostnames' => ['blog.abdocloud.com', 'www.myshop.com']]]);
    $this->post('/domains/myshop.com/hostnames/move', ['hostname' => 'www.myshop.com', 'website' => 'blog'])->assertSessionHas('status');
    expect($this->blog->hostnames()->pluck('hostname')->all())->toContain('www.myshop.com')
        ->and($this->shop->hostnames()->pluck('hostname')->all())->not->toContain('www.myshop.com');

    $this->agent->answer('app.hostnames.set', ['application' => ['hostnames' => ['blog.abdocloud.com']]])
        ->answer('app.hostnames.set', new AgentError('operation_failed', 'nginx -t refused the site'))
        ->answer('app.hostnames.set', ['application' => ['hostnames' => ['blog.abdocloud.com', 'www.myshop.com']]]);
    $this->post('/domains/myshop.com/hostnames/move', ['hostname' => 'www.myshop.com', 'website' => 'shop'])->assertSessionHasErrors('hostname');
    expect($this->blog->hostnames()->pluck('hostname')->all())->toContain('www.myshop.com');
});

it("refuses an address under another account's domain wherever a hostname is added", function () {
    Domain::query()->create(['hosting_account_id' => $this->other->id, 'name' => 'client.ma', 'verified_at' => now()]);
    $this->post('/applications/shop/domains', ['hostname' => 'shop.client.ma'])
        ->assertSessionHasErrors(['hostname' => 'shop.client.ma is under a domain that another hosting account manages on this server.']);
    $this->post('/applications', ['slug' => 'intruder', 'type' => 'php', 'php_version' => '8.3', 'primary_domain' => 'intruder.client.ma',
        'repository_url' => 'git@github.com:example/i.git', 'branch' => 'main'])
        ->assertSessionHasErrors(['primary_domain' => 'intruder.client.ma is under a domain that another hosting account manages on this server.']);
    expect($this->agent->calls)->toBe([]);
});

it('stops managing a domain only once no website uses it', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'abdocloud.com', 'dns_connected' => true, 'verified_at' => now()]);
    $this->delete('/domains/abdocloud.com', ['confirm' => 'abdocloud.com'])->assertSessionHasErrors(['confirm' => 'Websites still use addresses under this domain: remove them first.']);
    $this->delete('/domains/abdocloud.com', ['confirm' => 'wrong'])->assertSessionHasErrors('confirm');
    $this->shop->hostnames()->delete();
    $this->blog->hostnames()->delete();
    $this->agent->answer('tls.zone.remove', ['zone' => 'abdocloud.com', 'removed' => true])->answer('dns.zone.disconnect', ['zone' => 'abdocloud.com', 'removed' => true]);
    $this->delete('/domains/abdocloud.com', ['confirm' => 'abdocloud.com'])->assertRedirect('/domains');
    expect(Domain::query()->count())->toBe(0)->and(array_column($this->agent->calls, 'op'))->toBe(['tls.zone.remove', 'dns.zone.disconnect']);
});

it('lets the administrator suspend a domain: no address can be added under it', function () {
    $domain = Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com', 'verified_at' => now()]);
    $this->post('/domains/myshop.com/suspend')->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->post('/domains/myshop.com/suspend')->assertSessionHas('status');
    expect($domain->fresh()->suspended_at)->not->toBeNull();
    $this->actingAs($this->owner);
    $this->post('/applications/shop/domains', ['hostname' => 'www.myshop.com'])->assertSessionHasErrors(['hostname' => 'www.myshop.com is under myshop.com, which is suspended.']);
    $this->post('/domains/myshop.com/secure')->assertSessionHasErrors('domain');
    expect(HostingJob::query()->count())->toBe(0)->and($this->agent->calls)->toBe([]);
});

it('lists the domains of the user\'s accounts, and adopts the domains secured before M4', function () {
    Domain::query()->create(['hosting_account_id' => $this->other->id, 'name' => 'client.ma', 'verified_at' => now()]);
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'myshop.com', 'verified_at' => now()]);
    $this->get('/domains')->assertOk()->assertSee('myshop.com')->assertDontSee('client.ma');

    $this->actingAs(User::factory()->create(['is_admin' => true]));
    $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([])); // abdocloud.com, secured before M4
    $this->get('/domains')->assertOk()->assertSee('abdocloud.com')->assertSee('client.ma')->assertSee('myshop.com');
    expect(Domain::query()->where('name', 'abdocloud.com')->value('hosting_account_id'))->toBe(HostingAccount::main()->id);
});

it('creates and deletes only through the agent, which refuses records it did not make', function () {
    Domain::query()->create(['hosting_account_id' => $this->account->id, 'name' => 'abdocloud.com', 'dns_connected' => true, 'verified_at' => now()]);
    $this->agent->answer('dns.record.set', new AgentError('conflict', 'this record was not made by CloudOps: change it in Cloudflare'));
    $this->post('/domains/abdocloud.com/records', ['hostname' => 'shop.abdocloud.com'])
        ->assertSessionHasErrors(['record' => 'this record was not made by CloudOps: change it in Cloudflare']);
    $this->post('/domains/abdocloud.com/records', ['hostname' => 'www.client.ma'])->assertSessionHasErrors(['record' => 'That address is not under this domain.']);
    $this->agent->answer('dns.record.delete', ['deleted' => true, 'record' => []]);
    $this->delete('/domains/abdocloud.com/records', ['id' => str_repeat('5', 32)])->assertSessionHas('status');
    $this->delete('/domains/abdocloud.com/records', ['id' => '../x'])->assertSessionHasErrors('record');
    expect(array_column($this->agent->calls, 'op'))->toBe(['dns.record.set', 'dns.record.delete']);
});
