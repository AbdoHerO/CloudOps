<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

// CloudOps fixture: records which Linux user and which release processed it. With $sleep, it
// runs long enough to be in progress while a deployment restarts the workers.
class FixtureJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public function __construct(public string $token, public int $sleep = 0) {}

    public function handle(): void
    {
        $started = now();
        if ($this->sleep > 0) {
            sleep($this->sleep);
        }
        $uid = posix_geteuid();
        DB::table('fixture_jobs')->insert([
            'token' => $this->token,
            'uid' => $uid,
            'user' => posix_getpwuid($uid)['name'] ?? '?',
            'release' => basename(dirname(__DIR__, 2)),
            'started_at' => $started,
            'processed_at' => now(),
        ]);
    }
}
