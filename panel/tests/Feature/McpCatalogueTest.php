<?php

use App\Mcp\ApiDocument;
use App\Mcp\Tools;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/*
 * The MCP catalogue covers the panel: every named route an account can use is a tool, every tool
 * is a real route, and the schemas say what the tools need. A new route without a tool fails here.
 */

/** Routes that are not tools: signing in, the owner setup, invitations, signing out, MCP settings. */
const MCP_EXCLUDED = ['setup', 'setup.store', 'setup.two-factor', 'setup.two-factor.confirm', 'setup.done', 'login', 'login.two-factor',
    'invitation.accept', 'invitation.store', 'invitation.two-factor', 'invitation.two-factor.confirm', 'logout',
    // the video guide is for people; an agent reads cloudops_guide instead
    'guide.show', 'guide.video', 'guide.captions', 'guide.poster'];

function mcpTools(): array
{
    return app(Tools::class)->catalogue();
}

it('has a tool for every panel route an account can use', function () {
    $named = collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $r): bool => $r->getName() !== null && in_array('web', $r->gatherMiddleware(), true))
        ->map(fn (Route $r): string => (string) $r->getName())
        ->reject(fn (string $n): bool => in_array($n, MCP_EXCLUDED, true) || str_starts_with($n, 'mcp.'))
        ->values();
    $covered = collect(mcpTools())->pluck('route');

    expect($named->diff($covered)->values()->all())->toBe([])
        ->and($covered->duplicates()->values()->all())->toBe([]);
});

it('points every tool at an existing route, with a consistent schema', function () {
    foreach (mcpTools() as $name => $tool) {
        $route = Router::getRoutes()->getByName($tool['route']);
        expect($route)->not->toBeNull("{$name}: route {$tool['route']}")
            ->and($name)->toMatch('/^[a-z][a-z0-9_]{2,63}$/')
            ->and(strlen($tool['description']))->toBeGreaterThan(20)
            ->and($tool['read'])->toBe(in_array('GET', $route->methods(), true), "{$name}: read must mean GET");
        // Route parameters are the route's own, all required.
        expect(array_keys($tool['params']))->toEqualCanonicalizing($route->parameterNames(), "{$name}: params");
        foreach (array_keys($tool['params']) as $p) {
            expect($tool['required'])->toContain($p);
        }
        foreach ($tool['required'] as $key) {
            expect(array_key_exists($key, $tool['params'] + $tool['input']))->toBeTrue("{$name}: required {$key} is not a property");
        }
        foreach (array_keys($tool['files'] ?? []) as $file) {
            expect($tool['input'])->toHaveKey($file);
        }
        expect(array_intersect_key($tool['params'], $tool['input']))->toBe([], "{$name}: a name is both a parameter and an input");
    }
    expect(array_intersect_key(mcpTools(), Tools::own()))->toBe([]);
});

it('marks the routes reserved to administrators', function () {
    foreach (mcpTools() as $name => $tool) {
        $route = Router::getRoutes()->getByName($tool['route']);
        $adminRoute = in_array('can:admin', $route->gatherMiddleware(), true);
        if ($adminRoute) {
            expect($tool['admin'])->toBeTrue("{$name} is behind can:admin");
        }
    }
});

it('keeps docs/MCP-API.md in step with the tools', function () {
    $doc = base_path('../docs/MCP-API.md');
    expect(is_file($doc))->toBeTrue('docs/MCP-API.md is missing: php artisan cloudops:mcp:docs');
    expect(file_get_contents($doc))->toBe(app(ApiDocument::class)->render(), 'docs/MCP-API.md is out of date: php artisan cloudops:mcp:docs');
});
