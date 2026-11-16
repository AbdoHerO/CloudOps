<?php

use App\Http\Middleware\AuthorizeWebsite;
use App\Http\Middleware\SecureSessionCookie;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyCloudflareAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Webhooks are outside the web group: no session, no cookies, no CSRF token; the
        // provider signature is the authentication.
        then: function (): void {
            Route::middleware('throttle:webhooks')->group(__DIR__.'/../routes/webhooks.php');
            // The MCP endpoint for AI agents: outside the web group too; its Bearer token is the authentication.
            Route::middleware('throttle:mcp')->group(__DIR__.'/../routes/mcp.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [VerifyCloudflareAccess::class, SecureSessionCookie::class], append: [SecurityHeaders::class, AuthorizeWebsite::class]);
        // The account boundary needs the signed-in user and the bound website: after both.
        $middleware->appendToPriorityList(SubstituteBindings::class, AuthorizeWebsite::class);
        $middleware->redirectGuestsTo(fn (): string => route('login'));
        $middleware->redirectUsersTo(fn (): string => route('dashboard'));
        // File contents (the File Manager's editor, the .env editor) are saved byte for byte.
        $middleware->trimStrings(except: ['content']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Never put a secret back into the session after a refused form (a Cloudflare token).
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'token', 'access_key_id', 'secret_access_key', 'identity']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'hooks/*') || $request->expectsJson(),
        );
    })->create();
