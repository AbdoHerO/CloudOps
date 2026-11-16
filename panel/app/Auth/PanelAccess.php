<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * How browsers reach the public panel site (panel.<domain>):
 *
 *  - "cloudflare" (default): behind Cloudflare Access. Every request must carry a valid Access
 *    token (VerifyCloudflareAccess), the owner account is created by an address Access verified,
 *    and an invitation is accepted only by the address Access verified.
 *  - "direct": no Cloudflare Access. The panel's own sign-in (password + authenticator code) is
 *    the gate; Nginx lets only Cloudflare's addresses reach the site (the hostname stays proxied),
 *    the owner account is created with a one-time setup code issued on the server
 *    (cloudops:setup-code), and an invitation link works by itself, once.
 *
 * Any other value means "cloudflare": an unknown setting never opens the panel.
 */
final class PanelAccess
{
    public const CLOUDFLARE = 'cloudflare';

    public const DIRECT = 'direct';

    /** The longest "remember this device" period the panel accepts, in days. */
    public const MAX_REMEMBER_DAYS = 90;

    public static function mode(): string
    {
        return config('cloudops.access.mode') === self::DIRECT ? self::DIRECT : self::CLOUDFLARE;
    }

    public static function direct(): bool
    {
        return self::mode() === self::DIRECT;
    }

    /**
     * Whether signing in needs an authenticator code after the password (CLOUDOPS_TWO_FACTOR).
     * Only the exact value "off" turns it off: the owner's choice on a server where the password
     * alone protects the panel. Accounts are then created without an authenticator.
     */
    public static function twoFactorRequired(): bool
    {
        return config('cloudops.access.two_factor') !== 'off';
    }

    /**
     * How long a browser may stay signed in after "Remember this device" (days); 0: never offered.
     */
    public static function rememberDays(): int
    {
        return max(0, min(self::MAX_REMEMBER_DAYS, (int) config('cloudops.access.remember_days', 0)));
    }
}
