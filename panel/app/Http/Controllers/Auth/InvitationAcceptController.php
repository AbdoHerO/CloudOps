<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\PanelAccess;
use App\Auth\QrSvg;
use App\Auth\RecoveryCodes;
use App\Auth\SecretGenerator;
use App\Auth\Totp;
use App\Http\Middleware\VerifyCloudflareAccess;
use App\Models\AuditEvent;
use App\Models\HostingAccount;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\HtmlString;

/**
 * Accepting an invitation (M10), in the browser: the invitation code, a name and a password, then
 * an authenticator app confirmed with a code, then recovery codes shown once, as for the owner.
 *
 * The link puts the code after "#", which browsers never send: a small script copies it into the
 * form, so it never reaches a server log; it travels only in the form's POST body. On the public
 * panel behind Cloudflare Access, the request must come through Access as the invited address:
 * someone else holding the link cannot use it. Without Access (direct mode), whoever opens the
 * link first creates the account, so it must be sent privately. The code works once (the
 * invitation is marked accepted in the transaction that creates the account), until it expires,
 * unless it was revoked.
 */
final class InvitationAcceptController
{
    private const PENDING = 'invitation.pending';

    private const PENDING_SECONDS = 900;

    private const CODES = 'setup.recovery_codes'; // shown by SetupController::done

    public function show(): View
    {
        return view('auth.invitation', ['twoFactor' => PanelAccess::twoFactorRequired()]);
    }

