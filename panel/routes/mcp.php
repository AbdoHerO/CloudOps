<?php

use App\Http\Controllers\McpEndpointController;
use Illuminate\Support\Facades\Route;

/*
 * The MCP endpoint for AI agents (Settings → MCP access, App\Mcp). Outside the web group: no
 * session, no cookie, no CSRF token; the Bearer token is the authentication and the request acts
 * as the token's account. Rate-limited per token (throttle:mcp).
 */
Route::match(['GET', 'POST', 'DELETE'], '/mcp', McpEndpointController::class)->name('mcp.endpoint');
