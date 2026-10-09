<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Agent\Agent;
use App\Agent\Exceptions\AgentError;
use App\Agent\Exceptions\AgentException;
use App\Domains\DomainChecker;
use App\Domains\Hostnames;
use App\Jobs\Hosting\HostingJobs;
use App\Models\Application;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\HostingJob;
use App\Models\Hostname;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Managed domains (M4): myshop.com, client.ma... each independent, each owned by a hosting
 * account. Adding one guides the user through Cloudflare (nameservers), HTTPS (the domain's
 * certificate), DNS (the records its hostnames need, created by CloudOps when the owner connected
 * a Cloudflare token for that domain only) and its hostnames, each attached to a website.
 */
final class ManagedDomainController
{
    public function index(Agent $agent): View
    {
        $user = Access::user();
        if ($user->is_admin) {
            $this->adopt($agent);
        }

        return view('domains.index', [
            'domains' => Domain::query()->visibleTo($user)->with('account')->orderBy('name')->get(),
            'accounts' => $user->creatableAccounts(),
        ]);
    }

    public function store(Request $request, Agent $agent): RedirectResponse
    {
        /** @var array{name: string} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:253', 'regex:'.ApplicationController::HOSTNAME]],
            ['name.regex' => 'Enter the domain in lower case, such as myshop.com.']);
        $name = $data['name'];
        $account = Access::newWebsiteAccount($request);
        if ($account === null) {
            return back()->withInput()->withErrors(['account' => 'Choose one of your hosting accounts.']);
        }
        if (in_array($name, Domain::PUBLIC_SUFFIXES, true)) {
            return back()->withInput()->withErrors(['name' => "{$name} is shared by many owners: add your own domain under it, such as myshop.{$name}."]);
        }
        if (Domain::query()->where('name', $name)->exists()) {
            return back()->withInput()->withErrors(['name' => "{$name} is already managed on this server."]);
        }
        $user = Access::user();
        if (! $user->is_admin) {
            // Domains the server secured before (the administrator's) are not claimable.
            try {
                $zones = $agent->tlsStatus()['zones'];
            } catch (AgentException) {
                return back()->withInput()->withErrors(['name' => 'The server could not be checked. Try again in a moment.']);
            }
            foreach ($zones as $zone) {
                if ($zone === $name || str_ends_with($name, ".{$zone}") || str_ends_with($zone, ".{$name}")) {
                    return back()->withInput()->withErrors(['name' => "{$name} is already managed on this server."]);
                }
            }
        }
        if (($parent = Domain::covering($name)) !== null) {
            $visible = Gate::allows('view', $parent);

            return back()->withInput()->withErrors(['name' => $visible
                ? "{$name} is under {$parent->name}, already managed: add it as a hostname of {$parent->name}."
                : "{$name} is under a domain already managed on this server."]);
        }
        if (Domain::query()->whereNotNull('verified_at')->where('name', 'like', '%.'.addcslashes($name, '%_\\'))->exists()) {
            return back()->withInput()->withErrors(['name' => "A domain under {$name} is already managed on this server."]);
        }
        $foreign = Hostname::query()->with('application')->where(fn ($q) => $q->where('hostname', $name)->orWhere('hostname', 'like', '%.'.addcslashes($name, '%_\\')))
            ->get()->contains(fn (Hostname $h): bool => $h->application !== null && $h->application->hosting_account_id !== $account->id);
        if ($foreign) {
            return back()->withInput()->withErrors(['name' => "Websites of another hosting account already use addresses under {$name}."]);
        }
        // An administrator's domain is trusted at once; a member proves control first (connect).
        $domain = Domain::query()->create(['hosting_account_id' => $account->id, 'name' => $name, 'status' => 'pending',
            'verified_at' => $user->is_admin ? now() : null]);
        Activity::log('domain.create', "Added the managed domain {$name}", account: $domain->hosting_account_id);

        return redirect()->route('managed.show', $domain)->with('status', $domain->isVerified()
            ? "{$name} added. Follow the steps below to put it online."
            : "{$name} added. Connect its Cloudflare DNS below to prove it is yours, then follow the steps.");
    }

    public function show(Domain $domain, DomainChecker $checker): View
    {
        $check = $checker->check($domain);
        $user = Access::user();

        return view('domains.show', [
            'domain' => $domain->fresh(['account']) ?? $domain, 'check' => $check,
            'websites' => Access::websites()->where('hosting_account_id', $domain->hosting_account_id)->orderBy('slug')->get()
                ->filter(fn (Application $a): bool => $user->can('operate', $a))->values(),
            'publicIp' => (string) config('cloudops.server.public_ip', ''),
            'job' => HostingJob::query()->where('type', 'domain.secure')->where('resource', $domain->name)->latest('id')->first(),
        ]);
    }

    public function check(Domain $domain): RedirectResponse
    {
        return redirect()->route('managed.show', $domain);
    }

    /**
     * HTTPS: the domain's certificate (domain and *.domain), as a hosting job.
     */
    public function secure(Domain $domain, HostingJobs $jobs): RedirectResponse
    {
        if ($domain->suspended_at !== null) {
            return back()->withErrors(['domain' => "{$domain->name} is suspended."]);
        }
        if (! $domain->isVerified()) {
            return back()->withErrors(['domain' => "{$domain->name} is not verified yet: connect its Cloudflare DNS first."]);
        }
        $job = $jobs->start('domain.secure', $domain->name, ['zone' => $domain->name]);

        return redirect()->route('jobs.show', $job);
    }

    /**
     * Keep a Cloudflare token for this domain only on the server. The token is never put back in
     * the form, the session or a log (bootstrap/app.php: dontFlash).
     */
    public function connect(Request $request, Domain $domain, Agent $agent): RedirectResponse
    {
        $token = trim((string) $request->input('token'));
        if (preg_match('/^[A-Za-z0-9_-]{20,200}$/', $token) !== 1) {
            return back()->withErrors(['token' => 'Paste the API token Cloudflare showed when you created it (letters, digits, - and _).']);
        }
        try {
            $agent->connectDns($domain->name, $token);
        } catch (AgentError $e) {
            return back()->withErrors(['token' => $e->getMessage()]);
        } catch (AgentException $e) {
            return back()->withErrors(['token' => $e->getMessage()]);
        } finally {
            unset($token);
        }
        $verified = $domain->isVerified();
        if (! $verified && ($clash = $this->clash($domain)) !== null) {
            $agent->disconnectDns($domain->name);

            return back()->withErrors(['token' => $clash]);
        }
        // A token Cloudflare accepted for this zone only is the proof the domain is the owner's.
        $domain->update(['dns_connected' => true, 'verified_at' => $domain->verified_at ?? now()]);
        Activity::log('domain.dns', "Connected Cloudflare DNS for {$domain->name}".($verified ? '' : ' (domain verified)'), account: $domain->hosting_account_id);

        return redirect()->route('managed.show', $domain)->with('status', "Cloudflare DNS connected: CloudOps can now create the records of {$domain->name}'s websites.");
    }

    public function disconnect(Domain $domain, Agent $agent): RedirectResponse
    {
        try {
            $agent->disconnectDns($domain->name);
        } catch (AgentException $e) {
            return back()->withErrors(['token' => $e->getMessage()]);
        }
        $domain->update(['dns_connected' => false]);
        Activity::log('domain.dns', "Disconnected Cloudflare DNS for {$domain->name}", account: $domain->hosting_account_id);

        return back()->with('status', "CloudOps no longer holds a Cloudflare token for {$domain->name}. Its records stay as they are.");
    }

    /**
     * Create (or correct) the address record of one hostname: A to this server, proxied.
     */
    public function setRecord(Request $request, Domain $domain, Agent $agent): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');
        $publicIp = (string) config('cloudops.server.public_ip', '');
        if (! $domain->covers($hostname) || preg_match(ApplicationController::HOSTNAME, $hostname) !== 1) {
            return back()->withErrors(['record' => 'That address is not under this domain.']);
        }
        if ($publicIp === '') {
            return back()->withErrors(['record' => "This server's public address is not configured (CLOUDOPS_PUBLIC_IP)."]);
        }
        if ($domain->suspended_at !== null) {
            return back()->withErrors(['record' => "{$domain->name} is suspended."]);
        }
        try {
            $done = $agent->setDnsRecord($domain->name, $hostname, 'A', $publicIp, true);
        } catch (AgentError $e) {
            return back()->withErrors(['record' => $e->getMessage()]);
        } catch (AgentException $e) {
            return back()->withErrors(['record' => $e->getMessage()]);
        }
        Activity::log('domain.dns', ucfirst($done['action'])." the DNS record of {$hostname}", account: $domain->hosting_account_id);

        return back()->with('status', $done['action'] === 'unchanged' ? "{$hostname} already points at this server." : "{$hostname} now points at this server (proxied by Cloudflare).");
    }

