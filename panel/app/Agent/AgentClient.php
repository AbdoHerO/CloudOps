<?php

declare(strict_types=1);

namespace App\Agent;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentProtocolError;
use App\Agent\Exceptions\AgentTimeout;
use App\Agent\Exceptions\AgentUnavailable;
use InvalidArgumentException;
use JsonException;

/**
 * Client for the CloudOps agent's Unix socket (contracts/schemas/envelope.schema.json).
 *
 * One request per connection: one JSON line out, one JSON line back. The panel never runs a
 * privileged command itself; every privileged action is a typed agent operation.
 */
final class AgentClient
{
    private const OPERATION_PATTERN = '/^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*){1,3}$/';

    private const MAX_RESPONSE_BYTES = 16 * 1024 * 1024;

    public function __construct(
        private readonly string $socketPath,
        private readonly float $connectTimeout = 5.0,
        private readonly int $timeoutSeconds = 1830,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (string) config('cloudops.agent.socket'),
            (float) config('cloudops.agent.connect_timeout'),
            (int) config('cloudops.agent.timeout'),
        );
    }

    /**
     * Build a protocol request. Parameters are always sent as a JSON object.
     *
     * @param  array<string, mixed>  $params
     * @return array{v: int, id: string, op: string, params: object}
     */
    public static function buildRequest(string $operation, array $params = []): array
    {
        if (preg_match(self::OPERATION_PATTERN, $operation) !== 1) {
            throw new InvalidArgumentException('Malformed operation name.');
        }

        return [
            'v' => 1,
            'id' => 'panel-'.bin2hex(random_bytes(8)),
            'op' => $operation,
            'params' => (object) $params,
        ];
    }

    /**
     * Run an operation and return its result.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws AgentError when the agent refuses or the operation fails
     * @throws AgentUnavailable when the socket cannot be reached
     * @throws AgentTimeout when no answer arrives in time
     * @throws AgentProtocolError when the answer is not a valid response
     */
    public function call(string $operation, array $params = []): array
    {
        $request = self::buildRequest($operation, $params);
        $response = $this->exchange($request);

        if ($response['ok'] === true) {
            return $response['result'];
        }

        $error = $response['error'];

        throw new AgentError($error['code'], $error['message'], $error['details'] ?? []);
    }

    /**
     * @param  array{v: int, id: string, op: string, params: object}  $request
     * @return array{ok: bool, result: array<string, mixed>, error: array{code: string, message: string, details?: array<string, mixed>}}
     */
    private function exchange(array $request): array
    {
        $errno = 0;
        $errstr = '';
        // Socket I/O failures are reported through the exceptions below, never as PHP warnings.
        set_error_handler(static fn (): bool => true);
        try {
            $stream = stream_socket_client('unix://'.$this->socketPath, $errno, $errstr, $this->connectTimeout);
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            throw new AgentUnavailable("The CloudOps agent is not reachable (error {$errno}).");
        }

        set_error_handler(static fn (): bool => true);
        try {
            stream_set_timeout($stream, $this->timeoutSeconds);
            try {
                $payload = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            } catch (JsonException) {
                throw new InvalidArgumentException('Parameters cannot be encoded as JSON.');
            }
            $this->writeAll($stream, $payload);
            $line = fgets($stream, self::MAX_RESPONSE_BYTES);
            $timedOut = stream_get_meta_data($stream)['timed_out'];
        } finally {
            fclose($stream);
            restore_error_handler();
        }

        if ($line === false) {
            if ($timedOut) {
                throw new AgentTimeout('The CloudOps agent did not answer in time.');
            }
            throw new AgentProtocolError('The CloudOps agent closed the connection without an answer.');
        }

        return $this->decode($line, $request['id']);
    }

    /**
     * @param  resource  $stream
     */
    private function writeAll($stream, string $payload): void
    {
        $offset = 0;
        $length = strlen($payload);
        while ($offset < $length) {
            $written = fwrite($stream, substr($payload, $offset));
            if ($written === false || $written === 0) {
                throw new AgentUnavailable('The request could not be sent to the CloudOps agent.');
            }
            $offset += $written;
        }
    }

    /**
     * @return array{ok: bool, result: array<string, mixed>, error: array{code: string, message: string, details?: array<string, mixed>}}
     */
    private function decode(string $line, string $requestId): array
    {
        try {
            $decoded = json_decode($line, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new AgentProtocolError('The CloudOps agent answered with invalid JSON.');
        }

        if (! is_array($decoded) || ($decoded['v'] ?? null) !== 1 || ! is_bool($decoded['ok'] ?? null)) {
            throw new AgentProtocolError('The CloudOps agent answered with an invalid envelope.');
        }
        $id = $decoded['id'] ?? null;
        if ($id !== $requestId && $id !== '-') {
            throw new AgentProtocolError('The CloudOps agent answered a different request.');
        }
        if ($decoded['ok']) {
            if (! is_array($decoded['result'] ?? null)) {
                throw new AgentProtocolError('The CloudOps agent answered without a result.');
            }

            return ['ok' => true, 'result' => $decoded['result'], 'error' => ['code' => '', 'message' => '']];
        }
        $error = $decoded['error'] ?? null;
        if (! is_array($error) || ! is_string($error['code'] ?? null) || ! is_string($error['message'] ?? null)) {
            throw new AgentProtocolError('The CloudOps agent answered with an invalid error.');
        }
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];

        return ['ok' => false, 'result' => [], 'error' => ['code' => $error['code'], 'message' => $error['message'], 'details' => $details]];
    }
}
