<?php

declare(strict_types=1);

namespace App\Mcp;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\ViewErrorBag;
use JsonSerializable;
use Stringable;
use UnitEnum;

/**
 * Turns what a panel page hands its view (models, collections, arrays, value objects) into plain
 * JSON values for an MCP answer. Models go through toArray(), so their hidden attributes (password
 * hashes, two-factor secrets, token hashes) never leave. Depth and size are bounded.
 */
final class Serializer
{
    private const MAX_DEPTH = 10;

    private const MAX_STRING = 200_000;

    private const MAX_ITEMS = 2_000;

    /** View variables Laravel adds itself, never useful to a client. */
    private const SKIP_KEYS = ['__env', 'app', 'errors', '__data', '__path', 'slot', 'attributes', 'component', 'loop'];

    public function value(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return '[nested too deep]';
        }

        return match (true) {
            $value === null, is_bool($value), is_int($value) => $value,
            is_float($value) => is_finite($value) ? $value : null,
            is_string($value) => $this->text($value),
            $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Closure => null,
            $value instanceof ViewErrorBag => $value->getBag('default')->toArray(),
            $value instanceof AbstractPaginator => $this->value($value->toArray(), $depth + 1),
            $value instanceof Model => $this->value($value->toArray(), $depth + 1),
            $value instanceof Arrayable => $this->value($value->toArray(), $depth + 1),
            $value instanceof JsonSerializable => $this->value($value->jsonSerialize(), $depth + 1),
            $value instanceof Htmlable => $this->text(trim(strip_tags($value->toHtml()))),
            $value instanceof Stringable => $this->text((string) $value),
            is_array($value) => $this->list($value, $depth),
            is_object($value) => $this->list(get_object_vars($value), $depth),
            default => null,
        };
    }

    /**
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    private function list(array $items, int $depth): array
    {
        $out = [];
        $count = 0;
        foreach ($items as $key => $item) {
            if (is_string($key) && in_array($key, self::SKIP_KEYS, true)) {
                continue;
            }
            if (++$count > self::MAX_ITEMS) {
                $out['…'] = 'truncated after '.self::MAX_ITEMS.' items';
                break;
            }
            $out[$key] = $this->value($item, $depth + 1);
        }

        return $out;
    }

    private function text(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            return '[binary, '.strlen($value).' bytes]';
        }

        return strlen($value) > self::MAX_STRING ? mb_strcut($value, 0, self::MAX_STRING).'… [truncated]' : $value;
    }
}
