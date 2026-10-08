<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Support\Facades\Hash;

/**
 * One-time recovery codes for a lost authenticator. Shown once; only their hashes are stored.
 */
final class RecoveryCodes
{
    public const COUNT = 8;

    /**
     * @return array{0: list<string>, 1: list<string>} the plain codes and their hashes
     */
    public static function generate(): array
    {
        $plain = [];
        for ($i = 0; $i < self::COUNT; $i++) {
            $raw = strtolower(Base32::encode(random_bytes(7))); // 12 characters
            $plain[] = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
        }

        return [$plain, array_map(fn (string $code): string => Hash::make($code), $plain)];
    }

    /**
     * The index of the matching hash, or null.
     *
     * @param  list<string>  $hashes
     */
    public static function match(array $hashes, string $code): ?int
    {
        $code = strtolower(trim($code));
        if (preg_match('/^[a-z2-7]{5}-[a-z2-7]{5}$/', $code) !== 1) {
            return null;
        }
        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, $hash)) {
                return $i;
            }
        }

        return null;
    }
}
