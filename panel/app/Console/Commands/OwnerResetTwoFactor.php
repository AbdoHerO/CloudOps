<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\EnrollsTwoFactor;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Replace the owner's authenticator and recovery codes (lost phone), from the server's terminal.
 * The old secret and codes stop working, and every panel session of the owner is ended.
 */
final class OwnerResetTwoFactor extends Command
{
    use EnrollsTwoFactor;

    protected $signature = 'cloudops:owner:reset-2fa {email} {--confirm= : repeat the email to confirm}';

    protected $description = 'Enrol a new authenticator for the owner and replace the recovery codes';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $user = User::query()->where('email', $email)->first();
        if ($user === null || $this->option('confirm') !== $email) {
            $this->error('No such owner, or --confirm does not repeat the email.');

            return self::FAILURE;
        }
        $twoFactor = $this->enrollTwoFactor($email);
        if ($twoFactor === null) {
            $this->error('Not confirmed; the previous authenticator still applies.');

            return self::FAILURE;
        }
        $user->update(Arr::except($twoFactor, 'recovery'));
        // Remembered devices ("Remember this device") stop working too: their cookie holds the old token.
        $user->forceFill(['remember_token' => null])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        AuditEvent::record(Actor::current(), 'panel.owner.reset_2fa', 'ok');
        $this->info('New authenticator enrolled; existing panel sessions and remembered devices were ended.');
        $this->showRecoveryCodes($twoFactor['recovery']);

        return self::SUCCESS;
    }
}
