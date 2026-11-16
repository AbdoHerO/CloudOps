<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\PanelAccess;
use App\Auth\SetupCode;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Actor;
use Illuminate\Console\Command;

/**
 * The one-time code that opens the owner setup in the browser on a panel without Cloudflare
 * Access (CLOUDOPS_ACCESS_MODE=direct). Shown once; a new run replaces the previous code.
 */
final class SetupCodeIssue extends Command
{
    protected $signature = 'cloudops:setup-code';

    protected $description = 'Issue the one-time code for creating the owner account in the browser (panel without Cloudflare Access)';

    public function handle(): int
    {
        if (! PanelAccess::direct()) {
            $this->error('Only for a panel without Cloudflare Access (CLOUDOPS_ACCESS_MODE=direct): behind Access, the owner address Access verifies opens the setup.');

            return self::FAILURE;
        }
        if (User::query()->exists()) {
            $this->error('An account already exists: the browser setup is closed for good.');

            return self::FAILURE;
        }
        /** @var list<string> $owners */
        $owners = config('cloudops.access.owner_emails', []);
        if ($owners === []) {
            $this->error('CLOUDOPS_OWNER_EMAILS is empty: set the owner address first (install-panel.sh --owner-emails).');

            return self::FAILURE;
        }

        $code = SetupCode::issue();
        AuditEvent::record(Actor::current(), 'panel.owner.setup_code', 'issued');
        $this->line('Setup code (valid '.SetupCode::HOURS.' hours, works once): '.$code);
        $this->line('Open https://'.(string) config('cloudops.panel_hostname', '<panel hostname>').'/setup and sign up as '.implode(' or ', $owners).'.');

        return self::SUCCESS;
    }
}
