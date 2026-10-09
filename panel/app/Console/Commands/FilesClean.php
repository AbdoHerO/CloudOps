<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Files\Transfers;
use Illuminate\Console\Command;

/**
 * Remove File Manager transfer files left behind: uploads abandoned half way, downloads never
 * fetched. Run hourly by the panel scheduler.
 */
final class FilesClean extends Command
{
    protected $signature = 'cloudops:files-clean {--hours=6 : remove transfer files older than this}';

    protected $description = 'Remove abandoned File Manager uploads and downloads';

    public function handle(Transfers $transfers): int
    {
        $removed = $transfers->clean(max(1, (int) $this->option('hours')) * 3600);
        $this->info("{$removed} transfer file(s) removed.");

        return self::SUCCESS;
    }
}
