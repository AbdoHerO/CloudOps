<?php

use App\Auth\RecoveryCodes;
use App\Auth\SecretGenerator;
use App\Auth\Totp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

const KNOWN_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

beforeEach(function () {
    app()->instance(SecretGenerator::class, new class extends SecretGenerator
    {
        public function totpSecret(): string
        {
            return KNOWN_SECRET;
        }
    });
});

it('creates the single owner with a hashed password and confirmed two-factor authentication', function () {
    $this->artisan('cloudops:owner:create', ['email' => 'owner@example.com'])
        ->expectsQuestion('Password (at least 16 characters)', 'correct-horse-battery-staple')
        ->expectsQuestion('Confirm password', 'correct-horse-battery-staple')
        ->expectsOutputToContain('otpauth://totp/CloudOps:owner%40example.com?secret='.KNOWN_SECRET)
        ->expectsQuestion('6-digit code from the app', Totp::code(KNOWN_SECRET, Totp::step()))
        ->expectsOutputToContain('Recovery codes')
        ->assertExitCode(0);

    $owner = User::query()->sole();
    expect($owner->email)->toBe('owner@example.com')
        ->and(Hash::check('correct-horse-battery-staple', $owner->password))->toBeTrue()
        ->and($owner->hasTwoFactor())->toBeTrue()
        ->and($owner->two_factor_recovery_codes)->toHaveCount(RecoveryCodes::COUNT);
    $raw = DB::table('users')->first();
    expect((string) $raw->two_factor_secret)->not->toContain(KNOWN_SECRET); // encrypted at rest
});

it('creates nothing when the code is never confirmed', function () {
    $this->artisan('cloudops:owner:create', ['email' => 'owner@example.com'])
        ->expectsQuestion('Password (at least 16 characters)', 'correct-horse-battery-staple')
        ->expectsQuestion('Confirm password', 'correct-horse-battery-staple')
        ->expectsQuestion('6-digit code from the app', '000000')
        ->expectsQuestion('6-digit code from the app', '111111')
        ->expectsQuestion('6-digit code from the app', 'nope')
        ->assertExitCode(1);

    expect(User::query()->count())->toBe(0);
});

it('refuses a second owner', function () {
    User::factory()->create();
    $this->artisan('cloudops:owner:create', ['email' => 'second@example.com'])->assertExitCode(1);
    expect(User::query()->count())->toBe(1);
});

it('refuses short or mismatched passwords', function (string $password, string $confirm) {
    $this->artisan('cloudops:owner:create', ['email' => 'owner@example.com'])
        ->expectsQuestion('Password (at least 16 characters)', $password)
        ->expectsQuestion('Confirm password', $confirm)
        ->assertExitCode(1);
    expect(User::query()->count())->toBe(0);
})->with([
    'too short' => ['short-pass', 'short-pass'],
    'mismatch' => ['correct-horse-battery-staple', 'correct-horse-battery-stapl3'],
]);

it('replaces the authenticator from the terminal and ends sessions and remembered devices', function () {
    $owner = User::factory()->create(['email' => 'owner@example.com', 'two_factor_secret' => Totp::newSecret(), 'two_factor_confirmed_at' => now(),
        'remember_token' => 'a-remembered-device-token']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);

    $this->artisan('cloudops:owner:reset-2fa', ['email' => 'owner@example.com'])->assertExitCode(1); // no --confirm
    $this->artisan('cloudops:owner:reset-2fa', ['email' => 'owner@example.com', '--confirm' => 'owner@example.com'])
        ->expectsQuestion('6-digit code from the app', Totp::code(KNOWN_SECRET, Totp::step()))
        ->assertExitCode(0);

    expect($owner->refresh()->two_factor_secret)->toBe(KNOWN_SECRET)
        ->and($owner->remember_token)->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $owner->id)->count())->toBe(0);
});
