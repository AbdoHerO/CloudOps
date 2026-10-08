<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Where new TOTP secrets come from (replaced in tests, which must know the secret).
 */
class SecretGenerator
{
    public function totpSecret(): string
    {
        return Totp::newSecret();
    }
}