    public function store(Request $request, SecretGenerator $secrets): RedirectResponse
    {
        /** @var array{code: string, name: string, password: string} $data */
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'min:16', 'max:1024', 'confirmed'],
        ], ['password.min' => 'Use at least 16 characters (a passphrase of several words is easiest).']);
        $invitation = Invitation::usable(trim($data['code']));
        if ($invitation === null) {
            AuditEvent::record('invitation', 'panel.invitation.accept', 'refused');

            return back()->withInput($request->only('name'))->withErrors(['code' => 'This invitation does not work: it was used already, it expired, or it was replaced. Ask for a new one.']);
        }
        if (($refusal = $this->refusal($request, $invitation)) !== null) {
            return back()->withInput($request->only('name'))->withErrors(['code' => $refusal]);
        }
        if (! PanelAccess::twoFactorRequired()) {
            // Password only (CLOUDOPS_TWO_FACTOR=off): the account is created now.
            $user = $this->createUser($invitation, $data['name'], Hash::make($data['password']), []);

            return $this->finish($request, $invitation, $user, null);
        }
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, [
            'invitation' => $invitation->id, 'name' => $data['name'], 'password' => Hash::make($data['password']),
            'secret' => Crypt::encryptString($secrets->totpSecret()), 'at' => now()->getTimestamp(),
        ]);

        return redirect()->route('invitation.two-factor');
    }

    public function showTwoFactor(Request $request): View|RedirectResponse
    {
        [$pending, $invitation] = PanelAccess::twoFactorRequired() ? $this->pending($request) : [null, null];
        if ($pending === null || $invitation === null) {
            return redirect()->route('invitation.accept')->withErrors(['code' => 'Start again with the invitation link.']);
        }
        $secret = Crypt::decryptString($pending['secret']);

        return view('auth.setup-two-factor', [
            'email' => $invitation->email,
            'qr' => new HtmlString(QrSvg::render(Totp::uri('CloudOps', $invitation->email, $secret))),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'action' => route('invitation.two-factor.confirm'), 'restart' => route('invitation.accept'),
        ]);
    }

    public function confirmTwoFactor(Request $request): RedirectResponse
    {
        [$pending, $invitation] = PanelAccess::twoFactorRequired() ? $this->pending($request) : [null, null];
        if ($pending === null || $invitation === null) {
            return redirect()->route('invitation.accept')->withErrors(['code' => 'The invitation expired or was used; ask for a new one.']);
        }
        if (($refusal = $this->refusal($request, $invitation)) !== null) {
            return redirect()->route('invitation.accept')->withErrors(['code' => $refusal]);
        }
        /** @var array{code: string} $data */
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $secret = Crypt::decryptString($pending['secret']);
        $step = Totp::verify($secret, trim($data['code']));
        if ($step === null) {
            return back()->withErrors(['code' => 'That code is not valid. Check that the phone shows the right time, and type the current code.']);
        }

        [$plain, $hashes] = RecoveryCodes::generate();
        $user = $this->createUser($invitation, $pending['name'], $pending['password'], [
            'two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashes,
            'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step,
        ]);
        $request->session()->forget(self::PENDING);

        return $this->finish($request, $invitation, $user, $plain);
    }

    /**
     * The invited person's account, in the transaction that marks the invitation accepted (single
     * use: only one request can). Null when it was used already or the address has an account.
     *
     * @param  array<string, mixed>  $twoFactor  the authenticator columns, or [] for password only
     */
    private function createUser(Invitation $invitation, string $name, string $passwordHash, array $twoFactor): ?User
    {
        return DB::transaction(function () use ($invitation, $name, $passwordHash, $twoFactor): ?User {
            $claimed = Invitation::query()->whereKey($invitation->id)->whereNull('accepted_at')->whereNull('revoked_at')
                ->where('expires_at', '>', now())->update(['accepted_at' => now()]);
            if ($claimed !== 1 || User::query()->whereRaw('lower(email) = ?', [$invitation->email])->exists()) {
                return null;
            }
            $user = User::query()->create([
                'name' => $name, 'email' => $invitation->email, 'password' => $passwordHash, 'is_admin' => $invitation->is_admin,
            ] + $twoFactor);
            if ($invitation->hosting_account_id !== null && $invitation->role !== null) {
                HostingAccount::query()->findOrFail($invitation->hosting_account_id)->users()->attach($user->id, ['role' => $invitation->role]);
            }
            Invitation::query()->whereKey($invitation->id)->update(['accepted_user_id' => $user->id]);

            return $user;
        });
    }

    /**
     * Sign the new user in; recovery codes (when an authenticator was linked) are shown once.
     *
     * @param  ?list<string>  $recoveryCodes
     */
    private function finish(Request $request, Invitation $invitation, ?User $user, ?array $recoveryCodes): RedirectResponse
    {
        if ($user === null) {
            AuditEvent::record('invitation:'.$invitation->email, 'panel.invitation.accept', 'refused');

            return redirect()->route('invitation.accept')->withErrors(['code' => 'This invitation was used already. Ask for a new one.']);
        }

        Auth::login($user);
        $request->session()->regenerate();
        if ($recoveryCodes !== null) {
            $request->session()->put(self::CODES, $recoveryCodes);
        }
        AuditEvent::record('invitation:'.$user->email, 'panel.invitation.accept', $recoveryCodes === null ? 'ok_password_only' : 'ok');
        $account = $invitation->account;
        Activity::log('account.invite', "{$user->email} accepted the invitation".($account ? " and joined {$account->name} as ".strtolower(HostingAccount::ROLES[$invitation->role] ?? '?') : '')
            .($user->is_admin ? ', as a platform administrator' : ''), account: $invitation->hosting_account_id);

        return redirect()->route($recoveryCodes === null ? 'dashboard' : 'setup.done');
    }

    /**
     * Why this request may not use the invitation, or null. On the public panel the address
     * Cloudflare Access verified must be the invited one; the account must not exist yet.
     */
    private function refusal(Request $request, Invitation $invitation): ?string
    {
        // Without Cloudflare Access (direct mode) the link itself is the proof: it works once.
        if (! PanelAccess::direct() && $request->server('CLOUDOPS_PUBLIC') === '1') {
            $email = $request->attributes->get(VerifyCloudflareAccess::EMAIL);
            if (! is_string($email) || $email !== mb_strtolower($invitation->email)) {
                AuditEvent::record('access:'.(is_string($email) ? $email : '?'), 'panel.invitation.accept', 'wrong_address');

                return "This invitation is for another address than the one you signed in to Cloudflare Access with. Open it while signed in as {$invitation->email}.";
            }
        }
        if (User::query()->whereRaw('lower(email) = ?', [mb_strtolower($invitation->email)])->exists()) {
            return 'This address already signs in to the panel: sign in instead.';
        }

        return null;
    }

    /**
     * @return array{0: ?array{invitation: int, name: string, password: string, secret: string, at: int}, 1: ?Invitation}
     */
    private function pending(Request $request): array
    {
        /** @var ?array{invitation: int, name: string, password: string, secret: string, at: int} $pending */
        $pending = $request->session()->get(self::PENDING);
        if ($pending === null || now()->getTimestamp() - $pending['at'] > self::PENDING_SECONDS) {
            return [null, null];
        }
        $invitation = Invitation::query()->find($pending['invitation']);

        return $invitation !== null && $invitation->isUsable() ? [$pending, $invitation] : [null, null];
    }
}
