<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Agent\Agent;
use RuntimeException;
use Throwable;

/**
 * An in-process Agent that answers from a script and records every call. For tests of panel
 * logic above the socket client (the client itself is tested against FakeAgent).
 */
final class RecordingAgent extends Agent
{
    /** @var list<array{op: string, params: array<string, mixed>}> */
    public array $calls = [];

    /** @var array<string, list<array<string, mixed>|Throwable>> */
    private array $answers = [];

    public function __construct() {}

    /**
     * @param  array<string, mixed>|Throwable  $answer
     */
    public function answer(string $operation, array|Throwable $answer): self
    {
        $this->answers[$operation][] = $answer;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    protected function run(string $operation, array $params = []): array
    {
        $this->calls[] = ['op' => $operation, 'params' => $params];
        $next = array_shift($this->answers[$operation]);
        if ($next === null) {
            throw new RuntimeException("no scripted answer for {$operation}");
        }
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}
