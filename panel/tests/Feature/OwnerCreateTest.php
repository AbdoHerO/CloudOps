<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('creates the single owner with a hashed password', function () {
    $this->artisan('cloudops:owner:create', ['email' => 'owner@example.com'])
        ->expectsQuestion('Password (at least 16 characters)', 'correct-horse-battery-staple')
        ->expectsQuestion('Confirm password', 'correct-horse-battery-staple')
        ->assertExitCode(0);

    $owner = User::query()->sole();
    expect($owner->email)->toBe('owner@example.com')
        ->and($owner->password)->not->toBe('correct-horse-battery-staple')
        ->and(Hash::check('correct-horse-battery-staple', $owner->password))->toBeTrue();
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
