<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\PanelAccess;
use App\Auth\QrSvg;
use App\Auth\RecoveryCodes;
use App\Auth\SecretGenerator;
use App\Auth\SetupCode;
use App\Auth\Totp;
use App\Http\Middleware\VerifyCloudflareAccess;
use App\Models\AuditEvent;
use App\Models\HostingAccount;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;

/**
 * The owner account, created in the browser once: password, then an authenticator app (QR code)
 * confirmed with a code, then recovery codes shown once. Only while no account exists, only on the
 * public site, and only for someone who proves they own the server:
 *
 *  - behind Cloudflare Access (default): the request came through Access with an email listed in
 *    CLOUDOPS_OWNER_EMAILS, and the account takes that verified email;
 *  - without Access (CLOUDOPS_ACCESS_MODE=direct): the person types an email listed in
 *    CLOUDOPS_OWNER_EMAILS and the one-time setup code issued on the server (cloudops:setup-code).
 *
 * Everything else answers 404, so the page does not exist for anyone else, and never on the
 * loopback site.
 */
final class SetupController
{
    private const PENDING = 'setup.pending';

    private const PENDING_SECONDS = 900;

    private const CODES = 'setup.recovery_codes';

    /** Wrong setup codes allowed before the setup waits (whoever sends them). */
    private const CODE_ATTEMPTS = 5;

    private const CODE_LOCK_SECONDS = 900;

    /**
     * The verified Access email when the browser setup is open to this request, else null.
     */
    public static function ownerEmail(Request $request): ?string
    {
        if (PanelAccess::direct()) {
            return null;
        }
        $email = $request->attributes->get(VerifyCloudflareAccess::EMAIL);
        if (! is_string($email) || ! in_array($email, self::owners(), true) || User::query()->exists()) {
            return null;
        }

        return $email;
    }

    /**
     * Whether this request may see the setup (else every setup page answers 404).
     */
    public static function open(Request $request): bool
    {
        if (! PanelAccess::direct()) {
            return self::ownerEmail($request) !== null;
        }

        return $request->server('CLOUDOPS_PUBLIC') === '1' && self::owners() !== []
            && SetupCode::pending() && ! User::query()->exists();
    }

    public function show(Request $request): View
    {
        $this->ensureOpen($request);

        return view('auth.setup', ['direct' => PanelAccess::direct(), 'email' => self::ownerEmail($request),
            'twoFactor' => PanelAccess::twoFactorRequired()]);
    }

    public function store(Request $request, SecretGenerator $secrets): RedirectResponse
    {
        $this->ensureOpen($request);
        $rules = [
            'name' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'min:16', 'max:1024', 'confirmed'],
        ];
        if (PanelAccess::direct()) {
            $rules += ['email' => ['required', 'string', 'email', 'max:255'], 'setup_code' => ['required', 'string', 'max:64']];
        }
        /** @var array{name: string, password: string, email?: string, setup_code?: string} $data */
        $data = $request->validate($rules, ['password.min' => 'Use at least 16 characters (a passphrase of several words is easiest).']);

        if (PanelAccess::direct()) {
            $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
            if (($refusal = $this->checkSetupCode($email, (string) ($data['setup_code'] ?? ''))) !== null) {
                return back()->withInput($request->only('name', 'email'))->withErrors(['setup_code' => $refusal]);
            }
        } else {
            $email = (string) self::ownerEmail($request);
        }

        if (! PanelAccess::twoFactorRequired()) {
            // Password only (CLOUDOPS_TWO_FACTOR=off): the account is created now, with no authenticator.
            $user = $this->createOwner(['email' => $email, 'name' => $data['name'], 'password' => Hash::make($data['password'])], []);

            return $this->finish($request, $user, null);
        }

        $request->session()->regenerate();
        $request->session()->put(self::PENDING, [
            'email' => $email, 'name' => $data['name'], 'password' => Hash::make($data['password']),
            'secret' => Crypt::encryptString($secrets->totpSecret()), 'at' => now()->getTimestamp(),
        ]);

