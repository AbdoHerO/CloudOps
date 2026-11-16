<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\PanelAccess;
use App\Models\HostingAccount;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Access;
use App\Support\Activity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Invitations, for platform administrators (M10): invite a person by email into a hosting account
 * with a role. The link is shown once, on a page the browser does not keep; the panel keeps only
 * the SHA-256 of its token. The administrator sends the link themselves (the panel sends no
 * email). The person sets a password and an authenticator app when they open it.
 */
final class InvitationController
{
    public function store(Request $request): RedirectResponse|Response
    {
        /** @var array{email: string, account: string, role: string, days: string, admin?: string} $data */
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'account' => ['required', 'integer', 'exists:hosting_accounts,id'],
            'role' => ['required', Rule::in(array_keys(HostingAccount::ROLES))],
            'days' => ['required', 'integer', 'min:1', 'max:'.Invitation::MAX_DAYS],
            'admin' => ['nullable', 'boolean'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        if (User::query()->whereRaw('lower(email) = ?', [$email])->exists()) {
            return back()->withInput()->withErrors(['email' => "{$email} already signs in to the panel. Add them to the account in its members list instead."]);
        }
        $account = HostingAccount::query()->findOrFail((int) $data['account']);
        // a newer invitation for the same address replaces the pending one
        Invitation::query()->whereRaw('lower(email) = ?', [$email])->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $token = Invitation::newToken();
        $invitation = Invitation::query()->create([
            'email' => $email, 'hosting_account_id' => $account->id, 'role' => $data['role'], 'is_admin' => (bool) ($data['admin'] ?? false),
            'token_hash' => Invitation::hash($token), 'expires_at' => now()->addDays((int) $data['days']), 'invited_by' => Access::user()->id,
        ]);
        Activity::log('account.invite', "Invited {$email} to {$account->name} as ".strtolower(HostingAccount::ROLES[$data['role']])
            .($invitation->is_admin ? ', and as a platform administrator' : '').", until {$invitation->expires_at->toDateTimeString()} UTC", account: $account->id);

        return response()->view('accounts.invitation', [
            'invitation' => $invitation, 'account' => $account,
            'link' => rtrim((string) config('app.url'), '/').'/invitations/accept#'.$token,
            'public' => ! PanelAccess::direct() && (string) config('cloudops.access.team_domain') !== '',
            'direct' => PanelAccess::direct(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Invitation $invitation): RedirectResponse
    {
        if (! $invitation->isUsable()) {
            return back()->with('status', 'That invitation can no longer be used.');
        }
        $invitation->forceFill(['revoked_at' => now()])->save();
        Activity::log('account.invite', "Revoked the invitation of {$invitation->email}", account: $invitation->hosting_account_id);

        return back()->with('status', "The invitation of {$invitation->email} is revoked: its link no longer works.");
    }
}
