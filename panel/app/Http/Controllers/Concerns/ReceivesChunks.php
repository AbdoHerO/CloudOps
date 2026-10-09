<?php

declare(strict_types=1);

namespace App\Http\Controllers\Concerns;

use App\Files\Transfers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * One chunk of a chunked upload: the request body is streamed to the transfer file, starting
 * exactly where it ends, and never beyond the size announced when the upload started.
 */
trait ReceivesChunks
{
    protected function receiveChunk(Request $request, Transfers $transfers, string $upload, int $size): JsonResponse
    {
        $offset = (int) $request->query('offset', '0');
        $chunk = (int) config('cloudops.files.chunk_bytes');
        $in = $request->getContent(true);
        try {
            $received = $transfers->append($upload, $in, $offset, max(0, min($chunk, $size - $offset)));
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage(), 'received' => max(0, $transfers->size($upload))], 409);
        } finally {
            fclose($in);
        }

        return response()->json(['received' => $received]);
    }
}
