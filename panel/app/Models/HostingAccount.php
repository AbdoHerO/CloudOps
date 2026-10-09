<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A hosting account: the websites of one customer (later, of an organization's team) and the
 * people who may manage them. Being a member of one account gives no access to another: every
 * website page checks the account (ApplicationPolicy), and lists show only the accounts' websites.
 *
 * @property int $id
 * @property string $name
 * @property ?Carbon $created_at
 * @property-read ?Membership $membership the pivot, when loaded through a user
 */
#[Fillable(['name'])]
class HostingAccount extends Model
{
    /**
     * What a member may do. Owner: everything in the account, deletions included. Developer:
     * deploy, files, settings, domains, databases, workers, backups, but no deletion of a website,
     * a database or a backup. Viewer: the overview, deployments, domains, workers and backups.
     */
    public const ROLES = ['owner' => 'Owner', 'developer' => 'Developer', 'viewer' => 'Viewer'];

    /**
     * The account new websites go to when nobody chooses one (the first account; created on the
     * first call when there is none).
     */
    public static function main(): self
    {
        return self::query()->orderBy('id')->first() ?? self::query()->create(['name' => 'Main']);
    }

    /**
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /**
     * @return BelongsToMany<User, $this, Membership, 'membership'>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(Membership::class)->as('membership')->withPivot('role')->withTimestamps();
    }
}
