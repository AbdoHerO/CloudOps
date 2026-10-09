<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * A person who signs in to the panel. Two-factor authentication is mandatory: an account without
 * a confirmed TOTP secret cannot sign in to the web panel. What they may manage comes from their
 * hosting accounts (a role in each); a platform administrator also runs the server itself.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property bool $is_admin platform administrator: every account, server-wide pages
 * @property ?string $two_factor_secret encrypted
 * @property ?list<string> $two_factor_recovery_codes encrypted list of hashes
 * @property ?Carbon $two_factor_confirmed_at
 * @property ?int $two_factor_last_step
 */
#[Fillable(['name', 'email', 'password', 'is_admin', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_step'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_last_step' => 'integer',
            'is_admin' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<HostingAccount, $this, Membership, 'membership'>
     */
    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(HostingAccount::class)->using(Membership::class)->as('membership')->withPivot('role')->withTimestamps();
    }

    /** @var array<int, string>|null account id => role, read once per request */
    private ?array $roles = null;

    /**
     * @return array<int, string> account id => role
     */
    public function roles(): array
    {
        if ($this->roles === null) {
            /** @var array<int, string> $roles */
            $roles = Membership::query()->where('user_id', $this->id)->pluck('role', 'hosting_account_id')->all();
            $this->roles = $roles;
        }

        return $this->roles;
    }

    public function forgetRoles(): void
    {
        $this->roles = null;
    }

    /**
     * @return list<int>
     */
    public function accountIds(): array
    {
        return array_keys($this->roles());
    }

    public function roleIn(?int $account): ?string
    {
        return $account === null ? null : ($this->roles()[$account] ?? null);
    }

    /**
     * The accounts where this user may create websites (owner or developer; every account for an
     * administrator).
     *
     * @return Collection<int, HostingAccount>
     */
    public function creatableAccounts(): Collection
    {
        if ($this->is_admin) {
            $all = HostingAccount::query()->orderBy('name')->get();

            return $all->isEmpty() ? $all->push(HostingAccount::main()) : $all;
        }
        $ids = array_keys(array_filter($this->roles(), fn (string $role): bool => in_array($role, ['owner', 'developer'], true)));

        return HostingAccount::query()->whereIn('id', $ids)->orderBy('name')->get();
    }

    public function hasTwoFactor(): bool
    {
        return $this->two_factor_confirmed_at !== null && is_string($this->two_factor_secret) && $this->two_factor_secret !== '';
    }
}