    public function deleteRecord(Request $request, Domain $domain, Agent $agent): RedirectResponse
    {
        $id = (string) $request->input('id');
        if (preg_match('/^[0-9a-f]{32}$/', $id) !== 1) {
            return back()->withErrors(['record' => 'Unknown record.']);
        }
        try {
            $agent->deleteDnsRecord($domain->name, $id);
        } catch (AgentError $e) {
            return back()->withErrors(['record' => $e->getMessage()]);
        } catch (AgentException $e) {
            return back()->withErrors(['record' => $e->getMessage()]);
        }
        Activity::log('domain.dns', "Deleted a DNS record CloudOps made in {$domain->name}", account: $domain->hosting_account_id);

        return back()->with('status', 'Record deleted.');
    }

    /**
     * Give a website an address under this domain (and, with Cloudflare DNS connected, its record).
     */
    public function addHostname(Request $request, Domain $domain, Hostnames $hostnames, Agent $agent): RedirectResponse
    {
        /** @var array{label?: ?string, website: string} $data */
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:200', 'regex:/^(@|[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*)$/'],
            'website' => ['required', 'string'],
        ], ['label.regex' => 'Use lower-case letters, digits and dashes, such as www or shop.']);
        $label = (string) ($data['label'] ?? '');
        $hostname = $label === '' || $label === '@' ? $domain->name : "{$label}.{$domain->name}";
        $website = $this->website($domain, $data['website']);
        if ($website === null) {
            return back()->withInput()->withErrors(['website' => 'Choose one of the websites of this domain\'s hosting account.']);
        }
        if (preg_match(ApplicationController::HOSTNAME, $hostname) !== 1) {
            return back()->withInput()->withErrors(['label' => "{$hostname} is not a valid address."]);
        }
        if (($error = $hostnames->attach($website, $hostname)) !== null) {
            return back()->withInput()->withErrors(['label' => $error]);
        }
        $note = '';
        if ($domain->dns_connected && ($ip = (string) config('cloudops.server.public_ip', '')) !== '') {
            try {
                $agent->setDnsRecord($domain->name, $hostname, 'A', $ip, true);
                $note = ' Its DNS record was created.';
            } catch (AgentException $e) {
                $note = ' Its DNS record was not created: '.$e->getMessage();
            }
        }

