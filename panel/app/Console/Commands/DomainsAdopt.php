<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentException;
use App\Http\Controllers\ManagedDomainController;
use Illuminate\Console\Command;

/**
 * Make the domains the server already secures (the agent's managed domains) managed domains of
 * the first hosting account, verified. Run by install-panel.sh after the migrations, so that no
 * member can claim one of them before an administrator opens Domains & SSL.
 */
final class DomainsAdopt extends Command
{
    protected $signature = 'cloudops:domains:adopt';

    protected $description = "Adopt the agent's managed domains into the first hosting account";

    public function handle(Agent $agent): int
    {
        try {
            $zones = $agent->tlsStatus()['zones'];
        } catch (AgentException $e) {
            $this->warn('The agent did not answer: nothing adopted ('.$e->getMessage().'). Opening Domains & SSL as an administrator adopts them later.');

            return self::SUCCESS;
        }
        $count = ManagedDomainController::adoptZones($zones);
        $this->info($count === 0 ? 'Nothing to adopt.' : "{$count} domain(s) adopted into the first hosting account.");

        return self::SUCCESS;
    }
}
