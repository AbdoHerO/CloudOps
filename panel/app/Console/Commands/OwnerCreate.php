<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Create the single V1 owner account. There is no public sign-up.
 */
final class OwnerCreate extends Command
{
    protected $signature = 'cloudops:owner:create {email} {--name=Owner}';

    protected $description = 'Create the CloudOps owner account (V1 has exactly one)';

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

        User::query()->create([
            'name' => (string) $this->option('name'),
            'email' => $email,
            'password' => Hash::make($password),
        ]);
        $this->info("Owner {$email} created.");

        return self::SUCCESS;
    }
}
