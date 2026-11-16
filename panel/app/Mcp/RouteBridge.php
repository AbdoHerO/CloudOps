<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Http\Middleware\SecureSessionCookie;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\VerifyCloudflareAccess;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Runs one panel route for an MCP tool, as the token's account, so a tool does exactly what the
 * panel's button does: the same controller, validation, confirmations, jobs, activity entries and,
 * above all, the same authorization — the route's own middleware runs (auth, can:*, throttle:*,
 * AuthorizeWebsite with its account boundary, model binding).
 *
 * Only what belongs to a browser is left out: cookies, the session cookie, the CSRF token and the
 * Cloudflare Access check (the MCP endpoint authenticates the request with its token instead). A
 * private in-memory session takes the flashed messages, which become the tool's answer.
 */
final class RouteBridge
{
    /** Browser-only middleware, never run for a tool. */
    private const SKIPPED = [
        EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
        PreventRequestForgery::class, ValidateCsrfToken::class, VerifyCsrfToken::class,
        VerifyCloudflareAccess::class, SecureSessionCookie::class, SecurityHeaders::class,
    ];

    /** A downloaded file larger than this is described, not returned. */
    public const MAX_FILE_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly Router $router, private readonly Serializer $serializer) {}

    /**
     * @param  array<string, string|int>  $parameters  route parameters (slug, id...)
     * @param  array<string, mixed>  $input  request input (form fields, query)
     * @param  array<string, UploadedFile|list<UploadedFile>>  $files
     * @param  ?string  $content  the raw request body, for a route that reads it (an upload chunk)
     */
    public function call(User $user, string $routeName, array $parameters, array $input, array $files = [], ?string $content = null): Result
    {
        $route = $this->router->getRoutes()->getByName($routeName);
        if ($route === null) {
            return Result::failure(500, "No panel route named {$routeName}.");
        }
        $method = collect($route->methods())->first(fn (string $m): bool => $m !== 'HEAD') ?? 'GET';
        $uri = route($routeName, $parameters, false);

        $original = app('request');
        $request = Request::create($uri, $method, $input, [], $files, [
            'REMOTE_ADDR' => $original->ip() ?? '127.0.0.1',
            'HTTP_ACCEPT' => 'text/html',
            'HTTP_USER_AGENT' => 'CloudOps MCP',
            'HTTPS' => $original->isSecure() ? 'on' : 'off',
            'HTTP_HOST' => $original->getHttpHost(),
        ] + ($content !== null ? ['CONTENT_TYPE' => 'application/octet-stream'] : []), $content);
        /** @var Store $session */
        $session = app('session')->driver('array');
        $session->start();
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): User => $user);
        $redirector = app('redirect');
        $redirector->setSession($session);
        Auth::guard('web')->setUser($user);
        app()->instance('request', $request);

        try {
            $route = clone $route;
            $route->bind($request);
            $request->setRouteResolver(fn (): Route => $route);
            // The panel's global input clean-up (trimmed strings, "" as null) runs first, as for the browser.
            $middleware = [TrimStrings::class, ConvertEmptyStringsToNull::class, ...array_values(array_filter(
                $this->router->gatherRouteMiddleware($route),
                fn ($m): bool => ! is_string($m) || ! in_array(explode(':', $m, 2)[0], self::SKIPPED, true),
            ))];
            $response = (new Pipeline(app()))
                ->send($request)
                ->through($middleware)
                ->then(function (Request $r) use ($route): Response {
                    $result = $route->run();
                    // A page: its data is the answer, so it is not rendered to HTML at all.
                    if ($result instanceof ViewContract) {
                        $page = new \Illuminate\Http\Response('');
                        $page->original = $result;

                        return $page;
                    }

                    return $this->router->prepareResponse($r, $result);
                });

            return $this->answer($response, $session);
        } catch (ValidationException $e) {
            return Result::failure(422, 'The input was refused.', errors: $e->errors());
        } catch (AuthenticationException) {
            return Result::failure(401, 'Not signed in.');
        } catch (AuthorizationException $e) {
            return Result::failure(403, $e->getMessage() !== '' && $e->getMessage() !== 'This action is unauthorized.'
                ? $e->getMessage() : 'This account may not do that.');
        } catch (ModelNotFoundException) {
            return Result::failure(404, 'Not found (or outside this account).');
        } catch (HttpExceptionInterface $e) {
            $status = $e->getStatusCode();

            return Result::failure($status, $e->getMessage() !== '' ? $e->getMessage() : match ($status) {
                403 => 'This account may not do that.',
                404 => 'Not found (or outside this account).',
                429 => 'Too many attempts: wait a little and try again.',
                default => 'The panel refused the request (HTTP '.$status.').',
            });
        } catch (Throwable $e) {
            report($e);

            return Result::failure(500, 'The panel failed: '.$e->getMessage());
        } finally {
            app()->instance('request', $original);
            $redirector->setSession(app('session.store'));
        }
    }

    private function answer(Response $response, Store $session): Result
    {
        $flash = $this->flashed($session);
        $errors = $flash['errors'];
        unset($flash['errors']);
        $status = $response->getStatusCode();

        if ($response instanceof RedirectResponse) {
            $ok = $errors === [];

            return new Result($ok, $status, $flash['status'] ?? null, $errors,
                data: array_diff_key($flash, ['status' => true]), redirect: $this->path($response->getTargetUrl()));
        }
        if ($response instanceof JsonResponse) {
            return new Result($status < 400, $status, null, $errors, data: ['json' => $response->getData(true)]);
        }
        if ($response instanceof BinaryFileResponse) {
            return $this->file($response);
        }
        if ($response instanceof StreamedResponse) {
            ob_start();
            $response->sendContent();
            $content = (string) ob_get_clean();

            return $this->content($response, $content);
        }
        $original = $response instanceof \Illuminate\Http\Response ? $response->getOriginalContent() : null;
        if ($original instanceof View || $original instanceof ViewContract) {
            return new Result($status < 400, $status, $flash['status'] ?? null, $errors,
                data: ['page' => $original->name(), 'view' => $this->serializer->value($original->getData())]);
        }

        return $this->content($response, (string) $response->getContent());
    }

    private function file(BinaryFileResponse $response): Result
    {
        $file = $response->getFile();
        $size = $file->getSize();
        $name = $this->filename($response) ?? $file->getFilename();
        if ($size > self::MAX_FILE_BYTES) {
            return new Result(true, 200, "The file {$name} is {$size} bytes: too large to return here (limit ".self::MAX_FILE_BYTES.' bytes).',
                [], data: ['file' => ['name' => $name, 'size_bytes' => $size, 'returned' => false]]);
        }

        return $this->content($response, (string) file_get_contents($file->getPathname()), $name);
    }

    private function content(Response $response, string $content, ?string $name = null): Result
    {
        $type = (string) $response->headers->get('Content-Type', 'application/octet-stream');
        $name ??= $this->filename($response);
        $text = mb_check_encoding($content, 'UTF-8') && ! str_contains($content, "\0");
        if (strlen($content) > self::MAX_FILE_BYTES) {
            return new Result(true, $response->getStatusCode(), 'The answer is too large to return here.', [],
                data: ['file' => ['name' => $name, 'size_bytes' => strlen($content), 'returned' => false]]);
        }

        return new Result($response->getStatusCode() < 400, $response->getStatusCode(), null, [], data: ['file' => array_filter([
            'name' => $name, 'content_type' => $type, 'size_bytes' => strlen($content),
            'encoding' => $text ? 'utf-8' : 'base64', 'content' => $text ? $content : base64_encode($content),
        ], fn ($v): bool => $v !== null)]);
    }

    /**
     * Everything the route flashed: its message ("status"), its errors and any other value.
     *
     * @return array<string, mixed>
     */
    private function flashed(Store $session): array
    {
        $out = ['errors' => []];
        /** @var list<string> $keys */
        $keys = $session->get('_flash.new', []);
        foreach ($keys as $key) {
            if ($key === '_old_input') {
                continue;
            }
            $value = $session->get($key);
            if ($key === 'errors') {
                $bag = $value instanceof ViewErrorBag ? $value->getBag('default') : ($value instanceof MessageBag ? $value : null);
                $out['errors'] = $bag?->toArray() ?? [];

                continue;
            }
            $out[$key] = $this->serializer->value($value);
        }

        return $out;
    }

    private function filename(Response $response): ?string
    {
        $disposition = (string) $response->headers->get('Content-Disposition', '');

        return preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $disposition, $m) === 1 ? rawurldecode($m[1]) : null;
    }

    private function path(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? $path.(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '') : $url;
    }
}
