<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The shapes of a Lucide icon (resources/icons/<name>.svg, copied by scripts/sync-icons.mjs).
 * An unknown name renders nothing rather than failing a page.
 */
final class Icon
{
    /** @var array<string, string> */
    private static array $cache = [];

    public static function shapes(string $name): string
    {
        if (preg_match('/^[a-z0-9-]{1,40}$/', $name) !== 1) {
            return '';
        }

        return self::$cache[$name] ??= (string) @file_get_contents(resource_path("icons/{$name}.svg"));
    }
}
