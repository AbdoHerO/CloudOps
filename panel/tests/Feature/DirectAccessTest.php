<?php

use App\Agent\Agent;
use App\Auth\PanelAccess;
use App\Auth\RecoveryCodes;
use App\Auth\SetupCode;
use App\Auth\Totp;
use App\Mcp\Handoff;
use App\Models\AuditEvent;
use App\Models\HostingAccount;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Tests\Support\RecordingAgent;

/*
 * A panel without Cloudflare Access (CLOUDOPS_ACCESS_MODE=direct, branch no-cloudflare-access):
 * the public site needs no Access token, the panel's own password + authenticator sign-in is the
 * gate, the owner account is created with a one-time setup code issued on the server, an
 * invitation link works by itself, and "Remember this device" keeps a browser signed in.
 */

uses(RefreshDatabase::class);

const DIRECT_PASSWORD = 'a long passphrase for the direct panel';

beforeEach(function () {
    config(['cloudops.access.mode' => 'direct', 'cloudops.access.remember_days' => 30,
        'cloudops.access.owner_emails' => ['owner@example.com'],
        // Access settings left over must not matter in direct mode.
        'cloudops.access.team_domain' => 'cloudops-test.cloudflareaccess.com', 'cloudops.access.aud' => 'aud-tag-0123456789']);
    app()->instance(Agent::class, new RecordingAgent);
});

/** Requests as if through the public site (panel.<domain>), with no Access token. */
function directPublic(object $test): object
{
    return $test->withServerVariables(['CLOUDOPS_PUBLIC' => '1']);
}

/** @return array{0: User, 1: string} an owner with a confirmed authenticator, and its secret */
function directOwner(): array
{
    $secret = Totp::newSecret();
    [, $hashes] = RecoveryCodes::generate();
    $user = User::query()->create([
        'name' => 'Owner', 'email' => 'owner@example.com', 'password' => Hash::make(DIRECT_PASSWORD),
        'two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashes, 'two_factor_confirmed_at' => now(), 'is_admin' => true,
    ]);
    HostingAccount::main()->users()->attach($user->id, ['role' => 'owner']);

    return [$user, $secret];
}

it('treats any mode other than "direct" as Cloudflare Access', function () {
    expect(PanelAccess::direct())->toBeTrue();
    config(['cloudops.access.mode' => 'Direct ']);
    expect(PanelAccess::direct())->toBeFalse();
    config(['cloudops.access.mode' => '']);
    expect(PanelAccess::mode())->toBe('cloudflare');
    config(['cloudops.access.remember_days' => 400]);
    expect(PanelAccess::rememberDays())->toBe(PanelAccess::MAX_REMEMBER_DAYS);
    config(['cloudops.access.remember_days' => -3]);
    expect(PanelAccess::rememberDays())->toBe(0);
});

it('opens the public site without an Access token, while every page still needs a sign-in', function () {
    directPublic($this)->get('/login')->assertOk()->assertSee('Sign in');
    directPublic($this)->get('/')->assertRedirect('/login');
    directPublic($this)->get('/applications')->assertRedirect('/login');
    // A forged Access header changes nothing either way.
    directPublic($this)->withHeader('Cf-Access-Jwt-Assertion', 'forged.token.value')->get('/login')->assertOk();
});

it('keeps the setup closed without a setup code, on the loopback site, and once an account exists', function () {
    directPublic($this)->get('/setup')->assertNotFound();
    directPublic($this)->get('/login')->assertOk(); // no redirect to the setup

    SetupCode::issue();
    $this->withServerVariables(['CLOUDOPS_LOOPBACK' => '1'])->get('/setup')->assertNotFound();
    $this->flushHeaders();
    directPublic($this)->get('/setup')->assertOk();

    config(['cloudops.access.owner_emails' => []]);
    directPublic($this)->get('/setup')->assertNotFound();
    config(['cloudops.access.owner_emails' => ['owner@example.com']]);

    User::factory()->create();
    directPublic($this)->get('/setup')->assertNotFound();
    directPublic($this)->post('/setup', ['name' => 'x', 'email' => 'owner@example.com', 'setup_code' => 'x',
        'password' => str_repeat('p', 20), 'password_confirmation' => str_repeat('p', 20)])->assertNotFound();
});

