<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Exceptions\AgentException;
use App\Models\AuditEvent;
use App\Monitoring\ConflictScanner;
use App\Support\Actor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The conflict scan (hourly): hostnames, the CloudOps Nginx include, Nginx itself. Findings are
 * logged and audited; nothing is changed.
 */
final class ScanConflicts extends Command
{
    protected $signature = 'cloudops:scan';

    protected $description = 'Look for hostname conflicts and a missing CloudOps Nginx include (read-only)';

    public function handle(ConflictScanner $scanner): int
    {
        try {
            $findings = $scanner->scan();
        } catch (AgentException $e) {
            $this->error($e->getMessage());
            AuditEvent::record(Actor::current(), 'panel.scan', 'agent_unreachable');

            return 2;
        }
        foreach ($findings as $f) {
            $this->warn($f);
            Log::warning('cloudops:scan: '.$f);
        }
        AuditEvent::record(Actor::current(), 'panel.scan', $findings === [] ? 'ok' : 'findings:'.count($findings));
        if ($findings === []) {
            $this->info('No conflict.');
        }

        return $findings === [] ? self::SUCCESS : self::FAILURE;
    }
}