        return redirect()->route('managed.show', $domain)->with('status', "{$hostname} now shows {$website->label()}.{$note}");
    }

    public function moveHostname(Request $request, Domain $domain, Hostnames $hostnames): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');
        $to = $this->website($domain, (string) $request->input('website'));
        $current = Hostname::query()->with('application')->where('hostname', $hostname)->first();
        $from = $current?->application;
        if (! $domain->covers($hostname) || $from === null || $to === null || ! Access::user()->can('operate', $from)) {
            return back()->withErrors(['hostname' => 'Choose an address of this domain and one of its account\'s websites.']);
        }
        if (($error = $hostnames->move($from, $to, $hostname)) !== null) {
            return back()->withErrors(['hostname' => $error]);
        }

        return back()->with('status', "{$hostname} now shows {$to->label()}.");
    }

    public function removeHostname(Request $request, Domain $domain, Hostnames $hostnames): RedirectResponse
    {
        $hostname = (string) $request->input('hostname');
        $current = Hostname::query()->with('application')->where('hostname', $hostname)->first();
        $from = $current?->application;
        if (! $domain->covers($hostname) || $from === null || ! Access::user()->can('operate', $from)) {
            return back()->withErrors(['hostname' => 'That is not an address of this domain.']);
        }
        if (($error = $hostnames->detach($from, $hostname)) !== null) {
            return back()->withErrors(['hostname' => $error]);
        }

        return back()->with('status', "{$hostname} no longer shows {$from->label()}.");
    }

    /**
     * The administrator vouches for a domain without a DNS token.
     */
    public function verify(Domain $domain): RedirectResponse
    {
        if (! $domain->isVerified()) {
            if (($clash = $this->clash($domain)) !== null) {
                return back()->withErrors(['domain' => $clash]);
            }
            $domain->update(['verified_at' => now()]);
            Activity::log('domain.verify', "Approved the managed domain {$domain->name}", account: $domain->hosting_account_id);
        }

        return back()->with('status', "{$domain->name} is verified.");
    }

    public function suspend(Domain $domain): RedirectResponse
    {
        $domain->update(['suspended_at' => $domain->suspended_at === null ? now() : null]);
        Activity::log('domain.suspend', ($domain->suspended_at !== null ? 'Suspended' : 'Resumed')." the managed domain {$domain->name}", account: $domain->hosting_account_id);

        return back()->with('status', $domain->suspended_at !== null ? "{$domain->name} is suspended: no hostname can be added under it." : "{$domain->name} is active again.");
    }

    public function destroy(Request $request, Domain $domain, Agent $agent): RedirectResponse
    {
        if ($request->input('confirm') !== $domain->name) {
            return back()->withErrors(['confirm' => 'Type the domain exactly to stop managing it.']);
        }
        if ($domain->hostnames()->isNotEmpty()) {
            return back()->withErrors(['confirm' => 'Websites still use addresses under this domain: remove them first.']);
        }
        try {
            if ($domain->isVerified()) { // an unproven claim never removes the server's certificates
                $agent->removeManagedDomain($domain->name);
            }
            if ($domain->dns_connected) {
                $agent->disconnectDns($domain->name);
            }
        } catch (AgentError $e) {
            if ($e->errorCode !== 'unknown_operation') {
                return back()->withErrors(['confirm' => Access::refusal($e)]);
            }
        } catch (AgentException $e) {
            return back()->withErrors(['confirm' => $e->getMessage()]);
        }
        $domain->delete();
        Activity::log('domain.delete', "Stopped managing the domain {$domain->name}", account: $domain->hosting_account_id);

        return redirect()->route('managed.index')->with('status', "{$domain->name} is no longer managed. Its DNS records at Cloudflare stay as they are.");
    }

    /**
     * A website of the domain's hosting account the user may change.
     */
    private function website(Domain $domain, string $slug): ?Application
    {
        $website = Application::query()->where('slug', $slug)->where('hosting_account_id', $domain->hosting_account_id)->first();

        return $website !== null && Access::user()->can('operate', $website) ? $website : null;
    }

    /**
     * Domains secured before M4 (the agent's managed domains) become managed domains of the
     * first hosting account, so nothing disappears from the panel.
     */
    private function adopt(Agent $agent): void
    {
        try {
            $zones = $agent->tlsStatus()['zones'];
        } catch (AgentException) {
            return;
        }
        self::adoptZones($zones);
    }

    /**
     * @param  list<string>  $zones  the agent's managed domains
     * @return int how many were adopted or taken back from an unverified claim
     */
    public static function adoptZones(array $zones): int
    {
        $count = 0;
        foreach ($zones as $zone) {
            $domain = Domain::query()->where('name', $zone)->first();
            if ($domain === null) {
                Domain::query()->create(['hosting_account_id' => HostingAccount::main()->id, 'name' => $zone, 'status' => 'pending', 'ssl_status' => 'active', 'verified_at' => now()]);
                $count++;
            } elseif (! $domain->isVerified()) {
                $domain->update(['hosting_account_id' => HostingAccount::main()->id, 'verified_at' => now()]);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Why $domain cannot be verified: a verified domain of another account over or under it, or
     * another account's websites using addresses under it.
     */
    private function clash(Domain $domain): ?string
    {
        $parent = Domain::covering($domain->name);
        $child = Domain::query()->whereNotNull('verified_at')->where('name', 'like', '%.'.addcslashes($domain->name, '%_\\'))->exists();
        $foreign = Hostname::query()->with('application')->where(fn ($q) => $q->where('hostname', $domain->name)->orWhere('hostname', 'like', '%.'.addcslashes($domain->name, '%_\\')))
            ->get()->contains(fn (Hostname $h): bool => $h->application !== null && $h->application->hosting_account_id !== $domain->hosting_account_id);

        return ($parent !== null && $parent->id !== $domain->id) || $child || $foreign
            ? "{$domain->name} overlaps a domain or addresses of another hosting account on this server: ask the administrator."
            : null;
    }
}
