<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\LmsSignin;
use App\Models\User;
use App\Services\LmsBrowserSession;
use App\Services\LmsOnboarding;
use App\Services\OidcTokenIssuer;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Marketplace as the OpenID Connect provider for the Empower LMS (Moodle's IOMAD "OpenID Connect"
 * plugin). Authorization code flow only, with a single confidential client configured in
 * config/oidc.php. See changes/Empower Marketplace to LMS SSO & Account Provisioning 1.pdf §5.
 */
class OidcController extends Controller
{
    public function __construct(private OidcTokenIssuer $issuer) {}

    /** The "Go to LMS" button. Paid clients go to Moodle, which bounces them through authorize()
     *  and back signed in; everyone else is sent to the packages to buy one. */
    public function launch(Request $request): RedirectResponse|View
    {
        if (! $request->user()->hasLmsAccess()) {
            if ($request->user()->lms_blocked_at !== null) {
                LmsSignin::record($request->user(), LmsSignin::FROM_MARKETPLACE, false, $request);
            }

            return redirect()->to(route('home').'#pricing')
                ->with('toast', $request->user()->lmsLockedMessage().'.')
                ->with('toast_type', 'error');
        }

        // First time in this practice: confirm it and pick a role first (v6 PF-01 step 5).
        if (! app(LmsOnboarding::class)->isReady($request->user())) {
            return redirect()->route('lms.setup');
        }

        // v6 SR-07: this browser is still signed in to the LMS as someone else. End that session
        // first, or the LMS would carry on as them.
        $browser = app(LmsBrowserSession::class);

        if ($browser->belongsToSomeoneElse($request, $request->user()) && ($logoutUrl = $browser->logoutUrl($request))) {
            $browser->forget();

            return view('auth.lms-logout', ['logoutUrl' => $logoutUrl, 'next' => config('oidc.moodle.launch_url'), 'message' => 'Opening the Empower LMS…']);
        }

        // authorize() logs the sign-in itself; this tells it the person came from the Marketplace button.
        session(['lms_opened_from' => LmsSignin::FROM_MARKETPLACE]);

        return redirect()->away(config('oidc.moodle.launch_url'));
    }

