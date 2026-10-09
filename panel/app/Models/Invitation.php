<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An invitation to sign in to the panel (M10), sent by an administrator: a person, by email,
 * joins one hosting account with a role (and is a platform administrator only if an administrator
 * chose so). The token is 32 random bytes shown once in the invitation link; the database keeps
 * only its SHA-256. It works once, until it expires, unless it is revoked.
 *
 * @property int $id
 * @property string $email
 * @property ?int $hosting_account_id
 * @property ?string $role
 * @property bool $is_admin
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property ?Carbon $accepted_at
 * @property ?int $accepted_user_id
 * @property ?Carbon $revoked_at
 * @property ?int $invited_by
 * @property ?HostingAccount $account
 * @property ?User $inviter
 */
#[Fillable(['email', 'hosting_account_id', 'role', 'is_admin', 'token_hash', 'expires_at', 'invited_by'])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    /** How long an invitation may live, in days. */
    public const MAX_DAYS = 7;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_admin' => 'boolean', 'expires_at' => 'datetime', 'accepted_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    /** @return BelongsTo<HostingAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** A new token: 32 random bytes, URL-safe. */
    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** The invitation a token opens, when it can still be used. */
    public static function usable(string $token): ?self
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $invitation = self::query()->where('token_hash', self::hash($token))->first();

        return $invitation?->isUsable() ? $invitation : null;
    }

    public function isUsable(): bool
    {
        return $this->accepted_at === null && $this->revoked_at === null && $this->expires_at->isFuture();
    }

    public function status(): string
    {
        return match (true) {
            $this->accepted_at !== null => 'accepted',
            $this->revoked_at !== null => 'revoked',
            $this->expires_at->isPast() => 'expired',
            default => 'pending',
        };
    }
}
