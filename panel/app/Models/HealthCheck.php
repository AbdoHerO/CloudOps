<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One health check of an application (cloudops:monitor, every five minutes).
 *
 * @property bool $healthy
 * @property ?int $http_status
 * @property ?int $response_ms
 * @property int $workers_expected
 * @property int $workers_active
 * @property ?string $detail
 * @property Carbon $checked_at
 */
#[Fillable(['application_id', 'healthy', 'http_status', 'response_ms', 'workers_expected', 'workers_active', 'detail', 'checked_at'])]
class HealthCheck extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['healthy' => 'boolean', 'checked_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
