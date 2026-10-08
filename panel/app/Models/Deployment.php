<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A deployment as the panel sees it: queued here (pending), run by the agent (running), then the
 * agent's own record (contracts: deployment) is copied back.
 *
 * @property int $id
 * @property int $application_id
 * @property string $status pending, running, successful, failed or rolled_back
 * @property string $trigger manual, webhook or revert
 * @property string $ref
 * @property bool $migrate
 * @property bool $build_assets
 * @property ?string $agent_deployment_id
 * @property ?string $release
 * @property ?string $error_step
 * @property ?string $error_message
 * @property ?list<array{name: string, status: string, duration_ms: int, detail?: string}> $steps
 */
#[Fillable(['application_id', 'agent_deployment_id', 'status', 'trigger', 'ref', 'commit', 'release', 'migrate', 'build_assets', 'requested_by', 'error_step', 'error_message', 'steps', 'started_at', 'finished_at'])]
class Deployment extends Model
{
    public const FINISHED = ['successful', 'failed', 'rolled_back'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'finished_at' => 'datetime', 'steps' => 'array',
            'migrate' => 'boolean', 'build_assets' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
