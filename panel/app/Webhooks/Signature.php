<?php

declare(strict_types=1);

namespace App\Webhooks;

/**
 * Provider signature checks, in constant time. GitHub signs the raw body with HMAC-SHA256
 * (X-Hub-Signature-256: sha256=<hex>); GitLab sends the shared secret (X-Gitlab-Token).
 */
final class Signature
{
    public static function github(string $header, string $body, string $secret): bool
    {
        if ($secret === '' || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $header);
    }

    public static function gitlab(string $token, string $secret): bool
    {
        return $secret !== '' && $token !== '' && hash_equals($secret, $token);
    }
}
