<?php

declare(strict_types=1);

namespace App\Support;

use App\Agent\Exceptions\AgentError;
use App\Models\Application;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\Hostname;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The account boundary for lists and forms (M10): which websites a user sees, where a new
 * website goes, and what a refusal may say. Routes about one website are guarded by the
 * AuthorizeWebsite middleware and ApplicationPolicy.
 */
final class Access
{
    public static function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * @return Builder<Application>
     */
    public static function websites(): Builder
    {
        return Application::query()->visibleTo(self::user());
    }

    /**
     * The hosting account a new website goes to: the one chosen in the form, which must be one
     * where the user may create websites; without a choice, their first such account. Null when
     * the choice is not one of theirs (the form says so, without telling whether it exists).
     */
    public static function newWebsiteAccount(Request $request): ?HostingAccount
    {
        $accounts = self::user()->creatableAccounts();
        $chosen = $request->input('account');
        if ($chosen === null || $chosen === '') {
            return $accounts->sortBy('id')->first();
        }

        return $accounts->firstWhere('id', (int) $chosen);
    }

    /**
     * Why one of $hostnames cannot be used: it is a domain of another website. The other website
     * is named only when the user may see it.
     *
     * @param  list<string>  $hostnames
     */
    public static function hostnameTaken(array $hostnames, ?Application $except = null): ?string
    {
        $taken = Hostname::query()->with('application')->whereIn('hostname', $hostnames)
            ->when($except !== null, fn ($q) => $q->where('application_id', '!=', $except?->id))->first();
        if ($taken === null) {
            return null;
        }
        $other = $taken->application;

        return $other !== null && Gate::forUser(self::user())->allows('view', $other)
            ? "{$taken->hostname} is already a domain of the website {$other->label()}: remove it there first."
            : "{$taken->hostname} is already used by another website on this server.";
    }

    /**
     * Why one of $hostnames cannot go to a website of the hosting account $account (M4):
     *  - it is under a verified managed domain of another account, or a suspended one;
     *  - for anyone but an administrator, it is not under a verified managed domain of the account
     *    at all: an address is claimed through its domain, whose control is proven first, so no
     *    member can take a name that belongs to someone else.
     *
     * @param  list<string>  $hostnames
     */
    public static function domainRefusal(array $hostnames, ?int $account): ?string
    {
        $user = Auth::user();
        $administrator = ! $user instanceof User || $user->is_admin; // the server's administrator, or the command line
        foreach ($hostnames as $hostname) {
            $domain = Domain::covering($hostname);
            if ($domain === null) {
                if ($administrator) {
                    continue;
                }
                $pending = Domain::covering($hostname, false);

                return $pending !== null && $pending->hosting_account_id === $account
                    ? "{$hostname} is under {$pending->name}, which is not verified yet: connect its Cloudflare DNS on the domain's page first."
                    : "{$hostname} is not under a domain of this hosting account: add the domain under Domains & SSL first.";
            }
            if ($domain->hosting_account_id !== $account) {
                return "{$hostname} is under a domain that another hosting account manages on this server.";
            }
            if ($domain->suspended_at !== null) {
                return "{$hostname} is under {$domain->name}, which is suspended.";
            }
        }

        return null;
    }

    /**
     * The secured domains a user may build addresses under, from the agent's list: every one for
     * an administrator, their accounts' verified domains for a member (never another account's).
     *
     * @param  list<string>  $zones
     * @return list<string>
     */
    public static function suggestedZones(array $zones): array
    {
        $user = self::user();
        if ($user->is_admin) {
            return $zones;
        }
        $mine = Domain::query()->visibleTo($user)->whereNotNull('verified_at')->pluck('name')->all();

        return array_values(array_intersect($zones, $mine));
    }

    /**
     * What the panel shows when the agent refuses. An administrator sees the agent's words; a
     * member does not learn what else the server hosts (a hostname conflict names the site).
     */
    /**
     * The name was refused because backups of an earlier website of that name are kept (on the
     * server or in R2): an administrator may reuse them on purpose.
     */
    public static function offersAdoption(AgentError $e): bool
    {
        return self::user()->is_admin && $e->errorCode === 'conflict' && str_contains($e->getMessage(), 'earlier website');
    }

    public static function refusal(AgentError $e): string
    {
        if (self::user()->is_admin) {
            return "The agent refused: {$e->errorCode}: {$e->getMessage()}";
        }

        return $e->errorCode === 'conflict' ? 'That is already in use on this server.' : "The server refused: {$e->getMessage()}";
    }
}
