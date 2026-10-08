<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Auth;

/**
 * Who asked the panel for an action, for the panel audit log.
 */
final class Actor
{
    public static function current(): string
    {
        if (app()->runningInConsole()) {
            $user = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null;

            return 'cli:'.($user ?? 'unknown');
        }
        $id = Auth::id();

        return $id === null ? 'anonymous' : 'user:'.$id;
    }
}
