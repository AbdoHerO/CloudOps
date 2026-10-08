<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One signed webhook delivery. The (provider, delivery_id) pair is unique, so a replayed delivery
 * is refused. Payloads are never stored.
 */
#[Fillable(['application_id', 'provider', 'delivery_id', 'event', 'outcome', 'deployment_id'])]
class WebhookDelivery extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<Application, $this>
     */
    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
