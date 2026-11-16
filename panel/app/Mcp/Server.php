<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\McpToken;

/**
 * The MCP protocol (JSON-RPC 2.0, Streamable HTTP, stateless): initialize, ping, tools/list and
 * tools/call. Every tool is in Tools; this class only speaks the protocol.
 */
final class Server
{
    /** Versions this server speaks, newest first; the client's is used when listed. */
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const NAME = 'cloudops';

    public function __construct(private readonly Tools $tools) {}

    /**
     * One JSON-RPC message in; the response, or null for a notification.
     *
     * @param  array<mixed>  $message
     * @return ?array<string, mixed>
     */
    public function handle(array $message, McpToken $token): ?array
    {
        $id = $message['id'] ?? null;
        $isRequest = array_key_exists('id', $message);
        if (($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return $isRequest ? $this->error($id, -32600, 'Invalid request: a JSON-RPC 2.0 message with a method is expected.') : null;
        }
        if (! $isRequest) {
            return null; // notifications/initialized, notifications/cancelled...: nothing to answer
        }
        if ($id !== null && ! is_string($id) && ! is_int($id)) {
            return $this->error(null, -32600, 'Invalid request: the id must be a string or a number.');
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($message['method']) {
            'initialize' => $this->result($id, $this->initialize($params)),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->result($id, ['tools' => $this->tools->definitions($token)]),
            'tools/call' => $this->call($id, $params, $token),
            'prompts/list' => $this->result($id, ['prompts' => []]),
            'resources/list' => $this->result($id, ['resources' => []]),
            'resources/templates/list' => $this->result($id, ['resourceTemplates' => []]),
            default => $this->error($id, -32601, "Method not found: {$message['method']}"),
        };
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $asked = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : self::VERSIONS[0];

        return [
            'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => self::NAME, 'title' => 'CloudOps', 'version' => (string) config('cloudops.version', '1')],
            'instructions' => Handoff::instructions(),
        ];
    }

    /**
     * @param  array<mixed>  $params
     * @return array<string, mixed>
     */
    private function call(string|int|null $id, array $params, McpToken $token): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];
        if (! is_string($name) || ! is_array($arguments)) {
            return $this->error($id, -32602, 'Invalid params: tools/call needs a tool name and an arguments object.');
        }
        if (! $this->tools->exists($name)) {
            return $this->error($id, -32602, "Unknown tool: {$name}. Call tools/list for the available tools.");
        }
        $result = $this->tools->call($name, $arguments, $token);
        $payload = $result->toArray();

        return $this->result($id, [
            'content' => [['type' => 'text', 'text' => (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)]],
            'structuredContent' => $payload,
            'isError' => ! $result->ok,
        ]);
    }

    /**
     * @param  array<mixed>|object  $result
     * @return array<string, mixed>
     */
    private function result(string|int|null $id, array|object $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @return array<string, mixed>
     */
    public function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
