<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A queued backup or restore. The backup itself lives on the server (the agent's backup.list).
 *
 * @property int $id
 * @property string $kind backup or restore
 * @property ?string $backup_id
 * @property string $status pending, running, successful or failed
 * @property ?string $message
 * @property ?string $remote_status uploaded, failed or skipped (the off-server copy, D-23)
 * @property ?string $remote_message
 * @property ?string $remote_sha256
 * @property ?int $remote_size
 * @property ?Carbon $remote_uploaded_at
 */
#[Fillable(['application_id', 'kind', 'backup_id', 'status', 'message', 'requested_by', 'started_at', 'finished_at',
    'remote_status', 'remote_message', 'remote_sha256', 'remote_size', 'remote_uploaded_at'])]
class BackupRun extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'remote_uploaded_at' => 'datetime', 'remote_size' => 'integer'];
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
