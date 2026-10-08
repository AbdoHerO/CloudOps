<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use App\Auth\RecoveryCodes;
use App\Auth\SecretGenerator;
use App\Auth\Totp;
use Illuminate\Support\Carbon;

/**
 * Two-factor enrolment on the owner's terminal: the web panel has no enrolment page, so nobody
 * who only knows the password can attach their own authenticator.
 */
trait EnrollsTwoFactor
{
    /**
     * Show a new secret, require a valid code from the app, and return the 2FA attributes.
     *
     * @return ?array{two_factor_secret: string, two_factor_recovery_codes: list<string>, two_factor_confirmed_at: Carbon, two_factor_last_step: int, recovery: list<string>}
     */
    protected function enrollTwoFactor(string $email): ?array
    {
        $secret = app(SecretGenerator::class)->totpSecret();
        $this->line('Two-factor authentication is mandatory. Add this account to an authenticator app');
        $this->line('(scan the URI as a QR code, or type the secret):');
        $this->line('  '.Totp::uri('CloudOps', $email, $secret));
        $this->line('  secret: '.trim(chunk_split($secret, 4, ' ')));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $step = Totp::verify($secret, trim((string) $this->ask('6-digit code from the app')));
            if ($step !== null) {
                [$plain, $hashes] = RecoveryCodes::generate();

                return [
                    'two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashes,
                    'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step, 'recovery' => $plain,
                ];
            }
            $this->error('That code is not valid (check the time on the phone).');
        }

        return null;
    }

    /**
     * @param  list<string>  $codes
     */
    protected function showRecoveryCodes(array $codes): void
    {
        $this->warn('Recovery codes (each works once; store them offline, they are not shown again):');
        foreach ($codes as $code) {
            $this->line('  '.$code);
        }
    }
}
