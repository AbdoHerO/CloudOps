<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Hosting accounts, for platform administrators (M10): create an account, choose who belongs to
 * it and with which role, move a website from one account to another. People sign in with their
 * own password and authenticator; they are invited from this page (InvitationController), or
 * created on the server (cloudops:user:create).
 */
final class AccountController
{
    public function index(): View
    {
        return view('accounts.index', [
            'accounts' => HostingAccount::query()->with(['users' => fn ($q) => $q->orderBy('name'), 'applications' => fn ($q) => $q->orderBy('slug')])
                ->orderBy('name')->get(),
            'users' => User::query()->orderBy('name')->get(),
            'unassigned' => Application::query()->whereNull('hosting_account_id')->orderBy('slug')->get(),
            'invitations' => Invitation::query()->with('account')->latest('id')->limit(20)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var array{name: string} $data */
        $data = $request->validate(['name' => ['required', 'string', 'max:100', 'unique:hosting_accounts,name']],
            ['name.unique' => 'An account already has this name.']);
        $account = HostingAccount::query()->create(['name' => trim($data['name'])]);
        Activity::log('account.create', "Created the hosting account {$data['name']}", account: $account->id);

        return back()->with('status', "Account {$data['name']} created. Add its members below.");
    }

    public function addMember(Request $request, HostingAccount $account): RedirectResponse
    {
        /** @var array{email: string, role: string} $data */
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(array_keys(HostingAccount::ROLES))],
        ]);
        $user = User::query()->where('email', $data['email'])->first();
        if ($user === null) {
            return back()->withErrors(['email' => "Nobody signs in as {$data['email']} yet. Invite them instead (Invite someone, on this page)."]);
        }
        $account->users()->syncWithoutDetaching([$user->id => ['role' => $data['role']]]);
        $account->users()->updateExistingPivot($user->id, ['role' => $data['role']]);
        Activity::log('account.member', "Gave {$user->email} the role ".HostingAccount::ROLES[$data['role']]." in {$account->name}", account: $account->id);

        return back()->with('status', "{$user->name} is now ".strtolower(HostingAccount::ROLES[$data['role']])." of {$account->name}.");
    }

    public function removeMember(HostingAccount $account, User $user): RedirectResponse
    {
        $account->users()->detach($user->id);
        Activity::log('account.member', "Removed {$user->email} from {$account->name}", account: $account->id);

        return back()->with('status', "{$user->name} no longer belongs to {$account->name}.");
    }

    public function move(Request $request): RedirectResponse
    {
        /** @var array{website: string, account: int} $data */
        $data = $request->validate([
            'website' => ['required', 'string', 'exists:applications,slug'],
            'account' => ['required', 'integer', 'exists:hosting_accounts,id'],
        ]);
        $application = Application::query()->where('slug', $data['website'])->firstOrFail();
        $account = HostingAccount::query()->findOrFail($data['account']);
        // Its addresses under a managed domain stay with that domain's account: move them first.
        foreach ($application->hostnames()->pluck('hostname') as $hostname) {
            $domain = Domain::covering($hostname);
            if ($domain !== null && $domain->hosting_account_id !== $account->id) {
                return back()->withErrors(['website' => "{$hostname} is under {$domain->name}, a domain of another account: remove that address or move the domain first."]);
            }
        }
        $application->update(['hosting_account_id' => $account->id]);
        Activity::log('account.move', "Moved the website {$application->slug} to {$account->name}", $application);

        return back()->with('status', "{$application->label()} now belongs to {$account->name}.");
    }

    public function destroy(HostingAccount $account): RedirectResponse
    {
        if ($account->applications()->exists()) {
            return back()->withErrors(['account' => "{$account->name} still has websites: move or delete them first."]);
        }
        if (Domain::query()->where('hosting_account_id', $account->id)->exists()) {
            return back()->withErrors(['account' => "{$account->name} still manages domains: stop managing them first."]);
        }
        $account->delete();
        Activity::log('account.delete', "Deleted the hosting account {$account->name}");

        return back()->with('status', "Account {$account->name} deleted.");
    }
}