it('creates the owner account with the owner email and the one-time setup code', function () {
    $code = SetupCode::issue();
    expect($code)->toMatch('/^[A-Z2-9]{5}(-[A-Z2-9]{5}){3}$/');
    $form = ['name' => 'Karima', 'password' => DIRECT_PASSWORD, 'password_confirmation' => DIRECT_PASSWORD];

    directPublic($this)->get('/login')->assertRedirect('/setup');
    directPublic($this)->get('/setup')->assertOk()->assertSee('Setup code')->assertSee('Owner email');

    // A wrong code, and a right code with an address that is not an owner's, get the same answer.
    directPublic($this)->post('/setup', $form + ['email' => 'owner@example.com', 'setup_code' => 'AAAAA-AAAAA-AAAAA-AAAAA'])
        ->assertSessionHasErrors('setup_code');
    directPublic($this)->post('/setup', $form + ['email' => 'stranger@example.com', 'setup_code' => $code])
        ->assertSessionHasErrors('setup_code');
    expect(session()->has('setup.pending'))->toBeFalse()
        ->and(AuditEvent::query()->where('operation', 'panel.owner.setup')->where('outcome', 'invalid_code')->count())->toBe(2);

    // Case, spaces and dashes do not matter.
    $typed = strtolower(str_replace('-', ' ', $code));
    directPublic($this)->post('/setup', $form + ['email' => 'Owner@Example.com', 'setup_code' => $typed])
        ->assertRedirect('/setup/two-factor');
    directPublic($this)->get('/setup/two-factor')->assertOk()->assertSee('owner@example.com');
    $secret = Crypt::decryptString(session('setup.pending')['secret']);
    directPublic($this)->post('/setup/two-factor', ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/setup/done');

    $user = User::query()->sole();
    expect($user->email)->toBe('owner@example.com')
        ->and($user->name)->toBe('Karima')
        ->and($user->is_admin)->toBeTrue()
        ->and($user->hasTwoFactor())->toBeTrue()
        ->and(SetupCode::pending())->toBeFalse() // works once
        ->and(AuditEvent::query()->where('operation', 'panel.owner.setup')->where('outcome', 'ok')->value('actor'))->toBe('setup-code:owner@example.com');
    $this->assertAuthenticatedAs($user);
    directPublic($this)->post('/logout');
    directPublic($this)->get('/setup')->assertNotFound();
});

it('stops accepting setup codes after five wrong ones', function () {
    $code = SetupCode::issue();
    $form = ['name' => 'x', 'email' => 'owner@example.com', 'password' => DIRECT_PASSWORD, 'password_confirmation' => DIRECT_PASSWORD];
    for ($i = 0; $i < 5; $i++) {
        directPublic($this)->post('/setup', $form + ['setup_code' => 'WRONG-'.$i]);
    }
    directPublic($this)->post('/setup', $form + ['setup_code' => $code])->assertSessionHasErrors(['setup_code']);
    expect(session('errors')->first('setup_code'))->toContain('Too many attempts')
        ->and(session()->has('setup.pending'))->toBeFalse();
});

it('issues the setup code only on a panel without Access, before any account, for a known owner', function () {
    $this->artisan('cloudops:setup-code')->expectsOutputToContain('Setup code (valid 24 hours, works once): ')->assertExitCode(0);
    expect(SetupCode::pending())->toBeTrue()
        ->and(AuditEvent::query()->where('operation', 'panel.owner.setup_code')->exists())->toBeTrue();

    config(['cloudops.access.owner_emails' => []]);
    $this->artisan('cloudops:setup-code')->assertExitCode(1);
    config(['cloudops.access.owner_emails' => ['owner@example.com'], 'cloudops.access.mode' => 'cloudflare']);
    $this->artisan('cloudops:setup-code')->assertExitCode(1);
    config(['cloudops.access.mode' => 'direct']);
    User::factory()->create();
    $this->artisan('cloudops:setup-code')->assertExitCode(1);
});

it('remembers a device for the configured days only when asked', function () {
    [$owner, $secret] = directOwner();
    $recaller = Auth::guard('web')->getRecallerName();

    directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => DIRECT_PASSWORD]);
    directPublic($this)->get('/login/two-factor')->assertOk()->assertSee('Remember this device for 30 days');
    $response = directPublic($this)->post('https://panel.example.com/login/two-factor', ['code' => Totp::code($secret, Totp::step()), 'remember' => '1'])
        ->assertRedirect('/');
    $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $recaller);
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('strict')
        ->and($cookie->getExpiresTime())->toBeGreaterThan(now()->addDays(29)->getTimestamp())
        ->and($cookie->getExpiresTime())->toBeLessThan(now()->addDays(31)->getTimestamp())
        ->and($owner->refresh()->remember_token)->not->toBeNull()
        ->and(AuditEvent::query()->where('operation', 'panel.login')->value('outcome'))->toBe('ok_remembered');
});

