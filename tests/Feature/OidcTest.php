<?php

namespace Tests\Feature;

use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\LmsBrowserSession;
use App\Services\OidcTokenIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OidcTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = 'empower-lms';

    private const SECRET = 'test-secret';

    private const REDIRECT = 'https://lms.test/auth/iomadoidc/';

    private string $keyDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyDir = sys_get_temp_dir().'/oidc-test-'.uniqid();
        mkdir($this->keyDir);
        $keys = OidcTokenIssuer::generateKeyPair();
        file_put_contents($this->keyDir.'/private.key', $keys['private']);
        file_put_contents($this->keyDir.'/public.key', $keys['public']);

        config([
            'oidc.issuer' => 'https://marketplace.test',
            'oidc.private_key_path' => $this->keyDir.'/private.key',
            'oidc.public_key_path' => $this->keyDir.'/public.key',
            'oidc.moodle.client_id' => self::CLIENT_ID,
            'oidc.moodle.client_secret' => self::SECRET,
            'oidc.moodle.base_url' => 'https://lms.test',
            'oidc.moodle.redirect_uri' => self::REDIRECT,
            'oidc.moodle.frontchannel_logout_uri' => 'https://lms.test/auth/iomadoidc/logout.php',
            'oidc.moodle.launch_url' => 'https://lms.test/my/',
        ]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->keyDir.'/*'));
        rmdir($this->keyDir);

        parent::tearDown();
    }

    /** A client with an order for $slug. $setUp: they already picked their role on the LMS role
     *  screen, so sign-in goes straight through (LMS practice onboarding). */
    private function clientWith(string $slug, PaymentStatus $payment = PaymentStatus::Paid, OrderStatus $status = OrderStatus::Paid, bool $setUp = true): User
    {
        $user = User::factory()->create(['name' => 'Jane Q Provider', 'email' => 'Jane'.uniqid().'@Practice.com']);
        $practice = Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::where('slug', $slug)->first() ?? Package::factory()->create(['slug' => $slug, 'is_active' => true]);
        Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => $payment, 'status' => $status]);

        if ($setUp) {
            $lmsPractice = LmsPractice::create(['source' => 'marketplace', 'external_practice_id' => (string) $practice->id, 'company_code' => 'MP-'.$practice->id, 'name' => 'Practice']);
            LmsMembership::create(['user_id' => $user->id, 'lms_practice_id' => $lmsPractice->id, 'role' => LmsRole::Provider, 'joined_at' => now()]);
        }

        return $user;
    }

    /** @param  array<string, string>  $overrides */
    private function authorizeUrl(array $overrides = []): string
    {
        return route('oidc.authorize', $overrides + [
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'openid profile email',
            'state' => 'xyz',
            'nonce' => 'n-123',
        ]);
    }

    private function codeFor(User $user): string
    {
        $location = $this->actingAs($user)->get($this->authorizeUrl())->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        return $query['code'];
    }

    /** @return array<string, mixed> */
    private function decodeAndVerify(string $jwt): array
    {
        [$header, $payload, $signature] = explode('.', $jwt);
        $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));

        $this->assertSame(1, openssl_verify("{$header}.{$payload}", $decode($signature), file_get_contents($this->keyDir.'/public.key'), OPENSSL_ALGO_SHA256));

        return json_decode($decode($payload), true);
    }

    public function test_access_follows_paid_lms_packages_only(): void
    {
        $this->assertTrue($this->clientWith('professional')->hasLmsAccess());
        $this->assertTrue($this->clientWith('advanced', PaymentStatus::Trialing)->hasLmsAccess());
        $this->assertFalse($this->clientWith('essential')->hasLmsAccess());
        $this->assertFalse($this->clientWith('complete', PaymentStatus::Pending, OrderStatus::PendingPayment)->hasLmsAccess());
        $this->assertFalse($this->clientWith('professional', PaymentStatus::Paid, OrderStatus::Cancelled)->hasLmsAccess());
        $this->assertFalse(User::factory()->create(['role' => UserRole::Admin])->hasLmsAccess());
    }

    public function test_discovery_and_jwks_describe_the_provider(): void
    {
        $this->getJson('/.well-known/openid-configuration')
            ->assertOk()
            ->assertJsonPath('issuer', 'https://marketplace.test')
            ->assertJsonPath('authorization_endpoint', route('oidc.authorize'))
            ->assertJsonPath('token_endpoint', route('oidc.token'));

        $this->getJson(route('oidc.jwks'))->assertOk()->assertJsonPath('keys.0.alg', 'RS256');
    }

    public function test_an_unknown_client_or_redirect_uri_is_refused_without_redirecting(): void
    {
        $user = $this->clientWith('professional');

        $this->actingAs($user)->get($this->authorizeUrl(['client_id' => 'someone-else']))->assertStatus(400);
        $this->actingAs($user)->get($this->authorizeUrl(['redirect_uri' => 'https://evil.test/cb']))->assertStatus(400);
    }

    public function test_a_guest_is_sent_to_login_and_resumed_afterwards(): void
    {
        $this->get($this->authorizeUrl())->assertRedirect(route('login'));
        $resumeUrl = session('oidc_authorize_url');
        $this->assertStringStartsWith(route('oidc.authorize').'?', $resumeUrl);
        $this->assertStringContainsString('nonce=n-123', $resumeUrl);

        $user = $this->clientWith('professional');
        $user->update(['password' => 'secret-password']);

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'secret-password')
            ->call('login')
            ->assertRedirect($resumeUrl);
    }

    public function test_an_old_abandoned_lms_sign_in_does_not_send_a_later_marketplace_sign_in_to_the_lms(): void
    {
        $this->get($this->authorizeUrl())->assertRedirect(route('login'));
        $this->travel(16)->minutes();

        $user = $this->clientWith('professional');
        $user->update(['password' => 'secret-password']);

        $redirect = Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'secret-password')
            ->call('login')
            ->effects['redirect'] ?? null;

        $this->assertNotNull($redirect);
        $this->assertStringStartsNotWith(route('oidc.authorize'), $redirect);
        $this->assertNull(session('oidc_authorize_url'));
    }

    public function test_a_client_without_an_lms_package_is_sent_to_the_packages(): void
    {
        $this->actingAs($this->clientWith('essential'))
            ->get($this->authorizeUrl())
            ->assertRedirect(route('home').'#pricing');
    }

    /** Checkout creates the account and the order in one request: the fresh user must already count as active. */
    public function test_a_user_created_at_checkout_has_lms_access_in_the_same_request(): void
    {
        $user = User::create(['name' => 'New Client', 'email' => 'fresh@example.com', 'password' => 'secret-pass-1', 'role' => UserRole::Client]);
        Practice::create(['user_id' => $user->id, 'name' => '']);
        $package = Package::where('slug', 'professional')->first() ?? Package::factory()->create(['slug' => 'professional', 'is_active' => true]);
        Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);

        $this->assertTrue($user->hasLmsAccess());
    }

    /** A new Marketplace sign-up that never completed payment has no order: every LMS entry point is closed. */
    public function test_a_signed_up_client_with_no_payment_cannot_reach_the_lms(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        $this->assertFalse($user->hasLmsAccess());

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSee('data-lms-button-locked', false)
            ->assertDontSee('href="'.route('lms.launch').'"', false);
        $this->get(route('lms.launch'))->assertRedirect(route('home').'#pricing');
        $this->get($this->authorizeUrl())->assertRedirect(route('home').'#pricing');
        $this->assertStringContainsString('error=login_required', $this->get($this->authorizeUrl(['prompt' => 'none']))->headers->get('Location'));
        Livewire::test('lms.onboarding')->assertRedirect(route('home').'#pricing');
    }

    /** Someone opens the LMS directly: it asks silently (prompt=none) whether they're signed in here. */
    public function test_silent_sign_in_signs_a_marketplace_user_straight_in(): void
    {
        $location = $this->actingAs($this->clientWith('professional'))
            ->get($this->authorizeUrl(['prompt' => 'none']))
            ->headers->get('Location');

        $this->assertStringStartsWith(self::REDIRECT.'?code=', $location);
        $this->assertStringContainsString('state=xyz', $location);
    }

    public function test_silent_sign_in_sends_everyone_else_back_to_the_lms_login_form(): void
    {
        $loginRequired = self::REDIRECT.'?error=login_required&state=xyz';

        // Not signed in to Marketplace.
        $this->get($this->authorizeUrl(['prompt' => 'none']))->assertRedirect($loginRequired);
        $this->assertNull(session('oidc_authorize_url'), 'No Marketplace login page.');

        // Signed in, but without LMS access here (Essential, an Empower admin).
        $this->actingAs($this->clientWith('essential'))->get($this->authorizeUrl(['prompt' => 'none']))->assertRedirect($loginRequired);
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]))->get($this->authorizeUrl(['prompt' => 'none']))->assertRedirect($loginRequired);
    }

    public function test_full_code_flow_issues_a_signed_id_token_keyed_on_the_marketplace_id(): void
    {
        $user = $this->clientWith('professional');
        $location = $this->actingAs($user)->get($this->authorizeUrl())->headers->get('Location');

        $this->assertStringStartsWith(self::REDIRECT.'?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('xyz', $query['state']);

        $response = $this->post(route('oidc.token'), [
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => self::REDIRECT,
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::SECRET,
        ])->assertOk()->assertJsonPath('token_type', 'Bearer');

        $claims = $this->decodeAndVerify($response->json('id_token'));

        $this->assertSame('https://marketplace.test', $claims['iss']);
        $this->assertSame(self::CLIENT_ID, $claims['aud']);
        $this->assertSame('n-123', $claims['nonce']);
        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertSame('mp_'.$user->id, $claims['preferred_username']);
        // The plugin binds the username from upn / unique_name before falling back to sub.
        $this->assertSame('mp_'.$user->id, $claims['upn']);
        $this->assertSame('mp_'.$user->id, $claims['unique_name']);
        $this->assertSame(strtolower($user->email), $claims['email']);
        $this->assertSame('Jane', $claims['given_name']);
        $this->assertSame('Q Provider', $claims['family_name']);
        $this->assertGreaterThan(time(), $claims['exp']);

        $this->withToken($response->json('access_token'))->getJson(route('oidc.userinfo'))
            ->assertOk()->assertJsonPath('sub', (string) $user->id);
    }

    public function test_token_reply_has_the_refresh_token_the_moodle_plugin_requires_and_it_rotates(): void
    {
        $user = $this->clientWith('professional');
        $first = $this->post(route('oidc.token'), ['grant_type' => 'authorization_code', 'code' => $this->codeFor($user), 'redirect_uri' => self::REDIRECT, 'client_id' => self::CLIENT_ID, 'client_secret' => self::SECRET])
            ->assertOk()
            ->assertJsonStructure(['token_type', 'expires_in', 'access_token', 'refresh_token', 'id_token']);

        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $first->json('refresh_token'), 'client_id' => self::CLIENT_ID, 'client_secret' => self::SECRET];
        $second = $this->post(route('oidc.token'), $refresh)->assertOk();

        $this->assertSame((string) $user->id, $this->decodeAndVerify($second->json('id_token'))['sub']);
        $this->assertNotSame($first->json('refresh_token'), $second->json('refresh_token'));
        $this->post(route('oidc.token'), $refresh)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_client_secret_basic_auth_is_accepted(): void
    {
        $code = $this->codeFor($this->clientWith('advanced'));

        $this->withHeader('Authorization', 'Basic '.base64_encode(self::CLIENT_ID.':'.self::SECRET))
            ->post(route('oidc.token'), ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT])
            ->assertOk();
    }

    public function test_a_code_works_once_only(): void
    {
        $code = $this->codeFor($this->clientWith('professional'));
        $request = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'client_id' => self::CLIENT_ID, 'client_secret' => self::SECRET];

        $this->post(route('oidc.token'), $request)->assertOk();
        $this->post(route('oidc.token'), $request)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_a_wrong_secret_or_redirect_uri_gets_no_token(): void
    {
        $code = $this->codeFor($this->clientWith('professional'));
        $request = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'client_id' => self::CLIENT_ID];

        $this->post(route('oidc.token'), $request + ['client_secret' => 'wrong'])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $this->post(route('oidc.token'), ['redirect_uri' => 'https://lms.test/other'] + $request + ['client_secret' => self::SECRET])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_access_lost_between_authorize_and_token_gets_no_token(): void
    {
        $user = $this->clientWith('professional');
        $code = $this->codeFor($user);
        $user->orders()->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);

        $this->post(route('oidc.token'), ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'client_id' => self::CLIENT_ID, 'client_secret' => self::SECRET])
            ->assertStatus(400);
    }

    public function test_header_shows_go_to_lms_to_paid_clients_and_a_locked_button_to_others(): void
    {
        $this->actingAs($this->clientWith('professional'))->get(route('portal'))
            ->assertSee('data-lms-button', false)
            ->assertSee(route('lms.launch'), false)
            ->assertSee('Go to LMS')
            ->assertDontSee('Access LMS');

        // Essential buyers are told to upgrade (spec §7)...
        $this->actingAs($this->clientWith('essential'))->get(route('portal'))
            ->assertSee('data-lms-button-locked', false)
            ->assertSee('Upgrade to Professional, Advanced or Complete to unlock training')
            ->assertDontSee('Buy a package to unlock training');

        // ...clients with no package to buy one.
        $this->actingAs(User::factory()->create())->get(route('account'))
            ->assertSee('data-lms-button-locked', false)
            ->assertSee('Buy a package to unlock training');
    }

    public function test_the_locked_message_ignores_cancelled_orders(): void
    {
        $client = $this->clientWith('essential');
        $client->orders()->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);

        $this->assertSame('Buy a package to unlock training', $client->fresh()->lmsLockedMessage());
    }

    public function test_launch_goes_to_moodle_only_with_access(): void
    {
        $this->actingAs($this->clientWith('professional'))->get(route('lms.launch'))->assertRedirect('https://lms.test/my/');

        $this->actingAs($this->clientWith('essential'))->get(route('lms.launch'))->assertRedirect(route('home').'#pricing');
        $this->assertSame('Upgrade to Professional, Advanced or Complete to unlock training.', session('toast'));

        $this->actingAs(User::factory()->create())->get(route('lms.launch'))->assertRedirect(route('home').'#pricing');
        $this->assertSame('Buy a package to unlock training.', session('toast'));
    }

    public function test_before_picking_a_role_go_to_lms_opens_the_role_screen(): void
    {
        $this->actingAs($this->clientWith('professional', setUp: false))->get(route('lms.launch'))->assertRedirect(route('lms.setup'));
    }

    public function test_signing_in_from_the_lms_before_picking_a_role_goes_to_the_role_screen_and_resumes_after(): void
    {
        $user = $this->clientWith('professional', setUp: false);

        $this->actingAs($user)->get($this->authorizeUrl())->assertRedirect(route('lms.setup'));
        $this->assertStringStartsWith(route('oidc.authorize').'?', session('lms_setup_return_url'));
        $this->assertStringContainsString('state=xyz', session('lms_setup_return_url'));
    }

    /** The LMS keeps session_state as the session's ID; its logout page only works when given it. */
    private function signInToLms(User $user): array
    {
        $response = $this->actingAs($user)->get($this->authorizeUrl());
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === LmsBrowserSession::COOKIE);

        return [$query, $cookie];
    }

    public function test_each_lms_sign_in_gets_a_session_id_remembered_in_the_browser(): void
    {
        $user = $this->clientWith('professional');

        [$query, $cookie] = $this->signInToLms($user);

        $this->assertLessThanOrEqual(36, strlen($query['session_state']), 'IOMAD keeps it in a 36-character column.');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
    }

    public function test_marketplace_logout_ends_the_lms_session_with_its_session_id(): void
    {
        $user = $this->clientWith('professional');
        [$query] = $this->signInToLms($user);

        $this->actingAs($user)
            ->withCookie(LmsBrowserSession::COOKIE, json_encode(['user' => $user->id, 'sid' => $query['session_state']]))
            ->post(route('logout'))
            ->assertOk()
            ->assertSee('https://lms.test/auth/iomadoidc/logout.php?sid='.$query['session_state'], false)
            ->assertCookieExpired(LmsBrowserSession::COOKIE);

        $this->assertGuest();
    }

    public function test_logout_without_an_lms_session_in_the_browser_just_goes_home(): void
    {
        $this->actingAs($this->clientWith('professional'))->post(route('logout'))->assertRedirect(route('home'));
    }

    /** v6 SR-07: someone else is still signed in to the LMS in this browser. */
    public function test_go_to_lms_ends_another_persons_lms_session_first(): void
    {
        $previous = $this->clientWith('professional');
        $next = $this->clientWith('advanced');

        $this->actingAs($next)
            ->withCookie(LmsBrowserSession::COOKIE, json_encode(['user' => $previous->id, 'sid' => 'their-session']))
            ->get(route('lms.launch'))
            ->assertOk()
            ->assertSee('https://lms.test/auth/iomadoidc/logout.php?sid=their-session', false)
            ->assertSee(trim(json_encode(config('oidc.moodle.launch_url')), '"'), false)
            ->assertCookieExpired(LmsBrowserSession::COOKIE);
    }

    public function test_go_to_lms_goes_straight_in_when_the_lms_session_is_their_own(): void
    {
        $user = $this->clientWith('professional');

        $this->actingAs($user)
            ->withCookie(LmsBrowserSession::COOKIE, json_encode(['user' => $user->id, 'sid' => 'mine']))
            ->get(route('lms.launch'))
            ->assertRedirect(config('oidc.moodle.launch_url'));
    }

    /** What the LMS sends back at sign-out: the ID token this application issued to that user. */
    private function hintFor(User $user): string
    {
        return app(OidcTokenIssuer::class)->idToken($user, config('oidc.moodle.client_id'), null, time());
    }

    public function test_logging_out_of_the_lms_forgets_its_session(): void
    {
        $user = $this->clientWith('professional');

        $this->actingAs($user)
            ->withCookie(LmsBrowserSession::COOKIE, json_encode(['user' => 1, 'sid' => 'x']))
            ->get(route('oidc.logout', ['id_token_hint' => $this->hintFor($user)]))
            ->assertCookieExpired(LmsBrowserSession::COOKIE);
    }

    public function test_lms_logout_signs_out_of_marketplace_and_only_returns_to_the_lms(): void
    {
        $user = $this->clientWith('professional');

        $this->actingAs($user)->get(route('oidc.logout', ['id_token_hint' => $this->hintFor($user), 'post_logout_redirect_uri' => 'https://lms.test/login/index.php']))
            ->assertRedirect('https://lms.test/login/index.php');
        $this->assertGuest();

        $this->actingAs($user)->get(route('oidc.logout', ['id_token_hint' => $this->hintFor($user), 'post_logout_redirect_uri' => 'https://lms.test.evil.com/']))
            ->assertRedirect(route('login'));
    }

    public function test_lms_logout_without_a_return_address_ends_on_the_marketplace_login(): void
    {
        $user = $this->clientWith('professional');

        $this->actingAs($user)->get(route('oidc.logout', ['id_token_hint' => $this->hintFor($user)]))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_plain_link_to_the_sign_out_address_asks_first_and_does_not_sign_the_client_out(): void
    {
        $user = $this->clientWith('professional');
        $other = $this->clientWith('professional');

        $this->actingAs($user)->get(route('oidc.logout'))->assertOk()->assertSee('Sign out of Empower Marketplace?');
        $this->assertAuthenticatedAs($user);

        // Another user's token, a token for another audience and a tampered token prove nothing.
        $forOtherAudience = app(OidcTokenIssuer::class)->idToken($user, 'some-other-client', null, time());
        $tampered = substr($this->hintFor($user), 0, -6).'AAAAAA';

        foreach ([$this->hintFor($other), $forOtherAudience, $tampered, 'not-a-token'] as $hint) {
            $this->actingAs($user)->get(route('oidc.logout', ['id_token_hint' => $hint]))->assertOk()->assertSee('Sign out of Empower Marketplace?');
            $this->assertAuthenticatedAs($user);
        }

        $this->actingAs($user)->post(route('oidc.logout.confirm'), ['post_logout_redirect_uri' => 'https://lms.test/login/index.php'])
            ->assertRedirect('https://lms.test/login/index.php');
        $this->assertGuest();
    }

    public function test_the_sign_out_address_with_nobody_signed_in_goes_straight_on(): void
    {
        $this->get(route('oidc.logout'))->assertRedirect(route('login'));
    }
}
