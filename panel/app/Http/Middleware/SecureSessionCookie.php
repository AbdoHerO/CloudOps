<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session cookie is Secure whenever the request came over HTTPS (the public site), so the
 * browser never sends it over plain HTTP. The loopback site (HTTP on 127.0.0.1) keeps working.
 * Runs before the session starts.
 */
final class SecureSessionCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isSecure()) {
            config(['session.secure' => true]);
        }

        /** @var Response */
        return $next($request);
    }
}
