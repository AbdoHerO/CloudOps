<?php

declare(strict_types=1);

namespace App\Domains;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Models\Application;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Support\Facades\DB;

/**
 * A website's hostnames, changed in one place for the website's Domains tab and the managed
 * domain pages (M4). Every change goes through app.hostnames.set: the agent refuses a hostname
 * something else on the server serves, and keeps the previous site when nginx -t fails. Before
 * that, the panel refuses a hostname another website uses, or one under a managed domain of
 * another hosting account. DNS follows (DnsRecords): an address added under a managed domain
 * with Cloudflare DNS connected gets its record, an address removed loses the record CloudOps
 * made; moving an address between websites leaves DNS as it is.
 */
final class Hostnames
{
    public const MAX = 10;

    /** @var list<string> what happened to DNS records in the last change, for the person */
    public array $notes = [];

    private bool $syncDns = true;

    public function __construct(private readonly Agent $agent, private readonly DnsRecords $dns) {}

    /**
     * @return list<string> the primary first
     */
    public static function ordered(Application $application): array
    {
        return $application->hostnames()->get()->sortBy([['is_primary', 'desc'], ['id', 'asc']])->pluck('hostname')->values()->all();
    }

    /**
     * Why $hostname cannot be added to $application, or null.
     */
    public function refusal(Application $application, string $hostname): ?string
    {
        $hostnames = self::ordered($application);
        if (in_array($hostname, $hostnames, true)) {
            return "{$hostname} is already a domain of this website.";
        }
        if (count($hostnames) >= self::MAX) {
            return 'A website has at most '.self::MAX.' domains.';
        }

        return Access::hostnameTaken([$hostname], $application) ?? Access::domainRefusal([$hostname], $application->hosting_account_id);
    }

    /**
     * Add $hostname to $application. Returns the error, or null when done.
     */
    public function attach(Application $application, string $hostname): ?string
    {
        if (($why = $this->refusal($application, $hostname)) !== null) {
            return $why;
        }

        return $this->apply($application, [...self::ordered($application), $hostname], ['domain.add', "Added the domain {$hostname}"]);
    }

    /**
     * Remove $hostname from $application (never its primary). Returns the error, or null.
     */
    public function detach(Application $application, string $hostname): ?string
    {
        $hostnames = self::ordered($application);
        if (! in_array($hostname, $hostnames, true)) {
            return 'That is not a domain of this website.';
        }
        if ($hostnames[0] === $hostname) {
            return 'The primary domain cannot be removed: make another domain primary first.';
        }

        return $this->apply($application, array_values(array_diff($hostnames, [$hostname])), ['domain.remove', "Removed the domain {$hostname}"]);
    }

    /**
     * Make $hostname the primary domain of $application. Returns the error, or null.
     */
    public function makePrimary(Application $application, string $hostname): ?string
    {
        $hostnames = self::ordered($application);
        if (! in_array($hostname, $hostnames, true)) {
            return 'That is not a domain of this website.';
        }

        return $this->apply($application, [$hostname, ...array_values(array_diff($hostnames, [$hostname]))], ['domain.primary', "Made {$hostname} the main domain"]);
    }

    /**
     * Move $hostname from one website to another. If the second step fails, the hostname goes
     * back to the first website. Returns the error, or null.
     */
    public function move(Application $from, Application $to, string $hostname): ?string
    {
        if ($from->is($to)) {
            return null;
        }
        if (Access::domainRefusal([$hostname], $to->hosting_account_id) !== null || $from->hosting_account_id !== $to->hosting_account_id) {
            return 'Both websites must belong to the hosting account that manages the domain.';
        }
        $hostnames = self::ordered($to);
        if (count($hostnames) >= self::MAX) {
            return 'A website has at most '.self::MAX.' domains.';
        }
        $this->syncDns = false; // the address stays on this server: its DNS record stays as it is
        try {
            if (($error = $this->detach($from, $hostname)) !== null) {
                return $error;
            }
            $error = $this->apply($to, [...$hostnames, $hostname], ['domain.move', "Moved the domain {$hostname} from {$from->slug} to {$to->slug}"]);
            if ($error !== null) {
                $this->apply($from, [...self::ordered($from), $hostname], ['domain.add', "Put the domain {$hostname} back on {$from->slug}"]);

                return $error.' The domain stays on '.$from->label().'.';
            }

            return null;
        } finally {
            $this->syncDns = true;
        }
    }

    /**
     * @param  list<string>  $hostnames
     * @param  array{0: string, 1: string}  $log  the audit log action and summary
     */
    private function apply(Application $application, array $hostnames, array $log): ?string
    {
        $before = self::ordered($application);
        $this->notes = [];
        try {
            $record = $this->agent->setHostnames($application->slug, $hostnames);
        } catch (AgentError $e) {
            return Access::refusal($e);
        } catch (AgentException $e) {
            return $e->getMessage();
        }
        /** @var list<string> $applied */
        $applied = is_array($record['hostnames'] ?? null) ? array_values($record['hostnames']) : $hostnames;
        DB::transaction(function () use ($application, $applied): void {
            $application->hostnames()->whereNotIn('hostname', $applied)->delete();
            foreach ($applied as $i => $hostname) {
                $application->hostnames()->updateOrCreate(['hostname' => $hostname], ['is_primary' => $i === 0]);
            }
        });
        $application->unsetRelation('hostnames');
        Activity::log($log[0], $log[1], $application);
        if ($this->syncDns) {
            foreach (array_diff($applied, $before) as $added) {
                if (($note = $this->dns->ensure($added)) !== null) {
                    $this->notes[] = "{$added}: {$note}";
                }
            }
            foreach (array_diff($before, $applied) as $removed) {
                if (($note = $this->dns->remove($removed)) !== null) {
                    $this->notes[] = "{$removed}: {$note}";
                }
            }
        }

        return null;
    }
}
