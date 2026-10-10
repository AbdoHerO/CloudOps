<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The panel's mirror of an agent application record (contracts: application).
 *
 * @property string $slug
 * @property ?string $name
 * @property string $type laravel, php, static (files served by Nginx), nextjs or node (each its own Node.js process)
 * @property string $source git or upload (deployed from the files uploaded to its source folder)
 * @property string $repository_url empty for an upload website
 * @property string $repository_branch
 * @property string $health_path
 * @property ?int $initial_workers queue workers to start after the first successful deployment
 * @property ?bool $initial_scheduler scheduler to turn on after the first successful deployment
 * @property ?string $webhook_secret encrypted with the panel's APP_KEY
 * @property bool $migrate_on_deploy
 * @property ?int $hosting_account_id the account the website belongs to (M10)
 * @property ?Carbon $suspended_at offline on purpose since (app.suspend), or null
 * @property-read ?HostingAccount $account
 */
#[Fillable(['server_id', 'hosting_account_id', 'slug', 'name', 'type', 'php_version', 'node_version', 'document_root', 'health_path', 'source', 'repository_url', 'repository_branch', 'webhook_secret', 'migrate_on_deploy', 'initial_workers', 'initial_scheduler', 'status', 'current_release'])]
#[Hidden(['webhook_secret'])]
class Application extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['webhook_secret' => 'encrypted', 'migrate_on_deploy' => 'boolean', 'initial_workers' => 'integer', 'initial_scheduler' => 'boolean',
            'suspended_at' => 'datetime'];
    }

    /**
     * The name shown in the panel: the display name, or the slug.
     */
    public function label(): string
    {
        return $this->name !== null && $this->name !== '' ? $this->name : $this->slug;
    }

    /** The website types and their names in the panel. */
    public const TYPES = ['laravel' => 'Laravel', 'php' => 'Plain PHP', 'static' => 'Static site', 'nextjs' => 'Next.js', 'node' => 'Node.js app'];

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    /** Requests reach PHP-FPM (Laravel and plain PHP); a static or Next.js website has no PHP. */
    public function runsPhp(): bool
    {
        return $this->type === 'laravel' || $this->type === 'php';
    }

    /** A Next.js website: `next start` behind Nginx. */
    public function isNextJs(): bool
    {
        return $this->type === 'nextjs';
    }

    /** Served by its own Node.js process behind Nginx: a Next.js website or a Node.js app (npm start). */
    public function hasRuntime(): bool
    {
        return $this->type === 'nextjs' || $this->type === 'node';
    }

    public function isStatic(): bool
    {
        return $this->type === 'static';
    }

    /**
     * Deployed from its uploaded files (File Manager, "Website files") rather than Git.
     */
    public function isUploaded(): bool
    {
        return $this->source === 'upload';
    }

    public function primaryHostname(): ?string
    {
        $primary = $this->hostnames->firstWhere('is_primary', true) ?? $this->hostnames->first();

        return $primary?->hostname;
    }

    public static function newWebhookSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Only the websites $user may see: those of the accounts they belong to, or every website for
     * a platform administrator.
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
     * @return BelongsTo<HostingAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(HostingAccount::class, 'hosting_account_id');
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
     * @return HasMany<HostingJob, $this>
     */
    public function hostingJobs(): HasMany
    {
        return $this->hasMany(HostingJob::class);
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
