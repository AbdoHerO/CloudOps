<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Status;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A long hosting operation run by the queue (App\Jobs\RunHostingJob), with a stage and a progress
 * the panel shows while it runs. params and result are safe metadata only: never a secret.
 *
 * @property int $id
 * @property ?int $application_id
 * @property string $type
 * @property string $status queued, running, successful, failed or cancelled
 * @property string $resource
 * @property ?string $stage
 * @property ?int $progress
 * @property ?array<string, mixed> $params
 * @property ?array<string, mixed> $result
 * @property ?string $error
 * @property ?string $error_detail
 * @property string $requested_by
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?Carbon $created_at
 * @property-read ?Application $application
 */
#[Fillable(['application_id', 'type', 'status', 'resource', 'stage', 'progress', 'params', 'result', 'error', 'error_detail', 'requested_by', 'started_at', 'finished_at'])]
class HostingJob extends Model
{
    public const ACTIVE = ['queued', 'running'];

    public const FINISHED = ['successful', 'failed', 'cancelled'];

    /** What each type is called in the panel. */
    public const LABELS = [
        'domain.secure' => 'Secure a domain',
        'certificates.renew' => 'Check and renew certificates',
        'certificate.issue' => 'Issue a certificate',
        'file.extract' => 'Extract an archive',
        'file.archive' => 'Create an archive',
        'file.copy' => 'Copy files',
        'file.delete' => 'Delete files',
        'application.import' => 'Import a website',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['params' => 'array', 'result' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'progress' => 'integer'];
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    /**
     * @param  Builder<HostingJob>  $query
     * @return Builder<HostingJob>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE);
    }

    public function label(): string
    {
        return self::LABELS[$this->type] ?? ucfirst(str_replace(['.', '_'], ' ', $this->type));
    }

    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED, true);
    }

    /**
     * Record how far the job is; shown live in the panel.
     */
    public function advance(string $stage, ?int $progress = null): void
    {
        $this->update(['stage' => mb_substr($stage, 0, 160), 'progress' => $progress === null ? null : max(0, min(100, $progress))]);
    }

    public function duration(): ?string
    {
        if ($this->started_at === null) {
            return null;
        }
        $seconds = (int) $this->started_at->diffInSeconds($this->finished_at ?? now());

        return $seconds < 60 ? "{$seconds} s" : sprintf('%d min %02d s', intdiv($seconds, 60), $seconds % 60);
    }

    /**
     * The state the panel polls while the job runs.
     *
     * @return array{id: int, status: string, label: string, stage: ?string, progress: ?int, error: ?string, finished: bool}
     */
    public function snapshot(): array
    {
        return [
            'id' => $this->id, 'status' => $this->status, 'label' => Status::label($this->status),
            'stage' => $this->stage, 'progress' => $this->progress, 'error' => $this->error, 'finished' => $this->isFinished(),
        ];
    }
}
