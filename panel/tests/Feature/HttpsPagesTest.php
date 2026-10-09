<?php

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->agent = new RecordingAgent;
    app()->instance(Agent::class, $this->agent);
    $this->actingAs(User::factory()->create());
});

/**
 * @param  list<array<string, mixed>>  $results
 * @return array<string, mixed>
 */
function tlsRun(array $results, int $failed = 0): array
{
    return ['at' => '2026-10-08T19:00:00Z', 'trigger' => 'panel', 'failed' => $failed, 'results' => $results];
}

it('shows the managed domains, certificates, hostnames and last run', function () {
    $this->agent->answer('tls.status', RecordingAgent::tlsStatusSample([
        ['hostname' => 'abdocloud.com', 'slug' => 'shop', 'zone' => 'abdocloud.com', 'certificate' => 'zone-abdocloud.com', 'status' => 'https'],
        ['hostname' => 'a.b.abdocloud.com', 'slug' => 'shop', 'zone' => 'abdocloud.com', 'certificate' => null, 'status' => 'pending'],
        ['hostname' => 'shop.cloudops.internal', 'slug' => 'shop', 'zone' => null, 'certificate' => null, 'status' => 'http'],
    ], tlsRun([['certificate' => 'zone-abdocloud.com', 'action' => 'renewed', 'detail' => 'valid for 365 days']])));

    $this->get('/https')->assertOk()
        ->assertSee('abdocloud.com, *.abdocloud.com')->assertSee('2027-10-08')->assertSee('automatically, 30 days before')
        ->assertSee('a.b.abdocloud.com · HTTPS pending')->assertSee('Not under a managed domain')->assertSee('shop.cloudops.internal')->assertSee('valid for 365 days')
        ->assertDontSee('PRIVATE KEY');
});

it('warns when the CloudOps Cloudflare token is missing', function () {
    $status = RecordingAgent::tlsStatusSample([]);
    $status['token'] = 'missing';
    $this->agent->answer('tls.status', $status);
    $this->get('/https')->assertOk()->assertSee('not on the server');
});

it('adds a managed domain through the agent', function () {
    $this->agent->answer('tls.zone.add', ['zone' => 'abdocloud.com', 'run' => tlsRun([
        ['certificate' => 'zone-abdocloud.com', 'action' => 'issued'], ['application' => 'shop', 'action' => 'site_updated'],
    ])]);
    $this->post('/https/domains', ['zone' => 'abdocloud.com'])->assertRedirect('/https')
        ->assertSessionHas('status', 'abdocloud.com is a managed domain: 1 issued, 1 site(s) updated.');
    expect($this->agent->calls[0])->toBe(['op' => 'tls.zone.add', 'params' => ['zone' => 'abdocloud.com']]);
});

it('refuses an invalid domain before calling the agent and shows agent refusals', function () {
    $this->post('/https/domains', ['zone' => 'Example.COM/../x'])->assertSessionHasErrors('zone');
    expect($this->agent->calls)->toBe([]);
    $this->agent->answer('tls.zone.add', new AgentError('operation_failed', 'the domain was not added: Cloudflare refused the certificate'));
    $this->from('/https')->post('/https/domains', ['zone' => 'other.org'])->assertSessionHasErrors('zone');
});

it('checks and renews the certificates now', function () {
    $this->agent->answer('tls.renew', tlsRun([['certificate' => 'zone-abdocloud.com', 'action' => 'valid', 'detail' => '364 days left']]))
        ->answer('tls.renew', new AgentError('operation_failed', '1 certificate or site change(s) failed; the certificates in use are unchanged'));
    $this->post('/https/renew')->assertRedirect('/https')->assertSessionHas('status', 'Certificates checked: 1 valid.');
    $this->post('/https/renew')->assertRedirect('/https')->assertSessionHasErrors('renew');
});
