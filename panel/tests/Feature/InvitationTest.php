<?php

use App\Auth\Totp;
use App\Models\ActivityEntry;
use App\Models\AuditEvent;
use App\Models\HostingAccount;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/*
 * Inviting people from the browser (M10): an administrator invites an address into a hosting
 * account with a role; the link is shown once, its token kept only as a hash; it works once,
 * until it expires, unless revoked; accepting sets a password and a confirmed authenticator.
 */

uses(RefreshDatabase::class);

const INV_PASSWORD = 'a long passphrase for the invited person';

beforeEach(function () {
    $this->admin = User::factory()->create(['name' => 'Admin', 'is_admin' => true]);
    $this->client = HostingAccount::query()->create(['name' => 'Client Co']);
});

/** Create an invitation as the administrator; returns the token from the link shown once. */
function invite(object $test, array $over = []): string
{
    $test->actingAs($test->admin);
    $page = $test->post('/accounts/invitations', array_merge(['email' => 'Sara@Example.com', 'account' => $test->client->id, 'role' => 'developer', 'days' => 3], $over))
        ->assertOk()->assertSee('Invitation ready');
    expect($page->headers->get('Cache-Control'))->toContain('no-store');
    preg_match('~/invitations/accept#([A-Za-z0-9_-]{43})~', $page->getContent(), $m);
    expect($m)->toHaveCount(2);
    Auth::logout();
    session()->flush();

    return $m[1];
}

/** Accept an invitation as the invited person would; returns the TOTP secret. */
function accept(object $test, string $token, string $name = 'Sara'): string
{
    $test->get('/invitations/accept')->assertOk()->assertSee('Accept your invitation');
    $test->post('/invitations/accept', ['code' => $token, 'name' => $name, 'password' => INV_PASSWORD, 'password_confirmation' => INV_PASSWORD])
        ->assertRedirect('/invitations/two-factor');
    $test->get('/invitations/two-factor')->assertOk()->assertSee('<svg', false)->assertSee('sara@example.com');
    $secret = Crypt::decryptString(session('invitation.pending')['secret']);
    $test->post('/invitations/two-factor', ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/setup/done');

    return $secret;
}

it('invites someone into an account with a role, showing the link once and keeping only its hash', function () {
    $token = invite($this);
    $invitation = Invitation::query()->sole();
    expect($invitation->email)->toBe('sara@example.com')->and($invitation->role)->toBe('developer')->and($invitation->is_admin)->toBeFalse()
        ->and($invitation->token_hash)->toBe(hash('sha256', $token))->and($invitation->expires_at->between(now()->addDays(3)->subMinute(), now()->addDays(3)->addMinute()))->toBeTrue()
        ->and(json_encode([DB::table('invitations')->get()->all(), ActivityEntry::query()->get()->toArray(), AuditEvent::query()->get()->toArray()]))->not->toContain($token)
        ->and(ActivityEntry::query()->where('action', 'account.invite')->value('summary'))->toStartWith('Invited sara@example.com to Client Co as developer');

    $this->actingAs($this->admin)->get('/accounts')->assertOk()->assertSee('Invitations')->assertSee('sara@example.com')->assertDontSee($token);
});

it('lets the invited person set a password and an authenticator, once, and join the account with that role', function () {
    $token = invite($this);
    accept($this, $token);
    $user = User::query()->where('email', 'sara@example.com')->sole();
    expect(Auth::id())->toBe($user->id)->and($user->is_admin)->toBeFalse()->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->accounts()->sole()->id)->toBe($this->client->id)->and($user->accounts()->sole()->membership->role)->toBe('developer');
    $invitation = Invitation::query()->sole();
    expect($invitation->accepted_at)->not->toBeNull()->and($invitation->accepted_user_id)->toBe($user->id)->and($invitation->status())->toBe('accepted');
    $this->get('/setup/done')->assertOk()->assertSee('recovery codes');
    expect(AuditEvent::query()->where('operation', 'panel.invitation.accept')->where('outcome', 'ok')->exists())->toBeTrue()
        ->and(json_encode([session()->all(), ActivityEntry::query()->get()->toArray()]))->not->toContain($token)->not->toContain(INV_PASSWORD);

    // once: the same link no longer works
    Auth::logout();
    session()->flush();
    $this->post('/invitations/accept', ['code' => $token, 'name' => 'Mallory', 'password' => INV_PASSWORD, 'password_confirmation' => INV_PASSWORD])->assertSessionHasErrors('code');
    expect(User::query()->count())->toBe(2);
});

