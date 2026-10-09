<?php

declare(strict_types=1);

namespace App\Support;

use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentTimeout;
use App\Agent\Exceptions\AgentUnavailable;
use Throwable;

/**
 * A failure in plain language, with the technical detail kept apart for administrators
 * ("View technical details"). The detail never holds a secret: the agent masks them.
 */
final class FriendlyError
{
    private const BY_CODE = [
        'invalid_params' => 'The request was not valid.',
        'denied_resource' => 'CloudOps is not allowed to change that.',
        'not_found' => 'It no longer exists.',
        'conflict' => 'Something else already uses it.',
        'precondition_failed' => 'It cannot be done in the current state.',
        'busy' => 'The server is busy with another operation; try again in a moment.',
        'timeout' => 'The server took too long to answer.',
        'operation_failed' => 'The server could not complete the operation.',
        'forbidden' => 'This operation is not available.',
        'unauthorized' => 'The panel is not allowed to ask the server for this.',
        'internal' => 'The server hit an internal error.',
    ];

    /**
     * @return array{0: string, 1: string} the plain message and the technical detail
     */
    public static function describe(Throwable $e, string $context): array
    {
        $detail = $e instanceof AgentError ? "{$e->errorCode}: {$e->getMessage()}" : $e->getMessage();
        $plain = match (true) {
            $e instanceof AgentError => self::BY_CODE[$e->errorCode] ?? 'The server refused the operation.',
            $e instanceof AgentTimeout => 'The server took too long to answer.',
            $e instanceof AgentUnavailable => 'The server agent is not reachable.',
            $e instanceof AgentException => 'The server agent did not answer correctly.',
            default => 'Something went wrong in the panel.',
        };

        return [rtrim($context, '.').'. '.$plain, mb_substr($detail, 0, 4000)];
    }
}
