<?php

use App\Agent\Agent;
use App\Auth\RecoveryCodes;
use App\Auth\Totp;
use App\Http\Middleware\SecurityHeaders;
use App\Models\AuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\RecordingAgent;

uses(RefreshDatabase::class);

const OWNER_PASSWORD = 'correct-horse-battery-staple';

beforeEach(function () {
    $this->secret = Totp::newSecret();
    [$this->recovery, $hashes] = RecoveryCodes::generate();
    $this->owner = User::query()->create([
        'name' => 'Owner', 'email' => 'owner@example.com', 'password' => Hash::make(OWNER_PASSWORD),
        'two_factor_secret' => $this->secret, 'two_factor_recovery_codes' => $hashes, 'two_factor_confirmed_at' => now(), 'is_admin' => true,
    ]);
    $ready = ['ready' => true, 'agent_version' => '0.3.0', 'os' => ['id' => 'ubuntu', 'version_id' => '24.04', 'arch' => 'aarch64', 'supported' => true], 'checks' => []];
    $agent = (new RecordingAgent)->answer('system.prerequisites.read', $ready)
        ->answer('nginx.hostnames.read', ['hostnames' => []])->answer('system.prerequisites.read', $ready)
        ->answer('system.capacity.read', RecordingAgent::capacitySample())->answer('tls.status', RecordingAgent::tlsStatusSample([]));
    app()->instance(Agent::class, $agent);
});

function currentCode(string $secret): string
{
    return Totp::code($secret, Totp::step());
}

it('sends guests to the sign-in page', function () {
    $this->get('/')->assertRedirect('/login');
    $this->get('/applications')->assertRedirect('/login');
    $this->get('/login')->assertOk()->assertSee('Sign in');
});

it('signs in with the password and then a TOTP code', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD])->assertRedirect('/login/two-factor');
    $this->assertGuest();
    $this->get('/login/two-factor')->assertOk();

    $this->post('/login/two-factor', ['code' => currentCode($this->secret)])->assertRedirect('/');
    $this->assertAuthenticatedAs($this->owner);
    $this->get('/')->assertOk()->assertSee('Agent 0.3.0');
    expect(AuditEvent::query()->where('operation', 'panel.login')->value('outcome'))->toBe('ok');
});

it('answers a wrong password and an unknown account the same way', function () {
    $wrong = $this->post('/login', ['email' => 'owner@example.com', 'password' => 'not-the-password-at-all']);
    $unknown = $this->post('/login', ['email' => 'nobody@example.com', 'password' => OWNER_PASSWORD]);

    $wrong->assertSessionHasErrors(['email' => 'These credentials do not match.']);
    $unknown->assertSessionHasErrors(['email' => 'These credentials do not match.']);
    $this->get('/login/two-factor')->assertRedirect('/login');
    $this->assertGuest();
});

it('never signs in an account without a confirmed second factor', function () {
    $this->owner->update(['two_factor_confirmed_at' => null]);
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD])->assertSessionHasErrors('email');
    $this->get('/login/two-factor')->assertRedirect('/login');
});

it('refuses a wrong code, a reused code and a stale password step', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD]);
    $this->post('/login/two-factor', ['code' => '000000'])->assertSessionHasErrors(['code' => 'That code is not valid.']);
    $this->assertGuest();

    $code = currentCode($this->secret);
    $this->post('/login/two-factor', ['code' => $code])->assertRedirect('/');
    $this->post('/logout')->assertRedirect('/login');

    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD]);
    $this->post('/login/two-factor', ['code' => $code])->assertSessionHasErrors('code'); // same code again
    $this->assertGuest();

    $this->travel(6)->minutes();
    $this->post('/login/two-factor', ['code' => currentCode($this->secret)])->assertRedirect('/login');
    $this->assertGuest();
});

it('accepts each recovery code once', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD]);
    $this->post('/login/two-factor', ['code' => $this->recovery[0]])->assertRedirect('/');
    $this->assertAuthenticated();
    $this->post('/logout');

    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD]);
    $this->post('/login/two-factor', ['code' => $this->recovery[0]])->assertSessionHasErrors('code');
    expect($this->owner->refresh()->two_factor_recovery_codes)->toHaveCount(RecoveryCodes::COUNT - 1);
});

it('locks the second step after five wrong codes', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD]);
    foreach (range(1, 5) as $_) {
        $this->post('/login/two-factor', ['code' => '000000']);
    }
    $this->post('/login/two-factor', ['code' => currentCode($this->secret)])->assertSessionHasErrors('code');
    $this->assertGuest();
    expect(AuditEvent::query()->where('outcome', 'throttled_2fa')->exists())->toBeTrue();
});

it('locks the password step after five failures for an account', function () {
    foreach (range(1, 5) as $_) {
        $this->post('/login', ['email' => 'owner@example.com', 'password' => 'not-the-password-at-all']);
    }
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD])
        ->assertSessionHasErrors('email');
    $this->get('/login/two-factor')->assertRedirect('/login');
});

it('ends the session on sign-out', function () {
    $this->post('/login', ['email' => 'owner@example.com', 'password' => OWNER_PASSWORD]);
    $this->post('/login/two-factor', ['code' => currentCode($this->secret)]);
    $this->post('/logout')->assertRedirect('/login');
    $this->assertGuest();
    $this->get('/')->assertRedirect('/login');
});

it('sends a strict content security policy and never caches pages', function () {
    $response = $this->get('/login');
    expect($response->headers->get('Content-Security-Policy'))->toBe(SecurityHeaders::CSP)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_contains($c->getName(), 'session'));
    expect($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getSameSite())->toBe('strict');
});
