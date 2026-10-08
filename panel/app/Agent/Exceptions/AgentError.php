<?php

declare(strict_types=1);

namespace App\Agent\Exceptions;

/**
 * The agent answered with a structured error (contracts/schemas/envelope.schema.json#/$defs/errorCode).
 */
final class AgentError extends AgentException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}
