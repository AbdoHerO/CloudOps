<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\EnrollsTwoFactor;
use App\Models\AuditEvent;
use App\Models\HostingAccount;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Create the single V1 owner account, with two-factor authentication. There is no public sign-up.
 */
final class OwnerCreate extends Command
{
    use EnrollsTwoFactor;

    protected $signature = 'cloudops:owner:create {email} {--name=Owner}';

    protected $description = 'Create the CloudOps owner account (V1 has exactly one), with mandatory 2FA';

    public function handle(): int
    {
        if (User::query()->exists()) {
            $this->error('An owner account already exists. V1 supports exactly one.');

            return self::FAILURE;
        }
        $email = (string) $this->argument('email');
        $password = (string) $this->secret('Password (at least 16 characters)');
        $confirm = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'password_confirmation' => $confirm],
            ['email' => ['required', 'email:rfc'], 'password' => ['required', 'string', 'min:16', 'confirmed']],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $twoFactor = $this->enrollTwoFactor($email);
        if ($twoFactor === null) {
            $this->error('Two-factor authentication was not confirmed; no account was created.');

            return self::FAILURE;
        }

        $user = User::query()->create([
            'name' => (string) $this->option('name'),
            'email' => $email,
            'password' => Hash::make($password),
            'is_admin' => true,
        ] + Arr::except($twoFactor, 'recovery'));
        HostingAccount::main()->users()->attach($user->id, ['role' => 'owner']);
        AuditEvent::record(Actor::current(), 'panel.owner.create', 'ok');
        $this->info("Owner {$email} created, two-factor authentication on.");
        $this->showRecoveryCodes($twoFactor['recovery']);

        return self::SUCCESS;
    }
}