    public function discovery(): JsonResponse
    {
        $issuer = config('oidc.issuer');

        return response()->json([
            'issuer' => $issuer,
            'authorization_endpoint' => route('oidc.authorize'),
            'token_endpoint' => route('oidc.token'),
            'userinfo_endpoint' => route('oidc.userinfo'),
            'jwks_uri' => route('oidc.jwks'),
            'end_session_endpoint' => route('oidc.logout'),
            'frontchannel_logout_supported' => true,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'scopes_supported' => ['openid', 'profile', 'email'],
            'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
            'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat', 'auth_time', 'nonce', 'name', 'given_name', 'family_name', 'preferred_username', 'upn', 'unique_name', 'email', 'email_verified'],
        ]);
    }

    public function jwks(): JsonResponse
    {
        return response()->json($this->issuer->jwks());
    }

    public function authorize(Request $request): RedirectResponse
    {
        $client = config('oidc.moodle');

        // An unknown client or redirect URI is never redirected to — that would be an open redirect.
        abort_if(
            blank($client['client_id'])
                || $request->query('client_id') !== $client['client_id']
                || $request->query('redirect_uri') !== $client['redirect_uri'],
            400,
            'Unknown OpenID Connect client or redirect URI.',
        );

        $state = $request->query('state');

        if ($request->query('response_type') !== 'code') {
            return $this->errorRedirect('unsupported_response_type', $state);
        }

        if (! in_array('openid', explode(' ', (string) $request->query('scope')), true)) {
            return $this->errorRedirect('invalid_scope', $state);
        }

        $user = $request->user();

        if (! $user) {
            if ($request->query('prompt') === 'none') {
                return $this->errorRedirect('login_required', $state);
            }

            // The login form sends the client back here once they've signed in.
            // Timed: a sign-in started from the LMS long ago (and abandoned) must not send a later,
            // ordinary Marketplace sign-in off to the LMS.
            session(['oidc_authorize_url' => $request->fullUrl(), 'oidc_authorize_at' => now()->timestamp]);

            return redirect()->route('login');
        }

        if (! $user->hasLmsAccess()) {
            // Silent sign-in (prompt=none: someone opened the LMS directly). Without LMS access here
            // (an Empower admin, an Essential client) the LMS shows its own login form instead.
            if ($request->query('prompt') === 'none') {
                return $this->errorRedirect('login_required', $state);
            }

            if ($user->lms_blocked_at !== null) {
                LmsSignin::record($user, session('lms_opened_from', LmsSignin::FROM_LMS), false, $request);
            }

            return redirect()->to(route('home').'#pricing')
                ->with('toast', $request->user()->lmsLockedMessage().'.')
                ->with('toast_type', 'error');
        }

        // Signing in from the LMS itself before picking a role: the role screen comes first, then
        // this sign-in carries on (otherwise the LMS would make an account outside any practice).
        if (! app(LmsOnboarding::class)->isReady($user)) {
            session(['lms_setup_return_url' => $request->fullUrl()]);

            return redirect()->route('lms.setup');
        }

        $code = Str::random(64);

        $this->tokens()->put($this->codeKey($code), [
            'user_id' => $user->id,
            'client_id' => $client['client_id'],
            'redirect_uri' => $client['redirect_uri'],
            'nonce' => $request->query('nonce'),
            'auth_time' => time(),
        ], (int) config('oidc.code_ttl'));

        ActivityLog::record('lms.sso_login', 'Signed in to the Empower LMS via Marketplace single sign-on.', user: $user);
        LmsSignin::record($user, session()->pull('lms_opened_from', LmsSignin::FROM_LMS), true, $request);

        // session_state: the LMS keeps it as this session's ID, which its logout page needs.
        $sid = app(LmsBrowserSession::class)->start($user);

        return redirect()->away($this->withQuery($client['redirect_uri'], array_filter(['code' => $code, 'state' => $state, 'session_state' => $sid])));
    }

    public function token(Request $request): JsonResponse
    {
        $client = config('oidc.moodle');

        // client_secret_basic (Authorization header) or client_secret_post (form fields).
        $clientId = $request->getUser() !== null ? urldecode($request->getUser()) : (string) $request->input('client_id');
        $clientSecret = $request->getUser() !== null ? urldecode((string) $request->getPassword()) : (string) $request->input('client_secret');

        if (blank($client['client_id']) || blank($client['client_secret'])
            || ! hash_equals((string) $client['client_id'], $clientId)
            || ! hash_equals((string) $client['client_secret'], $clientSecret)) {
            return $this->tokenError('invalid_client', 'client id or secret does not match OIDC_MOODLE_CLIENT_ID / OIDC_MOODLE_CLIENT_SECRET', 401);
        }

        return match ($request->input('grant_type')) {
            'authorization_code' => $this->exchangeCode($request, $clientId),
            'refresh_token' => $this->refresh($request, $clientId),
            default => $this->tokenError('unsupported_grant_type', 'grant_type '.json_encode($request->input('grant_type'))),
        };
    }

    private function exchangeCode(Request $request, string $clientId): JsonResponse
    {
        // pull() makes the code single use: a replayed code finds nothing.
        $grant = $this->tokens()->pull($this->codeKey((string) $request->input('code')));

        if (! $grant) {
            return $this->tokenError('invalid_grant', 'code unknown, expired or already used');
        }

        if ($grant['client_id'] !== $clientId || $grant['redirect_uri'] !== $request->input('redirect_uri')) {
            return $this->tokenError('invalid_grant', 'redirect_uri '.json_encode($request->input('redirect_uri')).' does not match '.json_encode($grant['redirect_uri']));
        }

        return $this->issueTokens(User::find($grant['user_id']), $clientId, $grant['nonce'], $grant['auth_time']);
    }

    /** The Moodle plugin insists on a refresh_token in the token reply and may later use it, so it's
     *  supported: single use (rotated), and refused once the client has lost LMS access. */
    private function refresh(Request $request, string $clientId): JsonResponse
    {
        $grant = $this->tokens()->pull($this->refreshTokenKey((string) $request->input('refresh_token')));

        if (! $grant || $grant['client_id'] !== $clientId) {
            return $this->tokenError('invalid_grant', 'refresh token unknown, expired or already used');
        }

        return $this->issueTokens(User::find($grant['user_id']), $clientId, null, $grant['auth_time']);
    }

    private function issueTokens(?User $user, string $clientId, ?string $nonce, int $authTime): JsonResponse
    {
        if (! $user?->hasLmsAccess()) {
            return $this->tokenError('invalid_grant', 'user #'.($user?->id ?? '?').' has no LMS access');
        }

        $accessToken = Str::random(64);
        $refreshToken = Str::random(64);
        $this->tokens()->put($this->accessTokenKey($accessToken), $user->id, (int) config('oidc.access_token_ttl'));
        $this->tokens()->put($this->refreshTokenKey($refreshToken), ['user_id' => $user->id, 'client_id' => $clientId, 'auth_time' => $authTime], (int) config('oidc.refresh_token_ttl'));

        return response()->json([
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => (int) config('oidc.access_token_ttl'),
            'refresh_token' => $refreshToken,
            'scope' => 'openid profile email',
            'id_token' => $this->issuer->idToken($user, $clientId, $nonce, $authTime),
        ])->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    public function userinfo(Request $request): JsonResponse
    {
        $userId = $request->bearerToken() ? $this->tokens()->get($this->accessTokenKey($request->bearerToken())) : null;
        $user = $userId ? User::find($userId) : null;

        // A token issued before the login was turned off (or the practice suspended) stops working.
        if (! $user || $user->signInBlockMessage() !== null) {
            return response()->json(['error' => 'invalid_token'], 401)
                ->header('WWW-Authenticate', 'Bearer error="invalid_token"');
        }

        return response()->json($this->issuer->claimsFor($user));
    }

    /** End-session endpoint: Moodle's "Single Sign Out" sends the browser here when the user logs
     *  out of the LMS, so they're signed out of Marketplace too. */
    /**
     * Sign-out started by the LMS. A plain link to this address must not be able to sign a client
     * out of Marketplace, so it acts at once only when the LMS proves who is leaving (the ID token
     * we issued, sent back as id_token_hint) or when nobody is signed in here. Otherwise the client
     * is asked to confirm, and the confirmation is a POST with the session's CSRF token.
     */
    public function logout(Request $request, OidcTokenIssuer $issuer): RedirectResponse|View
    {
        if ($request->isMethod('get') && Auth::check() && ! $this->leavingUserIsProven($request, $issuer)) {
            return view('auth.oidc-logout-confirm', ['target' => (string) $request->query('post_logout_redirect_uri')]);
        }

        // The LMS session has just ended there: nothing left to end from here.
        app(LmsBrowserSession::class)->forget();

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $target = (string) $request->input('post_logout_redirect_uri');

        // Only ever return to the LMS itself (trailing slash stops lookalike hosts).
        if ($target !== '' && str_starts_with($target, config('oidc.moodle.base_url').'/')) {
            return redirect()->away($target);
        }

        // Logged out from the LMS: the Marketplace login page, to sign in again.
        return redirect()->route('login');
    }

    private function leavingUserIsProven(Request $request, OidcTokenIssuer $issuer): bool
    {
        $hint = (string) $request->query('id_token_hint');

        try {
            $claims = $hint !== '' ? $issuer->verifiedClaims($hint) : null;
        } catch (\Throwable) {
            $claims = null;
        }

        return $claims !== null
            && (string) ($claims['sub'] ?? '') === (string) Auth::id()
            && ($claims['aud'] ?? null) === config('oidc.moodle.client_id');
    }

    private function errorRedirect(string $error, ?string $state): RedirectResponse
    {
        return redirect()->away($this->withQuery(config('oidc.moodle.redirect_uri'), array_filter(['error' => $error, 'state' => $state])));
    }

    /** Logged because the Moodle plugin hides the real reason behind its own crash ("Using $this
     *  when not in object context") — storage/logs/laravel.log is where to look. */
    private function tokenError(string $error, string $reason, int $status = 400): JsonResponse
    {
        Log::warning("OIDC token request refused ({$error}): {$reason}", ['ip' => request()->ip()]);

        return response()->json(['error' => $error], $status)->withHeaders(['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /** @param  array<string, string>  $params */
    private function withQuery(string $url, array $params): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').http_build_query($params);
    }

    /** The durable cache store: tokens issued to the LMS must survive a deploy that clears the cache. */
    private function tokens(): Repository
    {
        return Cache::store(config('cache.durable'));
    }

    private function codeKey(string $code): string
    {
        return 'oidc:code:'.hash('sha256', $code);
    }

    private function refreshTokenKey(string $token): string
    {
        return 'oidc:refresh_token:'.hash('sha256', $token);
    }

    private function accessTokenKey(string $token): string
    {
        return 'oidc:access_token:'.hash('sha256', $token);
    }
}
