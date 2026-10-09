<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Verifies the Cf-Access-Jwt-Assertion header Cloudflare Access adds to every request it lets
 * through (RS256, signed with the team's keys from https://<team>/cdn-cgi/access/certs). Checked
 * by the panel itself, so a request that reaches the origin without passing Access is refused.
 */
class AccessJwt
{
    private const LEEWAY = 30;

    public function valid(string $jwt, string $team, string $aud): bool
    {
        return $this->claims($jwt, $team, $aud) !== null;
    }

    /**
     * The token's claims when it is valid for this team and application, null otherwise.
     *
     * @return ?array<string, mixed>
     */
    public function claims(string $jwt, string $team, string $aud): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        [$h, $p, $s] = $parts;
        $header = json_decode(self::b64($h), true);
        $payload = json_decode(self::b64($p), true);
        if (! is_array($header) || ! is_array($payload) || ($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)) {
            return null;
        }
        $key = $this->key($team, $header['kid']);
        if ($key === null || openssl_verify("{$h}.{$p}", self::b64($s), $key, OPENSSL_ALGO_SHA256) !== 1) {
            return null;
        }
        $now = time();
        $audiences = is_array($payload['aud'] ?? null) ? $payload['aud'] : [$payload['aud'] ?? null];
        // An application token (type "app"), not one of the other tokens the team signs, such as
        // the "meta" token of the login redirect.
        $ok = in_array($aud, $audiences, true)
            && (! isset($payload['type']) || $payload['type'] === 'app')
            && ($payload['iss'] ?? null) === 'https://'.$team
            && is_int($payload['exp'] ?? null) && $payload['exp'] > $now - self::LEEWAY
            && (! isset($payload['nbf']) || (is_int($payload['nbf']) && $payload['nbf'] <= $now + self::LEEWAY));

        /** @var array<string, mixed> $payload */
        return $ok ? $payload : null;
    }

    /**
     * The team's public certificate with this key id; the list is cached for an hour and fetched
     * again once for an unknown key id (key rotation).
     */
    private function key(string $team, string $kid): ?string
    {
        foreach ([false, true] as $refresh) {
            $certs = $this->certs($team, $refresh);
            if (isset($certs[$kid])) {
                return $certs[$kid];
            }
        }

        return null;
    }

    /**
     * @return array<string, string> kid => PEM certificate
     */
    private function certs(string $team, bool $refresh): array
    {
        $cacheKey = 'cloudops.access.certs.'.$team;
        if ($refresh) {
            Cache::forget($cacheKey);
        }

        /** @var array<string, string> */
        return Cache::remember($cacheKey, 3600, function () use ($team): array {
            try {
                $body = Http::timeout(10)->get("https://{$team}/cdn-cgi/access/certs")->throw()->json();
            } catch (Throwable) {
                return [];
            }
            $out = [];
            foreach ((array) ($body['public_certs'] ?? []) as $c) {
                if (is_array($c) && is_string($c['kid'] ?? null) && is_string($c['cert'] ?? null)) {
                    $out[$c['kid']] = $c['cert'];
                }
            }

            return $out;
        });
    }

    private static function b64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }
}
