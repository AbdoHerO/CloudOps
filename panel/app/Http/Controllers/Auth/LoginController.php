<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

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
 * Password, then a TOTP or recovery code: both are required for every web sign-in. Failures get
 * one generic message, and both steps are rate-limited per account as well as per address.
 */
final class LoginController
{
    private const PENDING = 'login.pending';

    private const PENDING_SECONDS = 300;

    public function show(Request $request): View|RedirectResponse
    {
        // First visit through Cloudflare Access by an owner address, no account yet: set it up.
        if (SetupController::ownerEmail($request) !== null) {
            return redirect()->route('setup');
        }

        return view('auth.login');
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
        if ($user === null || ! $valid || ! $user->hasTwoFactor()) {
            RateLimiter::hit($key, 300);
            AuditEvent::record('anonymous', 'panel.login', 'invalid_credentials');

            return $this->refuse('email', 'These credentials do not match.');
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, ['id' => $user->id, 'at' => now()->getTimestamp()]);

        return redirect()->route('login.two-factor');
    }

    public function showChallenge(Request $request): View|RedirectResponse
    {
        if ($this->pendingUser($request) === null) {
            return redirect()->route('login');
        }

        return view('auth.two-factor');
    }

    public function challenge(Request $request, TwoFactor $twoFactor): RedirectResponse
    {
        $user = $this->pendingUser($request);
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
        Auth::login($user);
        $request->session()->regenerate();
        AuditEvent::record('user:'.$user->id, 'panel.login', $kind === 'recovery' ? 'ok_recovery_code' : 'ok');
        Activity::log('auth.signin', $kind === 'recovery' ? 'Signed in with a recovery code' : 'Signed in');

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
