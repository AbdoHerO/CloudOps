<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The off-server backup storage (D-23): the owner's Cloudflare R2 bucket. One row. The access key
 * id, the secret and the recovery key are encrypted at rest (APP_KEY, in the panel's private
 * .env) and hidden from every array, JSON or view of the model; they go only to the agent, as
 * secret parameters, when it uploads or reads a backup.
 *
 * @property int $id
 * @property string $provider
 * @property ?string $account_id
 * @property ?string $endpoint
 * @property ?string $bucket
 * @property string $region
 * @property ?string $prefix
 * @property ?string $access_key_id encrypted
 * @property ?string $access_key_hint
 * @property ?string $secret_access_key encrypted
 * @property bool $enabled
 * @property ?Carbon $connected_at
 * @property ?Carbon $last_test_at
 * @property ?bool $last_test_ok
 * @property ?string $last_test_message
 * @property ?Carbon $last_upload_at
 * @property ?string $last_error
 * @property int $retention
 * @property ?string $recipient
 * @property ?string $identity encrypted: the recovery key
 * @property ?Carbon $key_created_at
 * @property ?Carbon $key_confirmed_at
 * @property ?string $pending_recipient a new recovery key, not active yet
 * @property ?string $pending_identity encrypted
 * @property ?Carbon $pending_created_at
 * @property ?int $current_key_copies copies in R2 made with the current key, at the last count
 * @property ?int $unknown_key_copies copies made with a key CloudOps does not have
 * @property ?int $usage_bytes
 * @property ?int $usage_objects
 * @property ?Carbon $usage_checked_at
 * @property ?string $ops_month
 * @property int $class_a_ops
 * @property int $class_b_ops
 * @property string $warn_storage_gb
 * @property int $warn_class_a
 * @property int $warn_class_b
 */
#[Fillable(['provider', 'account_id', 'endpoint', 'bucket', 'region', 'prefix', 'access_key_id', 'access_key_hint', 'secret_access_key', 'enabled',
    'connected_at', 'last_test_at', 'last_test_ok', 'last_test_message', 'last_upload_at', 'last_error', 'retention', 'recipient', 'identity',
    'key_created_at', 'key_confirmed_at', 'usage_bytes', 'usage_objects', 'usage_checked_at', 'ops_month', 'class_a_ops', 'class_b_ops',
    'warn_storage_gb', 'warn_class_a', 'warn_class_b'])]
#[Hidden(['access_key_id', 'secret_access_key', 'identity', 'pending_identity'])]
class BackupStorage extends Model
{
    protected $table = 'backup_storage';

    /** Cloudflare R2's free allowance per month, as Cloudflare publishes it (not billing data). */
    public const FREE_STORAGE_GB = 10;

    public const FREE_CLASS_A = 1_000_000;

    public const FREE_CLASS_B = 10_000_000;

