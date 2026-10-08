<?php

use App\Auth\Base32;
use App\Auth\Totp;

// RFC 6238 appendix B, SHA-1, secret "12345678901234567890"; 6-digit codes are the last 6 digits.
it('matches the RFC 6238 test vectors', function (int $time, string $code) {
    $secret = Base32::encode('12345678901234567890');
    expect(Totp::code($secret, Totp::step($time)))->toBe($code);
})->with([
    [59, '287082'],
    [1111111109, '081804'],
    [1111111111, '050471'],
    [1234567890, '005924'],
    [2000000000, '279037'],
    [20000000000, '353130'],
]);

it('round-trips base32 and rejects other characters', function () {
    foreach (['', 'f', 'fo', 'foo', 'foob', 'fooba', 'foobar', random_bytes(20)] as $bytes) {
        expect(Base32::decode(Base32::encode($bytes)))->toBe($bytes);
    }
    expect(Base32::encode('foobar'))->toBe('MZXW6YTBOI'); // RFC 4648 section 10, without padding
    expect(fn () => Base32::decode('not base32!'))->toThrow(InvalidArgumentException::class);
});

it('accepts one step of drift, refuses older steps and a reused step', function () {
    $secret = Totp::newSecret();
    $now = 1_800_000_000;
    $step = Totp::step($now);

    expect(Totp::verify($secret, Totp::code($secret, $step), null, $now))->toBe($step)
        ->and(Totp::verify($secret, Totp::code($secret, $step - 1), null, $now))->toBe($step - 1)
        ->and(Totp::verify($secret, Totp::code($secret, $step + 1), null, $now))->toBe($step + 1)
        ->and(Totp::verify($secret, Totp::code($secret, $step - 2), null, $now))->toBeNull()
        ->and(Totp::verify($secret, Totp::code($secret, $step), $step, $now))->toBeNull() // replay
        ->and(Totp::verify($secret, '12345', null, $now))->toBeNull()
        ->and(Totp::verify($secret, 'abcdef', null, $now))->toBeNull();
});

it('builds an otpauth URI for authenticator apps', function () {
    expect(Totp::uri('CloudOps', 'owner@example.com', 'ABCDEFGH'))
        ->toBe('otpauth://totp/CloudOps:owner%40example.com?secret=ABCDEFGH&issuer=CloudOps&algorithm=SHA1&digits=6&period=30');
});
