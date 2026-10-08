<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\AccessJwt;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Once Cloudflare Access protects the panel hostname (Phase 8, D-26), every panel page needs a
 * valid Access token as well as the panel's own sign-in. The loopback site (127.0.0.1:8090, used
 * from the server or an SSH tunnel) sets CLOUDOPS_LOOPBACK in its FastCGI parameters, which no
 * client can set, and is not behind Access. Webhooks are outside the web group.
 */
final class VerifyCloudflareAccess
{
    public function __construct(private readonly AccessJwt $jwt) {}

    public function handle(Request $request, Closure $next): Response
    {
        $team = (string) config('cloudops.access.team_domain');
        $aud = (string) config('cloudops.access.aud');
        if ($team === '' || $aud === '' || $request->server('CLOUDOPS_LOOPBACK') === '1') {
            /** @var Response */
            return $next($request);
        }
        $token = (string) $request->header('Cf-Access-Jwt-Assertion', '');
        if ($token === '' || ! $this->jwt->valid($token, $team, $aud)) {
            abort(403, 'This panel is reached through Cloudflare Access.');
        }

        /** @var Response */
        return $next($request);
    }
}