    /** The states, as the panel names them, with their badge tone. */
    public const STATES = [
        'not_configured' => ['Not configured', 'plain'], 'configured' => ['Configured, not tested', 'info'],
        'connected' => ['Connected', 'brand'], 'operational' => ['Operational', 'ok'], 'error' => ['Needs attention', 'bad'],
        'disabled' => ['Disabled', 'warn'],
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_key_id' => 'encrypted', 'secret_access_key' => 'encrypted', 'identity' => 'encrypted', 'pending_identity' => 'encrypted', 'enabled' => 'boolean',
            'last_test_ok' => 'boolean', 'connected_at' => 'datetime', 'last_test_at' => 'datetime', 'last_upload_at' => 'datetime',
            'key_created_at' => 'datetime', 'key_confirmed_at' => 'datetime', 'pending_created_at' => 'datetime', 'usage_checked_at' => 'datetime', 'retention' => 'integer',
            'current_key_copies' => 'integer', 'unknown_key_copies' => 'integer',
            'usage_bytes' => 'integer', 'usage_objects' => 'integer', 'class_a_ops' => 'integer', 'class_b_ops' => 'integer',
            'warn_class_a' => 'integer', 'warn_class_b' => 'integer',
        ];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? new self(['provider' => 'r2', 'region' => 'auto', 'retention' => 14]);
    }

    public function isConfigured(): bool
    {
        return ($this->endpoint ?? '') !== '' && ($this->bucket ?? '') !== '' && ($this->prefix ?? '') !== ''
            && ($this->access_key_id ?? '') !== '' && ($this->secret_access_key ?? '') !== '';
    }

    public function hasKey(): bool
    {
        return ($this->recipient ?? '') !== '' && ($this->identity ?? '') !== '';
    }

    /** A new recovery key was made and waits for the owner's confirmation. */
    public function hasPendingKey(): bool
    {
        return ($this->pending_recipient ?? '') !== '' && ($this->pending_identity ?? '') !== '';
    }

    /**
     * The recovery key that opens a copy encrypted to $recipient: the current key or a kept
     * previous one. A copy whose metadata names no key was made with the current key (before
     * copies said so). Null when CloudOps does not have that key.
     */
    public function identityFor(?string $recipient): ?string
    {
        if (($recipient ?? '') === '' || $recipient === $this->recipient) {
            return $this->hasKey() ? (string) $this->identity : null;
        }
        $kept = BackupKey::query()->where('recipient', $recipient)->first();

        return $kept?->identity;
    }

    /**
     * Which key opens a copy, in plain words.
     *
     * @return array{0: string, 1: string} label and badge tone
     */
    public function keyLabel(?string $recipient): array
    {
        if (($recipient ?? '') === '' || $recipient === $this->recipient) {
            return ['Current key', 'plain'];
        }
        $kept = BackupKey::query()->where('recipient', $recipient)->first();
        if ($kept !== null) {
            return [$kept->origin === 'replaced' ? 'Previous key '.BackupKey::fingerprint($recipient) : 'Older key '.BackupKey::fingerprint($recipient), 'info'];
        }

        return ['Unknown key '.BackupKey::fingerprint($recipient), 'bad'];
    }

    /**
     * Uploads happen only when everything is in place: settings that passed a real test, the
     * backup key, its recovery copy confirmed by the owner, and the switch on.
     */
    public function canUpload(): bool
    {
        return $this->exists && $this->enabled && $this->isConfigured() && $this->connected_at !== null && $this->hasKey() && $this->key_confirmed_at !== null;
    }

    public function state(): string
    {
        return match (true) {
            ! $this->isConfigured() => 'not_configured',
            ! $this->enabled => 'disabled',
            $this->last_test_ok === false || $this->last_error !== null => 'error',
            $this->connected_at !== null && $this->last_upload_at !== null && $this->last_upload_at->gte($this->connected_at) => 'operational',
            $this->connected_at !== null => 'connected',
            default => 'configured',
        };
    }

    /**
     * What the agent needs for one call: the storage, with the secret (never anything else).
     *
     * @return array{endpoint: string, bucket: string, region: string, prefix: string, access_key_id: string, secret_access_key: string}
     */
    public function params(): array
    {
        return ['endpoint' => (string) $this->endpoint, 'bucket' => (string) $this->bucket, 'region' => $this->region,
            'prefix' => (string) $this->prefix, 'access_key_id' => (string) $this->access_key_id, 'secret_access_key' => (string) $this->secret_access_key];
    }

    /**
     * Counts estimated requests of this month (R2's classes: A for writes and listings, B for
     * reads). Estimates of CloudOps' own requests, not Cloudflare's billing.
     */
    public function countRequests(int $classA, int $classB): void
    {
        if (! $this->exists) {
            return;
        }
        $month = now()->format('Y-m');
        if ($this->ops_month !== $month) {
            $this->forceFill(['ops_month' => $month, 'class_a_ops' => 0, 'class_b_ops' => 0]);
        }
        $this->forceFill(['class_a_ops' => $this->class_a_ops + $classA, 'class_b_ops' => $this->class_b_ops + $classB])->save();
    }

    /**
     * What is close to its threshold, in plain words.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $out = [];
        if ($this->usage_bytes !== null && $this->usage_bytes > (float) $this->warn_storage_gb * 1e9) {
            $out[] = sprintf('The backups use %.2f GB in R2, above your warning level of %s GB (the free allowance is %d GB-month).',
                $this->usage_bytes / 1e9, $this->warn_storage_gb, self::FREE_STORAGE_GB);
        }
        if ($this->ops_month === now()->format('Y-m') && $this->class_a_ops > $this->warn_class_a) {
            $out[] = sprintf('CloudOps made about %s write and list requests this month, above your warning level (the free allowance is %s).',
                number_format($this->class_a_ops), number_format(self::FREE_CLASS_A));
        }
        if ($this->ops_month === now()->format('Y-m') && $this->class_b_ops > $this->warn_class_b) {
            $out[] = sprintf('CloudOps made about %s read requests this month, above your warning level (the free allowance is %s).',
                number_format($this->class_b_ops), number_format(self::FREE_CLASS_B));
        }

        return $out;
    }
}
