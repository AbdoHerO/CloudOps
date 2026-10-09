<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Auth\QrSvg;
use App\Auth\RecoveryCodes;
use App\Auth\SecretGenerator;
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
use Illuminate\Support\HtmlString;

/**
 * The owner account, created in the browser once: password, then an authenticator app (QR code)
 * confirmed with a code, then recovery codes shown once. Only while no account exists, and only
 * for a request that came through Cloudflare Access with an email listed in
 * CLOUDOPS_OWNER_EMAILS: the account takes that verified email. Everything else answers 404,
 * so the page does not exist for anyone else, and never on the loopback site.
 */
final class SetupController
{
    private const PENDING = 'setup.pending';

    private const PENDING_SECONDS = 900;

    private const CODES = 'setup.recovery_codes';

    /**
     * The verified Access email when the browser setup is open to this request, else null.
     */
    public static function ownerEmail(Request $request): ?string
    {
        $email = $request->attributes->get(VerifyCloudflareAccess::EMAIL);
        /** @var list<string> $allowed */
        $allowed = config('cloudops.access.owner_emails', []);
        if (! is_string($email) || ! in_array($email, $allowed, true) || User::query()->exists()) {
            return null;
        }

        return $email;
    }

    public function show(Request $request): View
    {
        return view('auth.setup', ['email' => $this->email($request)]);
    }

    public function store(Request $request, SecretGenerator $secrets): RedirectResponse
    {
        $email = $this->email($request);
        /** @var array{name: string, password: string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'min:16', 'max:1024', 'confirmed'],
        ], ['password.min' => 'Use at least 16 characters (a passphrase of several words is easiest).']);
        $request->session()->regenerate();
        $request->session()->put(self::PENDING, [
            'email' => $email, 'name' => $data['name'], 'password' => Hash::make($data['password']),
            'secret' => Crypt::encryptString($secrets->totpSecret()), 'at' => now()->getTimestamp(),
        ]);

        return redirect()->route('setup.two-factor');
    }

    public function showTwoFactor(Request $request): View|RedirectResponse
    {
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
        $pending = $this->pending($request);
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
        $user = Cache::lock('cloudops.owner.setup', 15)->block(10, function () use ($pending, $secret, $step, $hashes): ?User {
            return DB::transaction(function () use ($pending, $secret, $step, $hashes): ?User {
                if (User::query()->exists()) {
                    return null;
                }

                // The first account runs the server (administrator) and owns the first hosting account.
                $user = User::query()->create([
                    'name' => $pending['name'], 'email' => $pending['email'], 'password' => $pending['password'],
                    'two_factor_secret' => $secret, 'two_factor_recovery_codes' => $hashes,
                    'two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step, 'is_admin' => true,
                ]);
                HostingAccount::main()->users()->attach($user->id, ['role' => 'owner']);

                return $user;
            });
        });
        $request->session()->forget(self::PENDING);
        if ($user === null) {
            abort(404);
        }

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(self::CODES, $plain);
        AuditEvent::record('access:'.$user->email, 'panel.owner.setup', 'ok');
        Activity::log('auth.setup', "Created the owner account {$user->email}");

        return redirect()->route('setup.done');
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

    private function email(Request $request): string
    {
        $email = self::ownerEmail($request);
        if ($email === null) {
            abort(404);
        }

        return $email;
    }

    /**
     * @return ?array{email: string, name: string, password: string, secret: string, at: int}
     */
    private function pending(Request $request): ?array
    {
        $email = $this->email($request);
        /** @var ?array{email: string, name: string, password: string, secret: string, at: int} $pending */
        $pending = $request->session()->get(self::PENDING);
        if ($pending === null || $pending['email'] !== $email || now()->getTimestamp() - $pending['at'] > self::PENDING_SECONDS) {
            return null;
        }

        return $pending;
    }
}
