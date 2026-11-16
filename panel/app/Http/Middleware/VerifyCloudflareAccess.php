<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\AccessJwt;
use App\Auth\PanelAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public panel site (panel.<domain>) is reached only through Cloudflare Access: every request
 * must carry a valid Access token for this application, checked here, so a request that reaches
 * the server without passing Access is refused. The verified email is kept on the request
 * (attribute access_email) for the owner setup.
 *
 * Which site a request came through is set by Nginx in the FastCGI parameters, which no client
 * can set: CLOUDOPS_PUBLIC on the public site (Access required; refused outright while Access is
 * not configured, so the panel is never public unprotected), CLOUDOPS_LOOPBACK on the loopback
 * site 127.0.0.1:8090 (not behind Access). Webhooks are outside the web group.
 */
final class VerifyCloudflareAccess
{
    public const EMAIL = 'access_email';

    public function __construct(private readonly AccessJwt $jwt) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->server('CLOUDOPS_LOOPBACK') === '1') {
            /** @var Response */
            return $next($request);
        }
        // No Cloudflare Access by choice (CLOUDOPS_ACCESS_MODE=direct): the panel's own sign-in
        // (password + authenticator) is the gate, and Nginx admits only Cloudflare's addresses.
        if (PanelAccess::direct()) {
            /** @var Response */
            return $next($request);
        }
        $team = (string) config('cloudops.access.team_domain');
        $aud = (string) config('cloudops.access.aud');
        $public = $request->server('CLOUDOPS_PUBLIC') === '1';
        if ($team === '' || $aud === '') {
            if ($public) {
                abort(403, 'The panel is not open yet: Cloudflare Access is not configured.');
            }

            /** @var Response */
            return $next($request); // neither site: development and tests only
        }
        $claims = $this->jwt->claims((string) $request->header('Cf-Access-Jwt-Assertion', ''), $team, $aud);
        if ($claims === null) {
            abort(403, 'This panel is reached through Cloudflare Access.');
        }
        $email = $claims['email'] ?? null;
        if (is_string($email) && $email !== '') {
            $request->attributes->set(self::EMAIL, mb_strtolower($email));
        }

        /** @var Response */
        return $next($request);
    }
}
