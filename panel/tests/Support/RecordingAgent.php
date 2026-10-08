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
     * A system.capacity.read answer for a lightly loaded server.
     *
     * @param  list<string>  $warnings
     * @return array<string, mixed>
     */
    public static function capacitySample(int $applications = 1, array $warnings = []): array
    {
        return [
            'applications' => ['count' => $applications, 'limit' => 20], 'workers' => ['count' => 1, 'limit' => 12], 'databases' => 1,
            'php_fpm' => ['children_per_pool' => 5, 'children_total' => 5 * $applications, 'memory_limit_bytes' => 6 << 30],
            'memory' => ['total_bytes' => 12 << 30, 'available_bytes' => 9 << 30], 'swap' => ['total_bytes' => 4 << 30, 'free_bytes' => 4 << 30],
            'disk' => ['total_bytes' => 200 << 30, 'free_bytes' => 183 << 30], 'load1' => 0.12, 'cpus' => 2, 'warnings' => $warnings,
        ];
    }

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
        $queue = $this->answers[$operation] ?? [];
        $next = array_shift($queue);
        $this->answers[$operation] = $queue;
        if ($next === null) {
            throw new RuntimeException("no scripted answer for {$operation}");
        }
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}
