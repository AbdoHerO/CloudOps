<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The panel's mirror of an agent application record (contracts: application).
 *
 * @property string $slug
 * @property string $repository_branch
 * @property ?string $webhook_secret encrypted with the panel's APP_KEY
 * @property bool $migrate_on_deploy
 */
#[Fillable(['server_id', 'slug', 'type', 'php_version', 'node_version', 'document_root', 'health_path', 'repository_url', 'repository_branch', 'webhook_secret', 'migrate_on_deploy', 'status', 'current_release'])]
#[Hidden(['webhook_secret'])]
class Application extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['webhook_secret' => 'encrypted', 'migrate_on_deploy' => 'boolean'];
    }

    public static function newWebhookSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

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

    /**
     * @return HasMany<BackupRun, $this>
     */
    public function backupRuns(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    /**
     * @return HasMany<HealthCheck, $this>
     */
    public function healthChecks(): HasMany
    {
        return $this->hasMany(HealthCheck::class);
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
