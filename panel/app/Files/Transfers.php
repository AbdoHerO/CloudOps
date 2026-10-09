<?php

declare(strict_types=1);

namespace App\Files;

use InvalidArgumentException;
use RuntimeException;

/**
 * The transfer folder: where the panel hands uploaded files to the agent and receives downloads.
 * It is private to the panel user (0700); the agent refuses it otherwise. Names are random
 * 32-hex identifiers; nothing is ever read from a name the browser chose.
 */
final class Transfers
{
    public function __construct(private readonly string $dir) {}

    public static function fromConfig(): self
    {
        return new self((string) config('cloudops.files.transfer_dir'));
    }

    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function path(string $id): string
    {
        if (preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new InvalidArgumentException('invalid transfer id');
        }

        return $this->ensureDir().'/'.$id;
    }

    private function ensureDir(): string
    {
        if (! is_dir($this->dir)) {
            $old = umask(0077);
            try {
                if (! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
                    throw new RuntimeException('the transfer folder cannot be created');
                }
            } finally {
                umask($old);
            }
        }

        return $this->dir;
    }

    /**
     * A new empty transfer file (0600), for an upload that arrives in chunks.
     */
    public function create(string $id): void
    {
        $old = umask(0077);
        try {
            $h = @fopen($this->path($id), 'x');
            if ($h === false) {
                throw new RuntimeException('the transfer file cannot be created');
            }
            fclose($h);
        } finally {
            umask($old);
        }
    }

    /**
     * Append a chunk read from $in, which must start where the file ends (an upload resumed or
     * repeated out of order is refused). Returns the new size.
     *
     * @param  resource  $in
     */
    public function append(string $id, $in, int $offset, int $maxBytes): int
    {
        $h = @fopen($this->path($id), 'r+');
        if ($h === false) {
            throw new RuntimeException('the upload does not exist any more');
        }
        try {
            if (! flock($h, LOCK_EX)) {
                throw new RuntimeException('the upload is busy');
            }
            $size = fstat($h)['size'];
            if ($size !== $offset) {
                throw new InvalidArgumentException("the chunk starts at {$offset} but {$size} bytes were received");
            }
            fseek($h, 0, SEEK_END);
            $copied = stream_copy_to_stream($in, $h, $maxBytes + 1);
            if ($copied === false) {
                throw new RuntimeException('the chunk could not be stored');
            }
            if ($copied > $maxBytes) {
                ftruncate($h, $offset);
                throw new InvalidArgumentException('the chunk is larger than allowed');
            }
            fflush($h);

            return $offset + $copied;
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    /**
     * A transfer file holding $content (an editor save, a new empty file).
     */
    public function put(string $content): string
    {
        $id = self::newId();
        $old = umask(0077);
        try {
            if (@file_put_contents($this->path($id), $content, LOCK_EX) === false) {
                throw new RuntimeException('the transfer file cannot be written');
            }
        } finally {
            umask($old);
        }

        return $id;
    }

    public function size(string $id): int
    {
        clearstatcache(true, $this->path($id));

        return is_file($this->path($id)) ? (int) filesize($this->path($id)) : -1;
    }

    public function delete(string $id): void
    {
        $path = $this->path($id);
        @unlink($path);
        @unlink($path.'.part');
    }

    /**
     * Remove transfer files older than $seconds (abandoned uploads, downloads never fetched).
     */
    public function clean(int $seconds): int
    {
        $removed = 0;
        foreach (glob($this->ensureDir().'/*') ?: [] as $file) {
            if (preg_match('/^[a-f0-9]{32}(\.part)?$/', basename($file)) === 1 && is_file($file) && filemtime($file) < time() - $seconds) {
                $removed += @unlink($file) ? 1 : 0;
            }
        }

        return $removed;
    }
}
