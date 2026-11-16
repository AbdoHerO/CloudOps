<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * What a tool answers: whether the panel accepted it, the panel's own message, the validation or
 * refusal errors per field, and the data (a page's data, a flashed value, a file, JSON).
 */
final class Result
{
    /**
     * @param  array<string, list<string>>|array<string, mixed>  $errors
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly ?string $message,
        public readonly array $errors = [],
        public readonly array $data = [],
        public readonly ?string $redirect = null,
    ) {}

    /**
     * @param  array<string, mixed>  $errors
     */
    public static function failure(int $status, string $message, array $errors = []): self
    {
        return new self(false, $status, $message, $errors);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function success(?string $message, array $data = []): self
    {
        return new self(true, 200, $message, [], $data);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'ok' => $this->ok,
            'status' => $this->status,
            'message' => $this->message,
            'errors' => $this->errors === [] ? null : $this->errors,
            'redirect' => $this->redirect,
            'data' => $this->data === [] ? null : $this->data,
        ], fn ($v): bool => $v !== null);
    }
}
