<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The panel's mirror of an agent application record (contracts: application).
 */
#[Fillable(['server_id', 'slug', 'type', 'php_version', 'node_version', 'document_root', 'health_path', 'repository_url', 'repository_branch', 'status'])]
class Application extends Model
{
    /**
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return HasMany<Hostname, $this>
     */
    public function hostnames(): HasMany
    {
        return $this->hasMany(Hostname::class);
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }
}
