<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\PanelAccess;
use App\Auth\TwoFactor;
use App\Models\AuditEvent;
use App\Models\User;
use App\Support\Activity;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Password, then a TOTP or recovery code: both are required for every web sign-in, unless the
 * owner turned the authenticator off for this server (CLOUDOPS_TWO_FACTOR=off: password only).
 * Failures get one generic message, and every step is rate-limited per account as well as per
 * address.
 */
final class LoginController
{
    private const PENDING = 'login.pending';

    private const PENDING_SECONDS = 300;

    public function show(Request $request): View|RedirectResponse
    {
        // No account yet and the setup is open to this request (an owner address through Access,
        // or a pending setup code without Access): set it up.
        if (SetupController::open($request)) {
            return redirect()->route('setup');
        }

        return view('auth.login', ['twoFactor' => PanelAccess::twoFactorRequired(), 'rememberDays' => PanelAccess::rememberDays()]);
    }

    public function login(Request $request): RedirectResponse
    {
        /** @var array{email: string, password: string} $data */
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        $key = 'login|'.Str::lower($data['email']);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            AuditEvent::record('anonymous', 'panel.login', 'throttled');

            return $this->refuse('email', 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.');
        }

        $user = User::query()->where('email', $data['email'])->first();
        // The hash check runs even for an unknown address, so timing does not reveal accounts.
        $valid = Hash::check($data['password'], $user->password ?? '$2y$12$'.str_repeat('a', 53));
        $twoFactor = PanelAccess::twoFactorRequired();
        if ($user === null || ! $valid || ($twoFactor && ! $user->hasTwoFactor())) {
            RateLimiter::hit($key, 300);
            AuditEvent::record('anonymous', 'panel.login', 'invalid_credentials');

            return $this->refuse('email', 'These credentials do not match.');
        }

        RateLimiter::clear($key);
        if (! $twoFactor) {
            // Password only (CLOUDOPS_TWO_FACTOR=off): signed in now.
            return $this->signIn($request, $user, 'password');
        }
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, ['id' => $user->id, 'at' => now()->getTimestamp()]);

        return redirect()->route('login.two-factor');
    }

    public function showChallenge(Request $request): View|RedirectResponse
    {
        if (! PanelAccess::twoFactorRequired() || $this->pendingUser($request) === null) {
            return redirect()->route('login');
        }

        return view('auth.two-factor', ['rememberDays' => PanelAccess::rememberDays()]);
    }

    public function challenge(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = PanelAccess::twoFactorRequired() ? $this->pendingUser($request) : null;
        if ($user === null) {
            return redirect()->route('login')->withErrors(['email' => 'Sign in again.']);
        }
        /** @var array{code: string} $data */
        $data = $request->validate(['code' => ['required', 'string', 'max:32']]);
        $key = 'two-factor|'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            AuditEvent::record('user:'.$user->id, 'panel.login', 'throttled_2fa');

            return $this->refuse('code', 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.');
        }

        $kind = $twoFactor->verify($user, $data['code']);
        if ($kind === null) {
            RateLimiter::hit($key, 900);
            AuditEvent::record('user:'.$user->id, 'panel.login', 'invalid_2fa');
            Activity::log('auth.failed', "A wrong authenticator code for {$user->email}", null, 'failed');

            return $this->refuse('code', 'That code is not valid.');
        }

        RateLimiter::clear($key);
        $request->session()->forget(self::PENDING);

        return $this->signIn($request, $user, $kind);
    }

    /**
     * Sign the user in. "Remember this device": this browser stays signed in for the configured
     * days (a remember cookie, Secure and HttpOnly like the session's). Signing out forgets every
     * remembered device of the account.
     *
     * @param  string  $kind  'totp', 'recovery' or 'password' (password only, no authenticator asked)
     */
    private function signIn(Request $request, User $user, string $kind): RedirectResponse
    {
        $days = PanelAccess::rememberDays();
        $remember = $days > 0 && $request->boolean('remember');
        if ($remember) {
            Auth::guard('web')->setRememberDuration($days * 24 * 60);
        }
        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $outcome = match ($kind) {
            'recovery' => 'ok_recovery_code',
            'password' => 'ok_password_only',
            default => 'ok',
        };
        AuditEvent::record('user:'.$user->id, 'panel.login', $outcome.($remember ? '_remembered' : ''));
        Activity::log('auth.signin', ($kind === 'recovery' ? 'Signed in with a recovery code' : 'Signed in')
            .($remember ? " (this device remembered for {$days} days)" : ''));

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $id = Auth::id();
        Activity::log('auth.signout', 'Signed out');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        AuditEvent::record('user:'.$id, 'panel.logout', 'ok');

        return redirect()->route('login');
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING);
        if (! is_array($pending) || ! is_int($pending['id'] ?? null) || ! is_int($pending['at'] ?? null)
            || now()->getTimestamp() - $pending['at'] > self::PENDING_SECONDS) {
            return null;
        }

        return User::query()->find($pending['id']);
    }

    private function refuse(string $field, string $message): RedirectResponse
    {
        return back()->withErrors([$field => $message])->onlyInput('email');
    }
}