it('refuses an expired, revoked or replaced invitation, and a code that is not one', function () {
    $expired = invite($this, ['email' => 'old@example.com']);
    Invitation::query()->where('email', 'old@example.com')->update(['expires_at' => now()->subMinute()]);
    $revoked = invite($this, ['email' => 'gone@example.com']);
    $this->actingAs($this->admin)->delete('/accounts/invitations/'.Invitation::query()->where('email', 'gone@example.com')->value('id'))->assertSessionHas('status');
    Auth::logout();
    $replaced = invite($this);
    $newer = invite($this); // a newer invitation for the same address replaces the first
    foreach ([$expired, $revoked, $replaced, 'not-a-code', str_repeat('A', 43)] as $code) {
        $this->post('/invitations/accept', ['code' => $code, 'name' => 'X', 'password' => INV_PASSWORD, 'password_confirmation' => INV_PASSWORD])
            ->assertSessionHasErrors('code');
    }
    expect(User::query()->count())->toBe(1);
    accept($this, $newer);
    expect(User::query()->where('email', 'sara@example.com')->exists())->toBeTrue();
});

it('lets only one of two people holding the same link through', function () {
    $token = invite($this);
    // the first person passes step 1, then a second session does too
    $this->post('/invitations/accept', ['code' => $token, 'name' => 'First', 'password' => INV_PASSWORD, 'password_confirmation' => INV_PASSWORD])->assertRedirect();
    $first = session('invitation.pending');
    session()->flush();
    $secret = accept($this, $token, 'Second');
    Auth::logout();
    session()->flush();
    session()->put('invitation.pending', $first);
    $this->post('/invitations/two-factor', ['code' => Totp::code(Crypt::decryptString($first['secret']), Totp::step())])->assertRedirect('/invitations/accept');
    expect(User::query()->where('email', 'sara@example.com')->count())->toBe(1)->and(User::query()->where('email', 'sara@example.com')->value('name'))->toBe('Second');
});

it('makes a platform administrator only when an administrator chose so, and refuses an address that already signs in', function () {
    $token = invite($this, ['email' => 'ops@example.com', 'role' => 'viewer', 'admin' => '1']);
    $this->post('/invitations/accept', ['code' => $token, 'name' => 'Ops', 'password' => INV_PASSWORD, 'password_confirmation' => INV_PASSWORD])->assertRedirect();
    $secret = Crypt::decryptString(session('invitation.pending')['secret']);
    $this->post('/invitations/two-factor', ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/setup/done');
    expect(User::query()->where('email', 'ops@example.com')->sole()->is_admin)->toBeTrue();

    Auth::logout();
    $this->actingAs($this->admin)->post('/accounts/invitations', ['email' => 'OPS@example.com', 'account' => $this->client->id, 'role' => 'viewer', 'days' => 1])
        ->assertSessionHasErrors('email');
    $this->post('/accounts/invitations', ['email' => 'x@example.com', 'account' => $this->client->id, 'role' => 'viewer', 'days' => 30])->assertSessionHasErrors('days');
});

it('keeps invitations to administrators', function () {
    $owner = User::factory()->create(['is_admin' => false]);
    $this->client->users()->attach($owner->id, ['role' => 'owner']);
    $this->actingAs($owner)->post('/accounts/invitations', ['email' => 'x@example.com', 'account' => $this->client->id, 'role' => 'owner', 'days' => 3])->assertForbidden();
    expect(Invitation::query()->count())->toBe(0);
    $this->actingAs($this->admin)->post('/accounts/invitations', ['email' => 'x@example.com', 'account' => $this->client->id, 'role' => 'viewer', 'days' => 3])->assertOk();
    $this->actingAs($owner)->delete('/accounts/invitations/'.Invitation::query()->value('id'))->assertForbidden();
    expect(Invitation::query()->sole()->isUsable())->toBeTrue();
});
