<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Support\Facades\Cache;

/**
 * The one-time code that opens the owner setup on a panel without Cloudflare Access ("direct"
 * mode). Issued on the server (cloudops:setup-code), shown once, typed into /setup with the
 * owner's email. Only its SHA-256 is kept, for 24 hours; it is forgotten when the account is
 * created or a new code is issued.
 */
final class SetupCode
{
    private const KEY = 'cloudops.setup_code';

    public const HOURS = 24;

    // No 0/O, 1/I/L: easy to read and type.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /**
     * A new code (four groups of five characters, about 99 bits), replacing any previous one.
     */
    public static function issue(): string
    {
        $chars = '';
        for ($i = 0; $i < 20; $i++) {
            $chars .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }
        $code = implode('-', str_split($chars, 5));
        Cache::put(self::KEY, self::hash($code), now()->addHours(self::HOURS));

        return $code;
    }

    public static function pending(): bool
    {
        return is_string(Cache::get(self::KEY));
    }

    public static function matches(string $code): bool
    {
        $stored = Cache::get(self::KEY);

        return is_string($stored) && hash_equals($stored, self::hash($code));
    }

    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    private static function hash(string $code): string
    {
        // Case, spaces and dashes do not matter when typing it.
        return hash('sha256', strtoupper((string) preg_replace('/[\s-]+/', '', $code)));
    }
}
