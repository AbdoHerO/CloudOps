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
 * Create another person who signs in to the panel (M10), with a password and an authenticator,
 * as a member of one hosting account. There is no public sign-up. The first account is
 * cloudops:owner:create (or the browser setup).
 */
final class UserCreate extends Command
{
    use EnrollsTwoFactor;

    protected $signature = 'cloudops:user:create {email} {--name=} {--account= : the hosting account (name or id) they join} {--role=developer : owner, developer or viewer} {--admin : a platform administrator (every account, the server itself)}';

    protected $description = 'Create a panel user, with mandatory 2FA, as a member of a hosting account';

    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $role = (string) $this->option('role');
        if (! isset(HostingAccount::ROLES[$role])) {
            $this->error('The role is owner, developer or viewer.');

            return self::FAILURE;
        }
        if (User::query()->where('email', $email)->exists()) {
            $this->error("{$email} already signs in to the panel. Change their accounts on the Accounts page.");

            return self::FAILURE;
        }
        $account = null;
        $choice = (string) $this->option('account');
        if ($choice !== '') {
            $account = HostingAccount::query()->where('name', $choice)->orWhere('id', ctype_digit($choice) ? (int) $choice : 0)->first();
            if ($account === null) {
                $this->error("There is no hosting account {$choice}. Create it on the Accounts page first.");

                return self::FAILURE;
            }
        } elseif (! $this->option('admin')) {
            $this->warn('Without --account, they see no website until an administrator adds them to an account.');
        }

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
            'name' => (string) ($this->option('name') ?: strstr($email, '@', true)),
            'email' => $email,
            'password' => Hash::make($password),
            'is_admin' => (bool) $this->option('admin'),
        ] + Arr::except($twoFactor, 'recovery'));
        $account?->users()->attach($user->id, ['role' => $role]);
        AuditEvent::record(Actor::current(), 'panel.user.create', 'ok');
        $this->info("{$email} created, two-factor authentication on".($account !== null ? ", {$role} of {$account->name}" : '').'.');
        $this->showRecoveryCodes($twoFactor['recovery']);

        return self::SUCCESS;
    }
}
