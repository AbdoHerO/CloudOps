<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Release ids are UTC timestamps (20261009T000028Z, with an optional -N suffix).
 */
final class Release
{
    public static function time(?string $id): ?Carbon
    {
        if ($id === null || preg_match('/^(\d{8}T\d{6}Z)(-\d+)?$/', $id, $m) !== 1) {
            return null;
        }
        $time = Carbon::createFromFormat('Ymd\THis\Z', $m[1], 'UTC');

        return $time instanceof Carbon ? $time : null;
    }
}