        return redirect()->route('setup.two-factor');
    }

    public function showTwoFactor(Request $request): View|RedirectResponse
    {
        if (! PanelAccess::twoFactorRequired()) {
            return redirect()->route('setup');
        }
        $pending = $this->pending($request);
        if ($pending === null) {
            return redirect()->route('setup');
        }
        $secret = Crypt::decryptString($pending['secret']);
        $uri = Totp::uri('CloudOps', $pending['email'], $secret);

        return view('auth.setup-two-factor', [
            'email' => $pending['email'],
            'qr' => new HtmlString(QrSvg::render($uri)),
            'secret' => trim(chunk_split($secret, 4, ' ')),
        ]);
    }

    public function confirmTwoFactor(Request $request): RedirectResponse
    {
        $pending = PanelAccess::twoFactorRequired() ? $this->pending($request) : null;
        if ($pending === null) {
            return redirect()->route('setup')->withErrors(['password' => 'The setup expired; start again.']);
        }
        /** @var array{code: string} $data */
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $secret = Crypt::decryptString($pending['secret']);
        $step = Totp::verify($secret, trim($data['code']));
        if ($step === null) {
            return back()->withErrors(['code' => 'That code is not valid. Check that the phone shows the right time, and type the current code.']);
        }

        [$plain, $hashes] = RecoveryCodes::generate();
        $user = $this->createOwner($pending, [
            'two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashes,
            'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step,
        ]);
        $request->session()->forget(self::PENDING);

        return $this->finish($request, $user, $plain);
    }

    /**
     * The first account, under a lock so only one can be created: it runs the server
     * (administrator) and owns the first hosting account. Null when an account exists already.
     *
     * @param  array{email: string, name: string, password: string}  $owner
     * @param  array<string, mixed>  $twoFactor  the authenticator columns, or [] for password only
     */
    private function createOwner(array $owner, array $twoFactor): ?User
    {
        return Cache::lock('cloudops.owner.setup', 15)->block(10, function () use ($owner, $twoFactor): ?User {
            return DB::transaction(function () use ($owner, $twoFactor): ?User {
                if (User::query()->exists()) {
                    return null;
                }
                $user = User::query()->create([
                    'name' => $owner['name'], 'email' => $owner['email'], 'password' => $owner['password'], 'is_admin' => true,
                ] + $twoFactor);
                HostingAccount::main()->users()->attach($user->id, ['role' => 'owner']);

                return $user;
            });
        });
    }

    /**
     * Sign the new owner in; recovery codes (when an authenticator was linked) are shown once.
     *
     * @param  ?list<string>  $recoveryCodes
     */
    private function finish(Request $request, ?User $user, ?array $recoveryCodes): RedirectResponse
    {
        if ($user === null) {
            abort(404);
        }
        SetupCode::forget(); // works once

        Auth::login($user);
        $request->session()->regenerate();
        if ($recoveryCodes !== null) {
            $request->session()->put(self::CODES, $recoveryCodes);
        }
        AuditEvent::record((PanelAccess::direct() ? 'setup-code:' : 'access:').$user->email, 'panel.owner.setup', $recoveryCodes === null ? 'ok_password_only' : 'ok');
        Activity::log('auth.setup', "Created the owner account {$user->email}".($recoveryCodes === null ? ' (password only, no authenticator)' : ''));

        return redirect()->route($recoveryCodes === null ? 'dashboard' : 'setup.done');
    }

    public function done(Request $request): View|RedirectResponse
    {
        /** @var ?list<string> $codes */
        $codes = $request->session()->pull(self::CODES);
        if ($codes === null) {
            return redirect()->route('dashboard');
        }

        return view('auth.setup-done', ['codes' => $codes]);
    }

    /**
     * @return list<string>
     */
    private static function owners(): array
    {
        /** @var list<string> $owners */
        $owners = config('cloudops.access.owner_emails', []);

        return $owners;
    }

    private function ensureOpen(Request $request): void
    {
        if (! self::open($request)) {
            abort(404);
        }
    }

    /**
     * Why the typed email and setup code do not open the setup (direct mode), or null. Wrong codes
     * are limited for everyone together, so guessing is pointless; an unknown email and a wrong
     * code get the same answer.
     */
    private function checkSetupCode(string $email, string $code): ?string
    {
        $key = 'setup-code';
        if (RateLimiter::tooManyAttempts($key, self::CODE_ATTEMPTS)) {
            AuditEvent::record('anonymous', 'panel.owner.setup', 'throttled');

            return 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.';
        }
        if (! in_array($email, self::owners(), true) || ! SetupCode::matches($code)) {
            RateLimiter::hit($key, self::CODE_LOCK_SECONDS);
            AuditEvent::record('anonymous', 'panel.owner.setup', 'invalid_code');

            return 'This email and setup code do not open the setup. Check both; a new code can be issued on the server.';
        }
        RateLimiter::clear($key);

        return null;
    }

    /**
     * @return ?array{email: string, name: string, password: string, secret: string, at: int}
     */
    private function pending(Request $request): ?array
    {
        $this->ensureOpen($request);
        /** @var ?array{email: string, name: string, password: string, secret: string, at: int} $pending */
        $pending = $request->session()->get(self::PENDING);
        if ($pending === null || now()->getTimestamp() - $pending['at'] > self::PENDING_SECONDS) {
            return null;
        }
        // Behind Access, the pending account must still be the address Access verifies now.
        if (! PanelAccess::direct() && $pending['email'] !== self::ownerEmail($request)) {
            return null;
        }

        return $pending;
    }
}
