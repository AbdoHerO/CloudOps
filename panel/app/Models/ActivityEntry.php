<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One action in the audit log, in plain words. Never a value, a password or file contents.
 *
 * @property int $id
 * @property ?int $application_id
 * @property ?string $website
 * @property ?int $user_id
 * @property string $actor
 * @property string $action
 * @property string $summary
 * @property string $outcome ok or failed
 * @property ?string $ip
 * @property ?Carbon $created_at
 * @property-read ?User $user
 * @property-read ?Application $application
 */
#[Fillable(['application_id', 'website', 'user_id', 'actor', 'action', 'summary', 'outcome', 'ip'])]
class ActivityEntry extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    /**
     * Kept for a year (model:prune, daily).
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subYear());
    }

    protected $table = 'activity_log';

    /** What each family of actions is called in the panel's filter. */
    public const KINDS = [
        'website' => 'Websites', 'deploy' => 'Deployments', 'files' => 'Files', 'env' => 'Settings', 'database' => 'Databases',
        'domain' => 'Domains & SSL', 'workers' => 'Workers', 'backup' => 'Backups', 'auth' => 'Sign-ins', 'job' => 'Jobs',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * Who did it, for display: the user's name, "GitHub push", "Command line", "Schedule".
     */
    public function who(): string
    {
        return match (true) {
            $this->user !== null => $this->user->name,
            str_starts_with($this->actor, 'webhook:') => ucfirst(substr($this->actor, 8)).' push',
            str_starts_with($this->actor, 'cli:') => 'Command line',
            $this->actor === 'scheduler' => 'Schedule',
            str_starts_with($this->actor, 'user:') => 'A former user',
            default => $this->actor,
        };
    }
}
