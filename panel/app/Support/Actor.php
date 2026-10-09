<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Who asked the panel for an action, for the panel audit log.
 */
final class Actor
{
    private static ?string $override = null;

    public static function current(): string
    {
        if (self::$override !== null) {
            return self::$override;
        }
        $id = Auth::id();
        if ($id !== null) {
            return 'user:'.$id;
        }
        if (app()->runningInConsole()) {
            $user = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null;

            return 'cli:'.($user ?? 'unknown');
        }

        return 'anonymous';
    }

    /**
     * Run $fn on behalf of $actor (a queued job acting for the person who asked for it).
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function actingAs(string $actor, callable $fn): mixed
    {
        $previous = self::$override;
        self::$override = $actor;
        try {
            return $fn();
        } finally {
            self::$override = $previous;
        }
    }
}
