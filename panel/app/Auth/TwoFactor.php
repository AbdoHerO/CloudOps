<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Checks a second factor for a user: a TOTP code (accepted once) or a recovery code (consumed).
 */
final class TwoFactor
{
    /**
     * @return ?string 'totp' or 'recovery' when the code is valid; null otherwise
     */
    public function verify(User $user, string $code): ?string
    {
        if (! $user->hasTwoFactor()) {
            return null;
        }
        $code = trim($code);

        // Serialised per user: the same code submitted twice at once is accepted once.
        return DB::transaction(function () use ($user, $code): ?string {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $step = Totp::verify((string) $locked->two_factor_secret, $code, $locked->two_factor_last_step);
            if ($step !== null) {
                $locked->update(['two_factor_last_step' => $step]);

                return 'totp';
            }
            $hashes = $locked->two_factor_recovery_codes ?? [];
            $index = RecoveryCodes::match($hashes, $code);
            if ($index !== null) {
                unset($hashes[$index]);
                $locked->update(['two_factor_recovery_codes' => array_values($hashes)]);

                return 'recovery';
            }

            return null;
        });
    }
}
