<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Mcp\Server;
use App\Models\AuditEvent;
use App\Models\McpToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * POST /mcp: the MCP endpoint (Streamable HTTP transport, JSON responses, no server-sent events,
 * stateless). Outside the web group: no session, cookie or CSRF token; the Bearer token made in
 * Settings → MCP access is the authentication, and the request then acts as that token's account.
 */
final class McpEndpointController
{
    public function __invoke(Request $request, Server $server): Response|JsonResponse
    {
        if ($request->isMethod('GET') || $request->isMethod('DELETE')) {
            // No server-to-client stream and no session to end: every answer comes with its request.
            return response('', 405, ['Allow' => 'POST']);
        }
        // A browser page on another site must not drive the panel with a token it found.
        $origin = $request->headers->get('Origin');
        if ($origin !== null && parse_url($origin, PHP_URL_HOST) !== $request->getHost()) {
            return response()->json(['error' => 'Requests from a web page on another site are refused.'], 403);
        }

        $token = McpToken::findActive($this->bearer($request));
        if ($token === null) {
            AuditEvent::record('mcp', 'mcp.request', 'invalid_token');

            return response()->json(['error' => 'A valid CloudOps MCP token is required (Authorization: Bearer cop_mcp_…).'], 401)
                ->header('WWW-Authenticate', 'Bearer realm="CloudOps MCP"');
        }

        $message = json_decode($request->getContent(), true);
        if (! is_array($message) || array_is_list($message)) {
            // JSON-RPC batches are not part of MCP since 2025-06-18.
            return response()->json($server->error(null, -32700, 'Parse error: send one JSON-RPC message per request.'), 400);
        }

        Auth::guard('web')->setUser($token->user);
        $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip(), 'calls' => $token->calls + 1])->save();

        $answer = $server->handle($message, $token);
        if ($answer === null) {
            return response('', 202);
        }

        return response()->json($answer, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private function bearer(Request $request): string
    {
        $header = (string) $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
    }
}
