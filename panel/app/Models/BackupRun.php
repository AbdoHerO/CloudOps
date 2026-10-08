<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A queued backup or restore. The backup itself lives on the server (the agent's backup.list).
 *
 * @property int $id
 * @property string $kind backup or restore
 * @property ?string $backup_id
 * @property string $status pending, running, successful or failed
 * @property ?string $message
 */
#[Fillable(['application_id', 'kind', 'backup_id', 'status', 'message', 'requested_by', 'started_at', 'finished_at'])]
class BackupRun extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
