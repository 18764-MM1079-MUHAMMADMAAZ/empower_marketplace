<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Which Empower LMS session this browser holds, so it can be ended on purpose.
 *
 * IOMAD's front-channel logout (auth/iomadoidc/logout.php) only signs a user out when it is given
 * the session ID ("sid") that Marketplace sent with their sign-in (as session_state), so every LMS
 * sign-in gets one, remembered here in an encrypted Marketplace cookie. It survives a Marketplace
 * session ending, which is how v6 SR-07 works: if the browser's LMS session belongs to someone
 * else, "Go to LMS" ends it before signing the new person in.
 */
class LmsBrowserSession
{
    public const COOKIE = 'lms_session';

    /** Must fit IOMAD's 36-character sid column. */
    public const SID_LENGTH = 32;

    /** Days the cookie is kept: longer than any LMS session. */
    private const DAYS = 30;

    /** A new session ID for this sign-in, remembered for this browser. */
    public function start(User $user): string
    {
        // IOMAD stores it in auth_iomadoidc_token.sid, a 36-character column: longer IDs make the
        // LMS sign-in fail with "Error writing to database".
        $sid = Str::random(self::SID_LENGTH);

        Cookie::queue(Cookie::make(self::COOKIE, json_encode(['user' => $user->id, 'sid' => $sid]), self::DAYS * 24 * 60, secure: null, httpOnly: true, sameSite: 'lax'));

        return $sid;
    }

    /** @return array{user: int, sid: string}|null */
    public function current(Request $request): ?array
    {
        $data = json_decode((string) $request->cookie(self::COOKIE), true);

        return is_array($data) && isset($data['user'], $data['sid']) && is_string($data['sid']) ? ['user' => (int) $data['user'], 'sid' => $data['sid']] : null;
    }

    /** The browser's LMS session belongs to someone other than $user (SR-07). */
    public function belongsToSomeoneElse(Request $request, User $user): bool
    {
        $current = $this->current($request);

        return $current !== null && $current['user'] !== $user->id;
    }

    /** IOMAD's front-channel logout URL for the browser's LMS session, or null when there's none. */
    public function logoutUrl(Request $request): ?string
    {
        $current = $this->current($request);
        $base = config('oidc.moodle.frontchannel_logout_uri');

        if ($current === null || blank($base) || blank(config('oidc.moodle.client_id'))) {
            return null;
        }

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query(['sid' => $current['sid'], 'iss' => config('oidc.issuer')]);
    }

    public function forget(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));
    }
}