it('does not remember a device when not asked, or when the panel does not offer it', function () {
    [$owner, $secret] = directOwner();
    $recaller = Auth::guard('web')->getRecallerName();

    directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => DIRECT_PASSWORD]);
    $plain = directPublic($this)->post('/login/two-factor', ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/');
    expect(collect($plain->headers->getCookies())->first(fn ($c) => $c->getName() === $recaller))->toBeNull();
    directPublic($this)->post('/logout');

    config(['cloudops.access.remember_days' => 0]);
    $owner->forceFill(['two_factor_last_step' => null])->save(); // the same code may be typed again in this test
    directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => DIRECT_PASSWORD]);
    directPublic($this)->get('/login/two-factor')->assertOk()->assertDontSee('Remember this device');
    $asked = directPublic($this)->post('/login/two-factor', ['code' => Totp::code($secret, Totp::step()), 'remember' => '1'])->assertRedirect('/');
    expect(collect($asked->headers->getCookies())->first(fn ($c) => $c->getName() === $recaller))->toBeNull();
});

it('signs a remembered device back in, until the owner signs out', function () {
    [$owner] = directOwner();
    $owner->forceFill(['remember_token' => 'remembered-device-token-0123456789'])->save();
    $recaller = Auth::guard('web')->getRecallerName();
    $value = $owner->id.'|remembered-device-token-0123456789|'.$owner->password;

    // No session at all: the remember cookie alone signs the browser in.
    directPublic($this)->withCookie($recaller, $value)->get('/setup/done')->assertRedirect('/');
    $this->assertAuthenticatedAs($owner);

    // Signing out forgets every remembered device (a new token).
    directPublic($this)->post('/logout');
    expect($owner->refresh()->remember_token)->not->toBe('remembered-device-token-0123456789');
    Auth::forgetGuards();
    directPublic($this)->withCookie($recaller, $value)->get('/setup/done')->assertRedirect('/login');
});

