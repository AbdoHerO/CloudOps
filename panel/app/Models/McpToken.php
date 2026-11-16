<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An MCP access token (Settings → MCP access). The plain token is shown once, when it is made;
 * the panel keeps its SHA-256 only. A request to /mcp with it acts as its user, with that
 * account's permissions, limited further by the scope.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $token_hash
 * @property string $prefix
 * @property string $scope
 * @property ?Carbon $expires_at
 * @property ?Carbon $last_used_at
 * @property ?string $last_used_ip
 * @property int $calls
 * @property ?Carbon $revoked_at
 * @property Carbon $created_at
 * @property-read User $user
 */
#[Fillable(['user_id', 'name', 'token_hash', 'prefix', 'scope', 'expires_at'])]
#[Hidden(['token_hash'])]
final class McpToken extends Model
{
    public const FULL = 'full';

    public const READ = 'read';

    public const SCOPES = [self::FULL => 'Full access', self::READ => 'Read only'];

    /** Every token starts with this, so a leaked one is easy to recognise (secret scanners too). */
    public const MARKER = 'cop_mcp_';

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime', 'calls' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A new plain token: the marker and 43 random URL-safe characters (256 bits).
     */
    public static function newToken(): string
    {
        return self::MARKER.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The active token a request presents, or null: unknown, revoked or expired.
     */
    public static function findActive(string $token): ?self
    {
        if (preg_match('/^'.preg_quote(self::MARKER, '/').'[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $found = self::query()->with('user')->where('token_hash', self::hash($token))->first();

        return $found !== null && $found->isActive() ? $found : null;
    }

    public function isActive(): bool
    {
        // The account is deleted with its tokens (cascade); a token never outlives it.
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function readOnly(): bool
    {
        return $this->scope !== self::FULL;
    }

    public function status(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->expires_at !== null && ! $this->expires_at->isFuture() => 'expired',
            default => 'active',
        };
    }
}
