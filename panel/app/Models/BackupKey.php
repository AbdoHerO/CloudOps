<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A previous backup encryption key (D-23), kept so that the copies made with it stay readable
 * after a new recovery key replaced it, or one typed back to read older copies. The private half
 * is encrypted at rest (APP_KEY) and hidden from every array, JSON or view of the model; it goes
 * only to the agent, as a secret parameter, to read a copy that names this key.
 *
 * @property int $id
 * @property string $recipient
 * @property string $identity encrypted: that recovery key
 * @property string $origin replaced or imported
 * @property ?Carbon $made_at
 * @property ?Carbon $retired_at
 * @property ?int $copies
 * @property ?Carbon $copies_checked_at
 */
#[Fillable(['recipient', 'identity', 'origin', 'made_at', 'retired_at', 'copies', 'copies_checked_at'])]
#[Hidden(['identity'])]
class BackupKey extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['identity' => 'encrypted', 'made_at' => 'datetime', 'retired_at' => 'datetime', 'copies' => 'integer', 'copies_checked_at' => 'datetime'];
    }

    /** The end of the public half: enough to tell keys apart, safe to show. */
    public static function fingerprint(?string $recipient): string
    {
        return '…'.substr((string) $recipient, -8);
    }
}
