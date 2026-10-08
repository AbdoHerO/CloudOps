<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * A fake agent on a real Unix socket, served by a forked child process. It records the request
 * line it received and answers with whatever the responder returns (null: close without answer).
 */
final class FakeAgent
{
    public string $path;

    private string $capture;

    private int $pid = 0;

    /**
     * @param  callable(string): ?string  $respond
     */
    public static function start(callable $respond, float $delaySeconds = 0.0): self
    {
        $fake = new self;
        $fake->path = sys_get_temp_dir().'/cloudops-fake-'.bin2hex(random_bytes(6)).'.sock';
        $fake->capture = $fake->path.'.request';
        $errno = 0;
        $errstr = '';
        $server = stream_socket_server('unix://'.$fake->path, $errno, $errstr);
        if ($server === false) {
            throw new RuntimeException("fake agent: {$errstr}");
        }
        $pid = pcntl_fork();
        if ($pid === -1) {
            throw new RuntimeException('fake agent: fork failed');
        }
        if ($pid === 0) {
            $conn = @stream_socket_accept($server, 15);
            if ($conn !== false) {
                $line = (string) fgets($conn);
                file_put_contents($fake->capture, $line);
                if ($delaySeconds > 0) {
                    usleep((int) ($delaySeconds * 1_000_000));
                }
                $reply = $respond($line);
                if ($reply !== null) {
                    fwrite($conn, $reply);
                }
                fclose($conn);
            }
            posix_kill(posix_getpid(), SIGKILL); // never run the test runner's shutdown in the child
        }
        fclose($server);
        $fake->pid = $pid;

        return $fake;
    }

    /**
     * Answer the request with this result, echoing the request's own id.
     *
     * @param  array<string, mixed>  $result
     */
    public static function ok(array $result): self
    {
        return self::start(function (string $line) use ($result): string {
            $id = json_decode($line, true)['id'] ?? '-';

            return json_encode(['v' => 1, 'id' => $id, 'ok' => true, 'result' => $result])."\n";
        });
    }

    public static function error(string $code, string $message): self
    {
        return self::start(function (string $line) use ($code, $message): string {
            $id = json_decode($line, true)['id'] ?? '-';

            return json_encode(['v' => 1, 'id' => $id, 'ok' => false, 'error' => ['code' => $code, 'message' => $message]])."\n";
        });
    }

    /** The request line the fake received, exactly as sent. */
    public function requestLine(): string
    {
        $this->wait();

        return file_exists($this->capture) ? (string) file_get_contents($this->capture) : '';
    }

    public function wait(): void
    {
        if ($this->pid > 0) {
            pcntl_waitpid($this->pid, $status);
            $this->pid = 0;
        }
        if (file_exists($this->path)) {
            unlink($this->path);
        }
    }

    public function __destruct()
    {
        $this->wait();
        if (file_exists($this->capture)) {
            unlink($this->capture);
        }
    }
}
