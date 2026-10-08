<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * The panel's audit trail: who asked the agent for what, and the outcome. Never parameters.
 */
#[Fillable(['actor', 'operation', 'outcome'])]
class AuditEvent extends Model
{
    public const UPDATED_AT = null;

    public static function record(string $actor, string $operation, string $outcome): void
    {
        static::query()->create([
            'actor' => mb_substr($actor, 0, 128),
            'operation' => mb_substr($operation, 0, 64),
            'outcome' => mb_substr($outcome, 0, 64),
        ]);
    }
}
