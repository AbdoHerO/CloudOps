<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A managed domain (M4): myshop.com, client.ma, abdocloud.com, each independent, each owned by
 * a hosting account. Its hostnames are the websites' hostnames under it (Hostname rows); its
 * certificate and its Cloudflare DNS token are kept by the agent on the server.
 *
 * @property int $id
 * @property ?int $hosting_account_id
 * @property string $name
 * @property string $status pending, verifying, active, dns_error, cloudflare_error, ssl_error, suspended
 * @property string $nameserver_status cloudflare, other, none, unknown
 * @property string $ssl_status none, pending, active, error
 * @property string $dns_status ok, issues, unknown
 * @property bool $dns_connected
 * @property ?string $cloudflare_zone_id
 * @property ?string $cloudflare_status
 * @property ?list<string> $nameservers
 * @property ?string $message
 * @property ?Carbon $checked_at
 * @property ?Carbon $suspended_at
 * @property ?Carbon $created_at
 * @property-read ?HostingAccount $account
 */
#[Fillable(['hosting_account_id', 'name', 'status', 'nameserver_status', 'ssl_status', 'dns_status', 'dns_connected', 'cloudflare_zone_id',
    'cloudflare_status', 'nameservers', 'message', 'checked_at', 'suspended_at'])]
class Domain extends Model
{
    /** The states, as the panel names them. */
    public const STATES = [
        'pending' => 'Waiting for the first check', 'verifying' => 'Being checked', 'active' => 'Ready',
        'dns_error' => 'DNS needs attention', 'cloudflare_error' => 'Not on Cloudflare yet', 'ssl_error' => 'HTTPS needs attention',
        'suspended' => 'Suspended',
    ];

    /** The badge tone of each state. */
    public const TONES = [
        'pending' => 'info', 'verifying' => 'brand', 'active' => 'ok', 'dns_error' => 'warn', 'cloudflare_error' => 'warn',
        'ssl_error' => 'bad', 'suspended' => 'plain',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['dns_connected' => 'boolean', 'nameservers' => 'array', 'checked_at' => 'datetime', 'suspended_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'name';
    }

    /**
     * @return BelongsTo<HostingAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
    }

    /**
     * The domains $user may see: their accounts' (every domain for an administrator).
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! $user->is_admin) {
            $query->whereIn('hosting_account_id', $user->accountIds());
        }
    }

    /**
     * Whether $hostname is this domain or a name under it.
     */
    public function covers(string $hostname): bool
    {
        return $hostname === $this->name || str_ends_with($hostname, '.'.$this->name);
    }

    /**
     * The managed domain $hostname belongs to: the longest one that covers it, or null.
     */
    public static function covering(string $hostname): ?self
    {
        $candidates = [];
        $labels = explode('.', $hostname);
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $candidates[] = implode('.', array_slice($labels, $i));
        }

        return self::query()->whereIn('name', $candidates)->get()->sortByDesc(fn (self $d): int => strlen($d->name))->first();
    }

    /**
     * The websites' hostnames under this domain (none of a deeper managed domain), with their website.
     *
     * @return Collection<int, Hostname>
     */
    public function hostnames(): Collection
    {
        $all = Hostname::query()->with('application')
            ->where(fn (Builder $q) => $q->where('hostname', $this->name)->orWhere('hostname', 'like', '%.'.addcslashes($this->name, '%_\\')))
            ->orderBy('hostname')->get();

        return $all->filter(fn (Hostname $h): bool => self::covering($h->hostname)?->id === $this->id)->values();
    }

    /**
     * The record name relative to the domain: '@' for the domain itself, 'www', 'api'...
     */
    public function relative(string $hostname): string
    {
        return $hostname === $this->name ? '@' : substr($hostname, 0, -strlen('.'.$this->name));
    }
}