it('accepts an invitation from the link alone, once', function () {
    [$owner] = directOwner();
    $token = Invitation::newToken();
    Invitation::query()->create(['email' => 'sara@example.com', 'hosting_account_id' => HostingAccount::main()->id, 'role' => 'viewer',
        'token_hash' => Invitation::hash($token), 'expires_at' => now()->addDay(), 'invited_by' => $owner->id]);

    directPublic($this)->post('/invitations/accept', ['code' => $token, 'name' => 'Sara', 'password' => DIRECT_PASSWORD, 'password_confirmation' => DIRECT_PASSWORD])
        ->assertRedirect('/invitations/two-factor');
    $secret = Crypt::decryptString(session('invitation.pending')['secret']);
    directPublic($this)->post('/invitations/two-factor', ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/setup/done');

    expect(User::query()->where('email', 'sara@example.com')->exists())->toBeTrue()
        ->and(Invitation::query()->sole()->accepted_at)->not->toBeNull();
});

it('keeps the authenticator unless the setting is exactly "off"', function () {
    expect(PanelAccess::twoFactorRequired())->toBeTrue();
    foreach (['', 'Off', 'false', '0', 'disabled'] as $value) {
        config(['cloudops.access.two_factor' => $value]);
        expect(PanelAccess::twoFactorRequired())->toBeTrue();
    }
    config(['cloudops.access.two_factor' => 'off']);
    expect(PanelAccess::twoFactorRequired())->toBeFalse();
});

it('creates the owner account with the password only when the authenticator is off', function () {
    config(['cloudops.access.two_factor' => 'off']);
    $code = SetupCode::issue();

    directPublic($this)->get('/setup')->assertOk()->assertSee('signing in needs only this password')->assertDontSee('Step 1 of 2');
    directPublic($this)->post('/setup', ['name' => 'Karima', 'email' => 'owner@example.com', 'setup_code' => $code,
        'password' => DIRECT_PASSWORD, 'password_confirmation' => DIRECT_PASSWORD])->assertRedirect('/');

    $user = User::query()->sole();
    expect($user->hasTwoFactor())->toBeFalse()
        ->and($user->is_admin)->toBeTrue()
        ->and(SetupCode::pending())->toBeFalse()
        ->and(AuditEvent::query()->where('operation', 'panel.owner.setup')->value('outcome'))->toBe('ok_password_only');
    $this->assertAuthenticatedAs($user);
    directPublic($this)->get('/setup/two-factor')->assertRedirect('/'); // signed in: the guest pages send home
});

it('signs in with the password only, remembering the device when asked, when the authenticator is off', function () {
    config(['cloudops.access.two_factor' => 'off']);
    [$owner] = directOwner();
    $owner->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $recaller = Auth::guard('web')->getRecallerName();

    directPublic($this)->get('/login')->assertOk()->assertSee('Remember this device for 30 days')->assertDontSee('authenticator app is asked');
    directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => 'not the right password at all'])->assertSessionHasErrors('email');
    $this->assertGuest();

    $response = directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => DIRECT_PASSWORD, 'remember' => '1'])->assertRedirect('/');
    $this->assertAuthenticatedAs($owner);
    expect(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $recaller))->not->toBeNull()
        ->and(AuditEvent::query()->where('operation', 'panel.login')->where('outcome', 'like', 'ok%')->value('outcome'))->toBe('ok_password_only_remembered');
    directPublic($this)->post('/logout');
    directPublic($this)->get('/login/two-factor')->assertRedirect('/login');
});

it('still rate-limits password-only sign-ins', function () {
    config(['cloudops.access.two_factor' => 'off']);
    directOwner();
    for ($i = 0; $i < 5; $i++) {
        directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => 'wrong password number '.$i]);
    }
    directPublic($this)->post('/login', ['email' => 'owner@example.com', 'password' => DIRECT_PASSWORD])->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('accepts an invitation with a password only when the authenticator is off', function () {
    config(['cloudops.access.two_factor' => 'off']);
    [$owner] = directOwner();
    $token = Invitation::newToken();
    Invitation::query()->create(['email' => 'sara@example.com', 'hosting_account_id' => HostingAccount::main()->id, 'role' => 'viewer',
        'token_hash' => Invitation::hash($token), 'expires_at' => now()->addDay(), 'invited_by' => $owner->id]);

    directPublic($this)->get('/invitations/accept')->assertOk()->assertDontSee('next you link an authenticator app');
    directPublic($this)->post('/invitations/accept', ['code' => $token, 'name' => 'Sara', 'password' => DIRECT_PASSWORD, 'password_confirmation' => DIRECT_PASSWORD])
        ->assertRedirect('/');
    $sara = User::query()->where('email', 'sara@example.com')->sole();
    expect($sara->hasTwoFactor())->toBeFalse();
    $this->assertAuthenticatedAs($sara);
});

it('gives an AI agent the MCP prompt without Cloudflare Access headers in direct mode', function () {
    // Access settings left over do not matter: in direct mode the agent reaches /mcp through Cloudflare like the panel.
    expect(Handoff::behindAccess())->toBeFalse()
        ->and(Handoff::prompt('cop_mcp_example', 'full'))->not->toContain('CF-Access-Client-Id')->toContain('/mcp');
    config(['cloudops.access.mode' => 'cloudflare']);
    expect(Handoff::behindAccess())->toBeTrue()
        ->and(Handoff::prompt('cop_mcp_example', 'full'))->toContain('CF-Access-Client-Id');
});
