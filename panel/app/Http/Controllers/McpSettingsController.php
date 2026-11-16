<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mcp\Handoff;
use App\Mcp\Tools;
use App\Models\AuditEvent;
use App\Models\McpToken;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Settings → MCP access (administrators): tokens that let an AI agent use the panel through MCP,
 * as the administrator who made them. A token is shown once, inside the prompt to give the agent;
 * the panel keeps its SHA-256 only. Revoking stops it at once.
 */
final class McpSettingsController
{
    public function index(Tools $tools): View
    {
        return view('settings.mcp', [
            'tokens' => McpToken::query()->with('user')->latest('id')->get(),
            'endpoint' => Handoff::endpoint(),
            'behindAccess' => Handoff::behindAccess(),
            'toolCount' => $tools->count(),
            'readCount' => $tools->count(readOnly: true),
            'template' => Handoff::prompt('cop_mcp_… (the token shown once when it is made)', McpToken::FULL),
        ]);
    }

    public function store(Request $request): Response
    {
        /** @var array{name: string, scope: string, days?: ?string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'scope' => ['required', 'in:'.implode(',', array_keys(McpToken::SCOPES))],
            'days' => ['nullable', 'integer', 'in:0,7,30,90,365'],
        ]);
        $days = (int) ($data['days'] ?? 0);
        $plain = McpToken::newToken();
        $token = McpToken::query()->create([
            'user_id' => Access::user()->id, 'name' => $data['name'], 'token_hash' => McpToken::hash($plain),
            'prefix' => substr($plain, 0, strlen(McpToken::MARKER) + 4), 'scope' => $data['scope'],
            'expires_at' => $days > 0 ? now()->addDays($days) : null,
        ]);
        AuditEvent::record('user:'.Access::user()->id, 'mcp.token.create', $token->scope);
        Activity::log('mcp.token', "Created the MCP token \"{$token->name}\" (".strtolower(McpToken::SCOPES[$token->scope])
            .($token->expires_at ? ", until {$token->expires_at->toDateString()}" : ', no expiry').')');

        // Shown once, on a page the browser does not keep: the prompt carries the token.
        return response()->view('settings.mcp-token', [
            'token' => $token, 'plain' => $plain,
            'prompt' => Handoff::prompt($plain, $token->scope),
            'endpoint' => Handoff::endpoint(),
            'behindAccess' => Handoff::behindAccess(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function destroy(McpToken $mcpToken): RedirectResponse
    {
        if ($mcpToken->revoked_at === null) {
            $mcpToken->forceFill(['revoked_at' => now()])->save();
            AuditEvent::record('user:'.Access::user()->id, 'mcp.token.revoke', 'ok');
            Activity::log('mcp.token', "Revoked the MCP token \"{$mcpToken->name}\"");
        }

        return redirect()->route('mcp.index')->with('status', "The token \"{$mcpToken->name}\" is revoked: it stopped working at once.");
    }
}
