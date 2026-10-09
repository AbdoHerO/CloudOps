<?php

declare(strict_types=1);

namespace App\Support;

/**
 * How a status reads in the panel: a tone for its badge and a plain-language label.
 */
final class Status
{
    private const MAP = [
        // deployments and jobs
        'successful' => ['ok', 'Successful'],
        'failed' => ['bad', 'Failed'],
        'rolled_back' => ['warn', 'Rolled back'],
        'pending' => ['info', 'Queued'],
        'queued' => ['info', 'Queued'],
        'running' => ['brand', 'Running'],
        'cancelled' => ['plain', 'Cancelled'],
        // applications
        'deployed' => ['ok', 'Online'],
        'created' => ['warn', 'Not published yet'],
        'healthy' => ['ok', 'Healthy'],
        'unhealthy' => ['bad', 'Unhealthy'],
        // certificates and domains
        'valid' => ['ok', 'Valid'],
        'renewal_due' => ['warn', 'Renewal due'],
        'expired' => ['bad', 'Expired'],
        'https' => ['ok', 'HTTPS'],
        'http' => ['plain', 'HTTP only'],
        'active' => ['ok', 'Active'],
        'inactive' => ['plain', 'Stopped'],
        'ok' => ['ok', 'OK'],
        'warn' => ['warn', 'Warning'],
        'missing' => ['bad', 'Missing'],
    ];

    public static function tone(string $status): string
    {
        return self::MAP[$status][0] ?? 'plain';
    }

    public static function label(string $status): string
    {
        return self::MAP[$status][1] ?? ucfirst(str_replace('_', ' ', $status));
    }
}
