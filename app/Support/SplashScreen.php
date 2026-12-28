<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * The welcome video shown once, the first time someone opens the Marketplace. A visitor is
 * remembered by a cookie; a signed-in client also on their user, so another device doesn't repeat it.
 */
class SplashScreen
{
    /** Not encrypted (bootstrap/app.php): the page's script reads it too, for pages the browser kept. */
    public const COOKIE = 'splash_seen';

    /** 400 days: the longest a browser keeps a cookie. */
    public const COOKIE_MINUTES = 400 * 24 * 60;

    /** Where someone arrives; not in the middle of a task such as a password reset or the LMS setup. */
    private const ROUTES = ['home', 'login', 'register', 'portal', 'account'];

    public static function shouldShow(Request $request): bool
    {
        if (! $request->routeIs(...self::ROUTES)) {
            return false;
        }

        $user = $request->user();

        if ($user?->isAdmin() || $user?->splash_seen_at !== null) {
            return false;
        }

        if ($request->cookie(self::COOKIE) === null) {
            return true;
        }

        // Seen as a visitor before signing in: now it's known for their account too.
        if ($user !== null) {
            self::markSeen($user);
        }

        return false;
    }

    public static function markSeen(User $user): void
    {
        User::whereKey($user->id)->whereNull('splash_seen_at')->toBase()->update(['splash_seen_at' => now()]);
    }
}
