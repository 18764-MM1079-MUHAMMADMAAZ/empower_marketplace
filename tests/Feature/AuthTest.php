<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Jobs\SyncLmsPracticeName;
use App\Mail\ResetPasswordMail;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\ClientActivity;
use App\Services\MtbcCardCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    // --- Login page ---

    public function test_the_carecloud_and_talkehr_sign_in_forms_check_what_was_typed(): void
    {
        config(['services.empower_sso_api.providers' => ['talkehr' => 'https://talkehr.test', 'carecloud' => 'https://cch.test/login']]);
        Http::fake();

        foreach (['plainaddress', 'jane@practice', 'jane smith@practice.com', str_repeat('a', 250).'@x.com'] as $bad) {
            Livewire::test('auth.login-form')
                ->call('selectSsoProvider', 'carecloud')
                ->set('ssoUsername', $bad)
                ->set('ssoPassword', 'secret')
                ->call('loginViaSso')
                ->assertHasErrors(['ssoUsername']);
        }

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'carecloud')
            ->set('ssoUsername', '')
            ->set('ssoPassword', '')
            ->call('loginViaSso')
            ->assertHasErrors(['ssoUsername', 'ssoPassword'])
            ->assertSee('Email is required.');

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '   ')
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso')
            ->assertHasErrors(['ssoUsername'])
            ->assertSee('Username/Email is required.');

        Http::assertNothingSent();
    }

    public function test_login_page_renders(): void
    {
        $this->withoutVite()
            ->get(route('login'))
            ->assertOk()
            ->assertSee('Welcome back');
    }

    public function test_guest_is_sent_to_sign_in_from_auth_protected_pages(): void
    {
        $this->get(route('password.edit'))
            ->assertRedirect(route('login'));
    }

    public function test_expired_session_csrf_failure_redirects_home(): void
    {
        Route::get('/__test-session-expired', fn () => throw new TokenMismatchException);

        $this->get('/__test-session-expired')
            ->assertRedirect(route('home'))
            ->assertSessionHas('toast', 'Your session has expired. Please sign in again.')
            ->assertSessionHas('toast_type', 'error');
    }

    public function test_login_with_valid_credentials_and_no_orders_goes_to_the_pricing_section_to_choose_a_package(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'secret123')
            ->call('login')
            ->assertRedirect(route('home').'#pricing');

        $this->assertSame('Login successful - Please continue with purchasing the package', session('toast'));
    }

    public function test_login_redirects_a_client_with_an_existing_order_to_portal(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        Order::factory()->create(['user_id' => $user->id]);

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'secret123')
            ->call('login')
            ->assertRedirect(route('portal'));
    }

    public function test_login_with_admin_credentials_redirects_to_admin_dashboard(): void
    {
        $admin = User::factory()->create(['password' => 'secret123', 'role' => UserRole::Admin]);

        Livewire::test('auth.login-form')
            ->set('email', $admin->email)
            ->set('password', 'secret123')
            ->call('login')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_login_with_wrong_password_shows_error(): void
    {
        $user = User::factory()->create();

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'wrong-password')
            ->call('login')
            ->assertHasErrors(['email']);
    }

    public function test_deactivated_user_cannot_log_in(): void
    {
        $user = User::factory()->create(['password' => 'secret123', 'is_active' => false]);

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'secret123')
            ->call('login')
            ->assertHasErrors(['email']);

        $this->assertGuest();
    }

    public function test_login_requires_email_and_password(): void
    {
        Livewire::test('auth.login-form')
            ->call('login')
            ->assertHasErrors(['email', 'password']);
    }

    // --- CareCloud/talkEHR SSO login (EmpowerSSOAPI — sso.md §1a) ---

    private function fakeEmpowerSsoApi(array $data): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => true,
                'message' => 'Login successful.',
                'data' => $data + ['role' => 'Admin', 'is_admin' => true],
            ]),
        ]);
    }

    public function test_selecting_a_provider_shows_the_inline_sso_form(): void
    {
        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->assertSet('ssoProvider', 'talkehr')
            ->assertSee('Username/Email');
    }

    public function test_sso_login_creates_a_new_user_and_practice_from_the_returned_identity(): void
    {
        $this->fakeEmpowerSsoApi([
            'external_user_id' => '544109',
            'email' => 'jane@practice.com',
            'first_name' => 'Jane',
            'last_name' => 'Provider',
            'specialization' => 'cardiology',
            'is_practice_admin' => true,
            'practices' => [['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE']],
            'selected_practice_id' => '1011163',
            'practice' => [
                'id' => '1011163',
                'name' => 'Riverside Family Medicine',
                'phone' => '5555551010',
                'address' => ['street' => '742 Evergreen Terrace', 'city' => 'Springfield', 'state' => 'IL', 'zip' => '62704'],
                'admins' => [],
            ],
        ]);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertHasNoErrors()
            ->assertRedirect(route('home').'#pricing');

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertNotNull($user);
        $this->assertSame('Jane Provider', $user->name);
        $this->assertAuthenticatedAs($user);

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'name' => 'Riverside Family Medicine',
            'address' => '742 Evergreen Terrace, Springfield, IL, 62704',
        ]);
    }

    public function test_sso_login_saves_the_partner_profile_details_and_my_account_shows_them(): void
    {
        $identity = [
            'external_user_id' => '544109', 'role' => 'Admin', 'is_admin' => true,
            'email' => 'jane@practice.com',
            'first_name' => 'Jane',
            'middle_name' => 'Marie',
            'last_name' => 'Provider',
            'npi' => '6563426454',
            'title' => 'MD',
            'practices' => [['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE']],
            'selected_practice_id' => '1011163',
            'practice' => [
                'id' => '1011163',
                'name' => 'Riverside Family Medicine',
                'phone' => '5555551010',
                'fax' => '5555551011',
                'dba' => 'Riverside Clinic',
                'practice_type' => 'Individual',
                'group_npi' => '1234567893',
                'tax_id' => '223549493',
                'admins' => [],
            ],
        ];
        // Answers with whatever $identity holds at the time, so the second sign-in sees the changes.
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => function () use (&$identity) {
                return Http::response(['success' => true, 'data' => $identity]);
            },
        ]);

        $signIn = fn () => Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso')
            ->assertHasNoErrors();

        $signIn();

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertSame(['Marie', '6563426454', 'MD'], [$user->middle_name, $user->npi, $user->title]);
        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'fax' => '5555551011',
            'dba_name' => 'Riverside Clinic',
            'practice_type' => 'Individual',
            'npi_number' => '1234567893',
        ]);
        // The tax id is encrypted in the database and reads back as entered.
        $this->assertSame('223549493', $user->practice->tax_id);
        $this->assertNotSame('223549493', DB::table('practices')->where('user_id', $user->id)->value('tax_id'));

        // Next sign-in: partner-owned details are refreshed, but a DBA the client typed in the
        // intake wizard is kept.
        $user->practice->update(['dba_name' => 'Typed By Client']);
        $identity['title'] = 'DO';
        $identity['practice']['practice_type'] = 'Group';
        $identity['practice']['dba'] = 'Partner DBA';
        auth()->logout();

        $signIn();

        $this->assertSame('DO', $user->fresh()->title);
        $this->assertSame('Group', $user->practice->fresh()->practice_type);
        $this->assertSame('Typed By Client', $user->practice->fresh()->dba_name);

        $this->withoutVite()->actingAs($user->fresh())->get(route('account'))
            ->assertOk()
            ->assertSee('Marie')
            ->assertSee('6563426454')
            ->assertSee('22-3549493')
            ->assertDontSee('5555551011')
            ->assertSee('1234567893');
    }

    public function test_a_later_sign_in_updates_changed_details_flags_the_manuals_and_logs_old_and_new(): void
    {
        $identity = [
            'external_user_id' => '544109', 'role' => 'Admin', 'is_admin' => true, 'email' => 'jane@practice.com', 'first_name' => 'Jane', 'last_name' => 'Provider',
            'practices' => [['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE']],
            'selected_practice_id' => '1011163',
            'practice' => [
                'id' => '1011163', 'name' => 'Riverside Family Medicine', 'phone' => '5555551010', 'tax_id' => '223549493',
                'address' => ['street' => '742 Evergreen Terrace', 'city' => 'Springfield', 'state' => 'IL', 'zip' => '62704'],
                'admins' => [],
            ],
        ];
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => function () use (&$identity) {
                return Http::response(['success' => true, 'data' => $identity]);
            },
        ]);
        $signIn = fn () => Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')->set('ssoUsername', '1163testing')->set('ssoPassword', 'secret')->call('loginViaSso')->assertHasNoErrors();

        $signIn();
        $user = User::where('email', 'jane@practice.com')->first();
        $user->practice->update(['is_profile_locked' => true]);
        $document = GeneratedDocument::factory()->completed()->create([
            'order_id' => Order::factory()->create(['user_id' => $user->id])->id,
        ]);

        // Same details again: nothing flagged, nothing logged.
        auth()->logout();
        $signIn();
        $this->assertFalse($document->fresh()->is_stale);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'practice.partner_synced']);

        // The practice already has a record in the Empower LMS under its old name.
        Queue::fake();
        $lmsPractice = LmsPractice::create(['source' => 'talkehr', 'external_practice_id' => '1011163', 'company_code' => 'TEHR-1011163', 'name' => 'Riverside Family Medicine', 'moodle_company_id' => 55]);

        $identity['practice']['name'] = 'Riverside Family Clinic';
        $identity['practice']['tax_id'] = '999999999';
        $identity['practice']['address']['street'] = '1 New Road';
        auth()->logout();
        $signIn();

        $practice = $user->practice->fresh();
        $this->assertSame(['Riverside Family Clinic', '999999999', '1 New Road, Springfield, IL, 62704'], [$practice->name, $practice->tax_id, $practice->address]);
        $this->assertTrue($document->fresh()->is_stale);

        // The renamed practice reaches the LMS record, and its LMS company, at sign-in.
        $this->assertSame('Riverside Family Clinic', $lmsPractice->fresh()->name);
        Queue::assertPushed(SyncLmsPracticeName::class, fn ($job) => $job->lmsPracticeId === $lmsPractice->id);

        $log = ActivityLog::where('event_type', 'practice.partner_synced')->sole();
        $this->assertSame('account', ClientActivity::EVENTS[$log->event_type]);
        $this->assertStringContainsString('Practice name: Riverside Family Medicine → Riverside Family Clinic', $log->description);
        $this->assertStringContainsString('Tax ID (EIN): 223549493 → 999999999', $log->description);
        $this->assertSame('223549493', $log->metadata['changes']['Tax ID (EIN)']['old']);
    }

    public function test_sso_login_signs_in_an_existing_user_matched_by_email(): void
    {
        $existing = User::factory()->create(['email' => 'jane@practice.com']);

        $this->fakeEmpowerSsoApi(['email' => 'jane@practice.com', 'first_name' => 'Jane', 'last_name' => 'Provider']);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($existing);
        $this->assertSame(1, User::where('email', 'jane@practice.com')->count());
    }

    public function test_sso_login_shows_an_error_on_invalid_credentials(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response([
                'success' => false,
                'message' => 'Invalid username or password.',
                'data' => null,
            ], 401),
        ]);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 'wrong-password')
            ->call('loginViaSso')
            ->assertHasErrors(['ssoPassword']);

        $this->assertGuest();
    }

    public function test_back_from_sso_returns_to_the_provider_buttons(): void
    {
        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->assertSet('ssoProvider', 'talkehr')
            ->call('backFromSso')
            ->assertSet('ssoProvider', null)
            ->assertSee('Sign in with');
    }

    public function test_password_fields_have_a_show_password_toggle(): void
    {
        $this->withoutVite()
            ->get(route('login'))
            ->assertOk()
            ->assertSee('id="lf-password"', false)
            ->assertSee(":type=\"show ? 'text' : 'password'\"", false)
            ->assertSee('aria-label="Show password"', false)
            ->assertDontSee('data-generate-password', false);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->assertSeeHtml('id="sso-password"')
            ->assertSeeHtml('aria-label="Show password"');
    }

    public function test_sso_query_param_opens_that_providers_form_on_the_login_page(): void
    {
        Livewire::withQueryParams(['sso' => 'talkehr'])
            ->test('auth.login-form')
            ->assertSet('ssoProvider', 'talkehr');
    }

    public function test_unknown_sso_query_param_is_ignored(): void
    {
        Livewire::withQueryParams(['sso' => 'nope'])
            ->test('auth.login-form')
            ->assertSet('ssoProvider', null);
    }

    // --- Register page ---

    public function test_register_page_offers_signing_in_with_talkehr_or_carecloud_instead(): void
    {
        config(['services.empower_sso_api.providers' => ['talkehr' => 'https://talkehr.test', 'carecloud' => 'https://cch.test/login']]);

        $this->withoutVite()
            ->get(route('register', ['package' => 'essential']))
            ->assertOk()
            ->assertSee('Already use talkEHR or CareCloud?')
            ->assertSee(route('login', ['sso' => 'talkehr']), false)
            ->assertSee(route('login', ['sso' => 'carecloud']), false);

        $this->assertSame('essential', session('intended_package'));
    }

    public function test_register_page_hides_partner_options_when_no_provider_is_configured(): void
    {
        config(['services.empower_sso_api.providers' => ['talkehr' => null, 'carecloud' => null]]);

        $this->withoutVite()
            ->get(route('register'))
            ->assertOk()
            ->assertDontSee('data-sso-signup-options', false);
    }

    public function test_register_page_renders(): void
    {
        $this->withoutVite()
            ->get(route('register'))
            ->assertOk()
            ->assertSee('Sign Up');
    }

    public function test_visiting_register_with_a_package_stores_it_in_session(): void
    {
        $this->withoutVite()->get(route('register', ['package' => 'essential']))->assertOk();

        $this->assertSame('essential', session('intended_package'));
    }

    public function test_visiting_register_with_provider_count_stores_it_in_session(): void
    {
        $this->withoutVite()->get(route('register', ['billable_providers' => 4]))->assertOk();

        $this->assertSame(4, session('intended_billable_providers'));
    }

    public function test_register_page_shows_the_selected_package_and_its_price(): void
    {
        Package::factory()->create([
            'slug' => 'essential',
            'name' => 'Essential Compliance',
            'is_active' => true,
            'monthly_price' => 99,
            'annual_price' => 999,
        ]);

        $response = $this->withoutVite()->get(route('register', [
            'package' => 'essential',
            'billing_cycle' => 'monthly',
        ]));

        $response->assertOk();
        $response->assertSeeText('Selected package');
        $response->assertSeeText('Essential Compliance');
        $response->assertSeeText('$99.00 per provider / month');
    }

    public function test_register_page_shows_no_package_card_when_none_was_selected(): void
    {
        $response = $this->withoutVite()->get(route('register'));

        $response->assertOk();
        $response->assertDontSee('Selected package');
    }

    public function test_visiting_register_with_a_billing_cycle_stores_it_in_session(): void
    {
        $this->withoutVite()->get(route('register', ['billing_cycle' => 'monthly']))->assertOk();

        $this->assertSame('monthly', session('intended_billing_cycle'));
    }

    /**
     * The Sign Up screen no longer creates an account itself — "Create an account" just carries
     * the package/billing cycle through to Step 1's checkout, which is what actually creates the
     * guest account as part of paying (⚡portal.blade.php's pay()/payFreeTrial()).
     */
    public function test_create_an_account_link_carries_the_package_and_billing_cycle_to_checkout(): void
    {
        Package::factory()->create(['slug' => 'essential', 'is_active' => true]);

        $response = $this->withoutVite()->get(route('register', [
            'package' => 'essential',
            'billing_cycle' => 'monthly',
            'billable_providers' => 4,
        ]));

        $response->assertOk();
        $response->assertSee(route('portal', [
            'package' => 'essential',
            'billing_cycle' => 'monthly',
            'billable_providers' => 4,
        ]));
    }

    public function test_create_an_account_link_falls_back_to_the_session_intended_package(): void
    {
        Package::factory()->create(['slug' => 'essential', 'is_active' => true]);
        session(['intended_package' => 'essential', 'intended_billing_cycle' => 'monthly']);

        $response = $this->withoutVite()->get(route('register'));

        $response->assertOk();
        $response->assertSee(route('portal', ['package' => 'essential', 'billing_cycle' => 'monthly']));
    }

    public function test_create_an_account_link_defaults_to_annual_billing_with_no_package(): void
    {
        $response = $this->withoutVite()->get(route('register'));

        $response->assertOk();
        $response->assertSee(route('portal', ['billing_cycle' => 'annual']));
    }

    // --- Forgot / reset password ---

    public function test_forgot_password_page_renders(): void
    {
        $this->withoutVite()
            ->get(route('password.request'))
            ->assertOk()
            ->assertSee('Forgot your password?');
    }

    public function test_forgot_password_sends_reset_link_for_existing_user(): void
    {
        Mail::fake();
        // The reset email goes out after the response; run it now.
        $this->withoutDefer();

        $user = User::factory()->create();

        Livewire::test('auth.forgot-password-form')
            ->set('email', $user->email)
            ->call('sendResetLink')
            ->assertHasNoErrors();

        Mail::assertSent(ResetPasswordMail::class, fn ($mail) => $mail->hasTo($user->email));
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_forgot_password_gives_the_same_answer_for_an_unknown_email(): void
    {
        Mail::fake();
        // The reset email goes out after the response; run it now.
        $this->withoutDefer();
        $user = User::factory()->create();

        $known = Livewire::test('auth.forgot-password-form')->set('email', $user->email)->call('sendResetLink');
        $unknown = Livewire::test('auth.forgot-password-form')->set('email', 'nobody@example.com')->call('sendResetLink');

        // Neither shows an error, and both show the same generic confirmation (no "not found" message).
        $known->assertHasNoErrors()->assertSet('sent', true)->assertSee('If an account exists for');
        $unknown->assertHasNoErrors()->assertSet('sent', true)->assertSee('If an account exists for')->assertDontSee("couldn't find");

        Mail::assertSent(ResetPasswordMail::class, 1);
        Mail::assertNotSent(ResetPasswordMail::class, fn ($mail) => $mail->hasTo('nobody@example.com'));
    }

    public function test_forgot_password_is_rate_limited_per_visitor(): void
    {
        Mail::fake();

        foreach (range(1, 5) as $i) {
            Livewire::test('auth.forgot-password-form')->set('email', "user{$i}@example.com")->call('sendResetLink')->assertHasNoErrors();
        }

        Livewire::test('auth.forgot-password-form')->set('email', 'another@example.com')->call('sendResetLink')->assertHasErrors(['email']);
    }

    public function test_reset_password_page_renders(): void
    {
        $this->withoutVite()
            ->get(route('password.reset', ['token' => 'a-token']))
            ->assertOk()
            ->assertSee('Set a New Password');
    }

    public function test_reset_password_with_valid_token_updates_password_and_allows_login(): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);

        Livewire::test('auth.reset-password-form', ['token' => $token, 'email' => $user->email])
            ->set('password', 'New-Secret-123!')
            ->set('password_confirmation', 'New-Secret-123!')
            ->call('resetPassword')
            ->assertHasNoErrors();

        $this->assertTrue(Hash::check('New-Secret-123!', $user->fresh()->password));

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'New-Secret-123!')
            ->call('login')
            ->assertRedirect(route('home').'#pricing');
    }

    public function test_reset_password_with_invalid_token_shows_error(): void
    {
        $user = User::factory()->create();

        Livewire::test('auth.reset-password-form', ['token' => 'invalid-token', 'email' => $user->email])
            ->set('password', 'New-Secret-123!')
            ->set('password_confirmation', 'New-Secret-123!')
            ->call('resetPassword')
            ->assertHasErrors(['email']);
    }

    public function test_reset_password_requires_matching_confirmation(): void
    {
        $user = User::factory()->create();
        $token = Password::createToken($user);

        Livewire::test('auth.reset-password-form', ['token' => $token, 'email' => $user->email])
            ->set('password', 'New-Secret-123!')
            ->set('password_confirmation', 'different')
            ->call('resetPassword')
            ->assertHasErrors(['password']);
    }

    public function test_reset_password_rejects_reusing_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'Old-Secret-2025!']);
        $token = Password::createToken($user);

        Livewire::test('auth.reset-password-form', ['token' => $token, 'email' => $user->email])
            ->set('password', 'Old-Secret-2025!')
            ->set('password_confirmation', 'Old-Secret-2025!')
            ->call('resetPassword')
            ->assertHasErrors(['password']);

        $this->assertTrue(Hash::check('Old-Secret-2025!', $user->fresh()->password));
    }

    // --- Change password (authenticated) ---

    public function test_change_password_page_requires_authentication(): void
    {
        $this->withoutVite()
            ->get(route('password.edit'))
            // Guests are sent to the sign-in page (bootstrap/app.php).
            ->assertRedirect(route('login'));
    }

    public function test_change_password_page_renders(): void
    {
        $user = User::factory()->create();

        // Changing the password now lives in My Account's "Sign-in & security" section.
        $this->actingAs($user)
            ->get(route('password.edit'))
            ->assertRedirect(route('account').'#security');

        $this->withoutVite()
            ->actingAs($user)
            ->get(route('account'))
            ->assertOk()
            ->assertSee('Change password')
            ->assertSee('Update Password');
    }

    public function test_authenticated_user_can_change_password(): void
    {
        $user = User::factory()->create(['password' => 'Old-Secret-2025!']);

        Livewire::actingAs($user)
            ->test('auth.change-password-form')
            ->set('currentPassword', 'Old-Secret-2025!')
            ->set('password', 'New-Secret-2026!')
            ->set('password_confirmation', 'New-Secret-2026!')
            ->call('updatePassword')
            ->assertHasNoErrors();

        $this->assertTrue(Hash::check('New-Secret-2026!', $user->fresh()->password));
    }

    public function test_changing_password_requires_correct_current_password(): void
    {
        $user = User::factory()->create(['password' => 'Old-Secret-2025!']);

        Livewire::actingAs($user)
            ->test('auth.change-password-form')
            ->set('currentPassword', 'wrong-password')
            ->set('password', 'New-Secret-2026!')
            ->set('password_confirmation', 'New-Secret-2026!')
            ->call('updatePassword')
            ->assertHasErrors(['currentPassword']);

        $this->assertTrue(Hash::check('Old-Secret-2025!', $user->fresh()->password));
    }

    public function test_changing_password_rejects_reusing_the_current_password(): void
    {
        $user = User::factory()->create(['password' => 'Old-Secret-2025!']);

        Livewire::actingAs($user)
            ->test('auth.change-password-form')
            ->set('currentPassword', 'Old-Secret-2025!')
            ->set('password', 'Old-Secret-2025!')
            ->set('password_confirmation', 'Old-Secret-2025!')
            ->call('updatePassword')
            ->assertHasErrors(['password']);

        $this->assertTrue(Hash::check('Old-Secret-2025!', $user->fresh()->password));
    }

    public function test_changing_password_requires_matching_confirmation(): void
    {
        $user = User::factory()->create(['password' => 'Old-Secret-2025!']);

        Livewire::actingAs($user)
            ->test('auth.change-password-form')
            ->set('currentPassword', 'Old-Secret-2025!')
            ->set('password', 'New-Secret-2026!')
            ->set('password_confirmation', 'different')
            ->call('updatePassword')
            ->assertHasErrors(['password']);
    }

    // --- Logout ---

    public function test_authenticated_user_can_logout(): void
    {
        $user = User::factory()->create();

        $response = $this->withoutVite()
            ->actingAs($user)
            ->post(route('logout'));

        $response->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_guest_can_access_portal_to_sign_up_and_pay(): void
    {
        $this->withoutVite()
            ->get(route('portal'))
            ->assertOk();
    }

    private function ssoPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'external_user_id' => '544109',
            'email' => 'jane@practice.com',
            'first_name' => 'Jane',
            'last_name' => 'Provider',
            'specialization' => 'cardiology',
            'is_practice_admin' => true,
            'practices' => [['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE']],
            'selected_practice_id' => '1011163',
            'practice' => [
                'id' => '1011163',
                'name' => 'Riverside Family Medicine',
                'phone' => '5555551010',
                'address' => ['street' => '742 Evergreen Terrace', 'city' => 'Springfield', 'state' => 'IL', 'zip' => '62704'],
                'admins' => [],
            ],
        ], $overrides);
    }

    private function ssoLogin(string $provider = 'talkehr'): void
    {
        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', $provider)
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso');
    }

    public function test_sso_login_stores_the_partner_identity_and_practice_link(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload([
            'practice_phone' => '7676766767',
            'practice' => [
                'phone' => '5555551010',
                'email' => 'office@riverside.test',
                'plan_description' => 'TALK ULTIMATE',
                'billable_provider_count' => 15,
            ],
        ]));

        $this->ssoLogin('talkehr');

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertSame('544109', $user->external_id);
        $this->assertTrue($user->is_practice_admin);
        $this->assertSame('talkehr', $user->practice->source_system);
        $this->assertSame('1011163', $user->practice->external_practice_id);
        $this->assertSame('7676766767', $user->practice->phone);
        $this->assertSame('office@riverside.test', $user->practice->main_email);
        $this->assertSame('TALK ULTIMATE', $user->practice->partner_plan);
        $this->assertSame(15, $user->practice->billable_providers_count);
    }

    public function test_returning_partner_login_refreshes_practice_phone_email_and_plan(): void
    {
        $user = User::factory()->create(['email' => 'jane@practice.com', 'external_id' => '544109']);
        $practice = Practice::factory()->create([
            'user_id' => $user->id,
            'source_system' => 'talkehr',
            'external_practice_id' => '1011163',
            'phone' => 'old phone',
            'main_email' => 'old@practice.com',
            'partner_plan' => 'OLD PLAN',
            'billable_providers_count' => 2,
        ]);
        $this->fakeEmpowerSsoApi($this->ssoPayload([
            'practice_phone' => '7676766767',
            'practice' => [
                'phone' => '5555551010',
                'email' => 'office@riverside.test',
                'plan_description' => 'TALK ULTIMATE',
                'billable_provider_count' => 15,
            ],
        ]));

        $this->ssoLogin();

        $practice->refresh();
        $this->assertSame('7676766767', $practice->phone);
        $this->assertSame('office@riverside.test', $practice->main_email);
        $this->assertSame('TALK ULTIMATE', $practice->partner_plan);
        $this->assertSame(15, $practice->billable_providers_count);
    }

    public function test_only_talkehr_is_offered_as_an_sso_provider(): void
    {
        Livewire::test('auth.login-form')
            ->assertSee('talk-logo.png')
            ->assertDontSee('carcloud-logo.png')
            ->call('selectSsoProvider', 'carecloud')
            ->assertSet('ssoProvider', null);
    }

    public function test_a_returning_user_is_matched_by_the_partner_id_even_if_their_email_changed(): void
    {
        $existing = User::factory()->create(['email' => 'old@practice.com', 'external_id' => '544109']);
        $this->fakeEmpowerSsoApi($this->ssoPayload(['email' => 'new@practice.com']));

        $this->ssoLogin();

        $this->assertAuthenticatedAs($existing);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_an_existing_email_account_gets_linked_to_the_partner_id_on_first_sso_login(): void
    {
        $existing = User::factory()->create(['email' => 'jane@practice.com', 'external_id' => null, 'is_practice_admin' => false]);
        Practice::factory()->create(['user_id' => $existing->id, 'source_system' => null, 'external_practice_id' => null]);
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        $this->ssoLogin();

        $existing->refresh();
        $this->assertAuthenticatedAs($existing);
        $this->assertSame('544109', $existing->external_id);
        $this->assertTrue($existing->is_practice_admin);
        $this->assertSame('1011163', $existing->practice->external_practice_id);
        $this->assertSame('talkehr', $existing->practice->source_system);
    }

    private function multiPracticePayload(): array
    {
        return $this->ssoPayload([
            'practices' => [
                ['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE'],
                ['id' => '1011164', 'name' => 'Riverside Pediatrics', 'user_name' => 'JANE2'],
            ],
        ]);
    }

    public function test_a_user_with_several_practices_is_asked_which_one_before_signing_in(): void
    {
        $this->fakeEmpowerSsoApi($this->multiPracticePayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertSet('choosingPractice', true)
            ->assertSet('pickedPracticeId', '1011163')
            ->assertSee('Which practice are you working in?')
            ->assertSee('Riverside Pediatrics');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_returning_to_the_practice_picker_keeps_the_pending_selection_alive(): void
    {
        $this->fakeEmpowerSsoApi($this->multiPracticePayload());

        $component = Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso');

        $this->assertNotNull(session('sso_pending_key'));

        $component->call('backToSsoCredentials')
            ->assertSet('choosingPractice', false)
            ->assertSet('pickedPracticeId', '1011163');

        $this->assertNotNull(session('sso_pending_key'));
    }

    public function test_choosing_the_default_practice_signs_in_with_its_full_details(): void
    {
        $this->fakeEmpowerSsoApi($this->multiPracticePayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->call('choosePractice');

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Riverside Family Medicine', $user->practice->name);
        $this->assertSame('1011163', $user->practice->external_practice_id);
        $this->assertStringContainsString('742 Evergreen Terrace', $user->practice->address);
        $this->assertSame('1011163', session('sso_active_practice.id'));
    }

    public function test_choosing_another_practice_uses_its_name_but_has_no_address_to_prefill(): void
    {
        $this->fakeEmpowerSsoApi($this->multiPracticePayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->set('pickedPracticeId', '1011164')
            ->call('choosePractice');

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Riverside Pediatrics', $user->practice->name);
        $this->assertSame('1011164', $user->practice->external_practice_id);
        $this->assertNull($user->practice->address);
        $this->assertNull($user->practice->phone);
        $this->assertSame('1011164', session('sso_active_practice.id'));
        $this->assertSame('Riverside Pediatrics', session('sso_active_practice.name'));
    }

    public function test_signing_in_to_a_practice_saves_its_name_on_that_practices_orders(): void
    {
        $this->fakeEmpowerSsoApi($this->multiPracticePayload());
        $user = User::factory()->create(['email' => 'jane@practice.com']);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'external_practice_id' => '1011164']);
        $other = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'external_practice_id' => '1011163']);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->set('pickedPracticeId', '1011164')
            ->call('choosePractice');

        $this->assertSame('Riverside Pediatrics', $order->fresh()->external_practice_name);
        $this->assertNull($other->fresh()->external_practice_name);
    }

    public function test_picking_a_practice_that_is_not_in_the_list_is_refused(): void
    {
        $this->fakeEmpowerSsoApi($this->multiPracticePayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->set('pickedPracticeId', '999')
            ->call('choosePractice')
            ->assertHasErrors(['pickedPracticeId']);

        $this->assertGuest();
    }

    public function test_choosing_a_practice_without_a_verified_login_does_nothing(): void
    {
        Livewire::test('auth.login-form')
            ->set('pickedPracticeId', '1011163')
            ->call('choosePractice')
            ->assertHasErrors(['pickedPracticeId']);

        $this->assertGuest();
    }

    public function test_a_single_practice_user_skips_the_picker(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertSet('choosingPractice', false);

        $this->assertAuthenticated();
    }

    public function test_orders_can_record_the_partner_practice_they_belong_to(): void
    {
        $order = Order::factory()->create(['external_practice_id' => '1011164']);

        $this->assertSame('1011164', $order->fresh()->external_practice_id);
    }

    public function test_carecloud_appears_once_its_own_endpoint_is_configured(): void
    {
        config(['services.empower_sso_api.providers.carecloud' => 'https://cch.example.test/EmpowerSSOAPI']);

        Livewire::test('auth.login-form')
            ->assertSee('talk-logo.png')
            ->assertSee('carcloud-logo.png')
            ->call('selectSsoProvider', 'carecloud')
            ->assertSet('ssoProvider', 'carecloud');
    }

    private function enableCarecloud(): void
    {
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.example.test/empower-marketplace/login',
            'services.empower_sso_api.cch_aes_key' => '6810369413101191',
        ]);
    }

    private function carecloudPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'external_user_id' => '18759d01-226c-4355-89a9-b49b2892d502',
            'provider_role' => ['Office Manager'],
            'first_name' => 'TALHA',
            'last_name' => 'AHMED',
            'email' => 'talha@practice.com',
            'is_practice_admin' => false,
            'selected_practice_id' => '77b81aa8',
            'specialty' => 'Ophthalmology',
            'practices' => [['id' => '77b81aa8', 'name' => 'CareCloud Clinic', 'user_name' => 'u1']],
            'practice' => [
                'id' => '77b81aa8',
                'name' => 'CareCloud Clinic',
                'address' => ['street' => '786 BOSTON POST ROAD', 'city' => 'MADISON', 'state' => 'CT', 'zip' => '064433036'],
                'phone' => '3052654200',
                'admins' => [],
                'account_status' => true,
                'subscription_account_id' => 'ACCT-1',
                'preferred_billing_option' => 'carecloud_subscription',
            ],
        ], $overrides);
    }

    private function fakeCarecloud(array $data): void
    {
        Http::fake(['cch.example.test/*' => Http::response(['success' => true, 'message' => 'Login successful', 'data' => $data])]);
    }

    private function carecloudLogin(string $email = 'talha@practice.com'): Testable
    {
        return Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'carecloud')
            ->set('ssoUsername', $email)
            ->set('ssoPassword', 'Secret-Pass-1!')
            ->call('loginViaSso');
    }

    public function test_a_carecloud_login_posts_the_email_and_an_aes_encrypted_password_and_is_recorded_as_cch(): void
    {
        $this->enableCarecloud();
        $this->fakeCarecloud($this->carecloudPayload());

        $this->carecloudLogin();

        Http::assertSent(function ($request) {
            return $request->url() === 'https://cch.example.test/empower-marketplace/login'
                && $request['email'] === 'talha@practice.com'
                && $request['password'] !== 'Secret-Pass-1!'
                && (new MtbcCardCipher('6810369413101191'))->decrypt($request['password']) === 'Secret-Pass-1!';
        });
        $user = User::where('email', 'talha@practice.com')->first();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('cch', $user->practice->source_system);
        $this->assertSame('Ophthalmology', $user->practice->specialty);
        $this->assertSame('CareCloud Clinic', $user->practice->name);
        $this->assertTrue($user->practice->account_status);
        $this->assertSame('ACCT-1', $user->practice->subscription_account_id);
        $this->assertSame('carecloud_subscription', $user->practice->preferred_billing_option);
    }

    public function test_carecloud_billing_fields_that_are_null_stay_empty(): void
    {
        $this->enableCarecloud();
        $this->fakeCarecloud($this->carecloudPayload(['practice' => ['subscription_account_id' => null, 'preferred_billing_option' => null]]));

        $this->carecloudLogin();

        $practice = User::where('email', 'talha@practice.com')->first()->practice;
        $this->assertNull($practice->subscription_account_id);
        $this->assertNull($practice->preferred_billing_option);
        $this->assertTrue($practice->account_status);
    }

    public function test_carecloud_billing_standing_is_refreshed_on_a_later_login(): void
    {
        $this->enableCarecloud();
        Http::fake(['cch.example.test/*' => Http::sequence()
            ->push(['success' => true, 'message' => 'ok', 'data' => $this->carecloudPayload()])
            ->push(['success' => true, 'message' => 'ok', 'data' => $this->carecloudPayload(['practice' => ['account_status' => false, 'subscription_account_id' => 'ACCT-2']])]),
        ]);

        $this->carecloudLogin();
        auth()->logout();
        $this->carecloudLogin();

        $practice = User::where('email', 'talha@practice.com')->first()->practice;
        $this->assertFalse($practice->account_status);
        $this->assertSame('ACCT-2', $practice->subscription_account_id);
    }

    public function test_a_carecloud_login_saves_the_business_entity_details_and_refreshes_them_later(): void
    {
        $this->enableCarecloud();
        $entity = ['practice_billing_address' => ['street' => '1 Main St', 'city' => 'MIAMI', 'state' => 'FL', 'zip' => '33139'], 'billable_providers' => 28, 'doing_business_as' => 'My Breeze Clinic', 'practice_type' => 'Batch', 'be_id' => 4080, 'parent_id' => 7, 'is_child' => false, 'has_child' => true];
        Http::fake(['cch.example.test/*' => Http::sequence()
            ->push(['success' => true, 'message' => 'ok', 'data' => $this->carecloudPayload($entity)])
            ->push(['success' => true, 'message' => 'ok', 'data' => $this->carecloudPayload(['be_id' => 4081, 'is_child' => true, 'has_child' => false] + $entity)]),
        ]);

        $this->carecloudLogin();

        $practice = User::where('email', 'talha@practice.com')->first()->practice;
        $this->assertSame([4080, 7, false, true], [$practice->be_id, $practice->be_parent_id, $practice->be_is_child, $practice->be_has_child]);
        $this->assertSame('My Breeze Clinic', $practice->dba_name);
        // CareCloud's practice_type (Batch) is its plan; Practice type stays blank for now.
        $this->assertSame('Batch', $practice->partner_plan);
        $this->assertNull($practice->practice_type);
        $this->assertSame(28, $practice->billable_providers_count);
        // What CCH supplied is recorded so the client sees it read-only.
        foreach (['name', 'dba_name', 'billable_providers_count'] as $field) {
            $this->assertTrue($practice->isPartnerLocked($field), "{$field} should be locked");
        }
        $this->assertFalse($practice->isPartnerLocked('main_email'));
        $this->assertSame(['address1' => '1 Main St', 'city' => 'MIAMI', 'state' => 'FL', 'zip' => '33139'], $practice->billing_address);

        auth()->logout();
        $this->carecloudLogin();

        $practice->refresh();
        $this->assertSame([4081, 7, true, false], [$practice->be_id, $practice->be_parent_id, $practice->be_is_child, $practice->be_has_child]);
    }

    public function test_a_talkehr_login_never_sets_business_entity_details_even_if_the_response_has_them(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response(['success' => true, 'data' => [
                'external_user_id' => '544109', 'role' => 'Admin', 'is_admin' => true,
                'email' => 'jane@practice.com',
                'first_name' => 'Jane',
                'last_name' => 'Provider',
                'be_id' => 4080,
                'parent_id' => 7,
                'is_child' => true,
                'has_child' => true,
                'practice_billing_address' => ['street' => '1 Main St', 'city' => 'MIAMI', 'state' => 'FL', 'zip' => '33139'],
                'practices' => [['id' => '1011163', 'name' => 'Riverside Family Medicine', 'user_name' => 'JANE']],
                'selected_practice_id' => '1011163',
                'practice' => ['id' => '1011163', 'name' => 'Riverside Family Medicine', 'admins' => []],
            ]]),
        ]);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso')
            ->assertHasNoErrors();

        $practice = User::where('email', 'jane@practice.com')->first()->practice;
        $this->assertSame('talkehr', $practice->source_system);
        $this->assertSame([null, null, null, null], [$practice->be_id, $practice->be_parent_id, $practice->be_is_child, $practice->be_has_child]);
        $this->assertNull($practice->billing_address);
    }

    public function test_a_talkehr_login_saves_the_provider_code_and_billing_address_on_the_practice(): void
    {
        $identity = [
            'external_user_id' => '5653756', 'role' => 'Admin', 'is_admin' => true,
            'email' => 'brian@practice.com',
            'first_name' => 'BRIAN',
            'last_name' => 'PARK',
            'provider_code' => '56512402',
            'practices' => [['id' => '5110642', 'name' => 'TESTING DEMO PRACTICE', 'user_name' => 'ZEESHAN_5653756']],
            'selected_practice_id' => '5110642',
            'practice' => ['id' => '5110642', 'name' => 'TESTING DEMO PRACTICE', 'billing_address' => '8 Clyde Road, SOMERSET, NJ 08873', 'admins' => []],
        ];
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => function () use (&$identity) {
                return Http::response(['success' => true, 'data' => $identity]);
            },
        ]);
        $signIn = fn () => Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', 'ZEESHAN_5653756')
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso')
            ->assertHasNoErrors();

        $signIn();

        $practice = User::where('email', 'brian@practice.com')->first()->practice;
        $this->assertSame('56512402', $practice->provider_code);
        $this->assertTrue($practice->isPartnerLocked('name'));
        $this->assertFalse($practice->isPartnerLocked('address'), 'talkEHR sent no main address here');
        $this->assertSame(['address1' => '8 Clyde Road', 'city' => 'SOMERSET', 'state' => 'NJ', 'zip' => '08873'], $practice->billing_address);
        $this->assertNull($practice->be_id);

        // A later sign-in with a line that isn't an address keeps it whole, without an error.
        auth()->logout();
        $identity['practice']['billing_address'] = 'test';
        $identity['provider_code'] = '777';
        $signIn();

        $practice->refresh();
        $this->assertSame('777', $practice->provider_code);
        $this->assertSame(['address1' => 'test', 'city' => '', 'state' => '', 'zip' => ''], $practice->billing_address);
    }

    public function test_a_carecloud_login_refreshes_the_practice_name_and_address_and_logs_the_change(): void
    {
        $this->enableCarecloud();
        Http::fake(['cch.example.test/*' => Http::sequence()
            ->push(['success' => true, 'message' => 'ok', 'data' => $this->carecloudPayload()])
            ->push(['success' => true, 'message' => 'ok', 'data' => $this->carecloudPayload([
                'practices' => [['id' => '77b81aa8', 'name' => 'Renamed Clinic']],
                'practice' => ['name' => 'Renamed Clinic', 'address' => ['street' => '9 New Street', 'city' => 'BOSTON', 'state' => 'MA', 'zip' => '02101']],
            ])]),
        ]);

        $this->carecloudLogin();
        auth()->logout();
        $this->carecloudLogin();

        $practice = User::where('email', 'talha@practice.com')->first()->practice;
        $this->assertSame('Renamed Clinic', $practice->name);
        $this->assertSame('9 New Street, BOSTON, MA, 02101', $practice->address);
        $this->assertTrue($practice->isPartnerLocked('name'));
        $this->assertTrue($practice->isPartnerLocked('address'));
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'practice.partner_synced']);
    }

    public function test_sso_and_log_in_buttons_have_accessible_names(): void
    {
        $this->enableCarecloud();

        Livewire::test('auth.login-form')
            ->assertSeeHtml('aria-label="Sign in with talkEHR"')
            ->assertSeeHtml('aria-label="Sign in with CareCloud"')
            ->call('selectSsoProvider', 'carecloud')
            ->assertSeeHtml('aria-label="Log In"');
    }

    public function test_the_carecloud_form_asks_for_an_email_and_rejects_a_non_email(): void
    {
        $this->enableCarecloud();

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'carecloud')
            ->assertSee('Email')
            ->set('ssoUsername', 'not-an-email')
            ->set('ssoPassword', 'x')
            ->call('loginViaSso')
            ->assertHasErrors(['ssoUsername'])
            ->assertDispatched('toast', message: 'Please enter a valid email address.', type: 'error');
    }

    public function test_carecloud_login_toasts_say_what_is_wrong_and_never_reveal_whether_an_email_exists(): void
    {
        $this->enableCarecloud();
        Http::fake();

        $form = fn () => Livewire::test('auth.login-form')->call('selectSsoProvider', 'carecloud');

        foreach (['test@', 'test.com', 'test@@mail.com', 'abc'] as $bad) {
            $form()->set('ssoUsername', $bad)->set('ssoPassword', 'x')->call('loginViaSso')
                ->assertDispatched('toast', message: 'Please enter a valid email address.', type: 'error');
        }

        $form()->set('ssoUsername', 'a@b.com')->set('ssoPassword', '')->call('loginViaSso')
            ->assertDispatched('toast', message: 'Please enter your password.', type: 'error');
        $form()->set('ssoUsername', '')->set('ssoPassword', '')->call('loginViaSso')
            ->assertDispatched('toast', message: 'Please enter your email and password.', type: 'error');

        Http::assertNothingSent();
    }

    public function test_carecloud_unregistered_email_gets_the_generic_invalid_message(): void
    {
        $this->enableCarecloud();
        Http::fake(['*' => Http::response(['success' => false, 'message' => 'No such user notexist123'], 401)]);

        Livewire::test('auth.login-form')->call('selectSsoProvider', 'carecloud')
            ->set('ssoUsername', 'notexist123@test.com')->set('ssoPassword', 'x')->call('loginViaSso')
            ->assertDispatched('toast', message: 'Invalid email or password.', type: 'error');
    }

    public function test_a_wrong_carecloud_password_shows_their_message_as_an_error_toast(): void
    {
        $this->enableCarecloud();
        Http::fake(['cch.example.test/*' => Http::response(['success' => false, 'message' => 'Invalid email or password.', 'data' => null], 401)]);

        $this->carecloudLogin()
            ->assertHasErrors(['ssoPassword'])
            ->assertDispatched('toast', message: 'Invalid email or password.', type: 'error');

        $this->assertGuest();
    }

    public function test_a_carecloud_server_error_gets_a_friendly_message(): void
    {
        $this->enableCarecloud();
        Http::fake(['cch.example.test/*' => Http::response(['error' => ['error_code' => 500]], 500)]);

        $this->carecloudLogin()
            ->assertDispatched('toast', message: 'The sign-in service is having trouble right now. Please try again shortly.', type: 'error');
    }

    public function test_a_carecloud_user_with_thousands_of_practices_gets_a_searchable_capped_picker(): void
    {
        $this->enableCarecloud();
        $practices = collect(range(1, 2605))->map(fn ($i) => ['id' => "p{$i}", 'name' => $i === 1500 ? 'Unique Needle Clinic' : "Practice Number {$i}", 'user_name' => 'u'])->all();
        $this->fakeCarecloud($this->carecloudPayload(['practices' => $practices, 'selected_practice_id' => 'p7', 'practice' => ['id' => 'p7', 'name' => 'Practice Number 7']]));

        $component = $this->carecloudLogin()
            ->assertSet('choosingPractice', true)
            ->assertSet('pickedPracticeId', 'p7');

        $this->assertSame(2605, $component->get('practiceChoices')['total']);
        $this->assertLessThanOrEqual(41, count($component->get('practiceChoices')['items']));
        $this->assertGreaterThan(41, $component->get('practiceChoices')['matched']);

        $component->set('practiceSearch', 'needle');
        $this->assertSame(['p1500'], array_column($component->get('practiceChoices')['items'], 'id'));

        $component->set('pickedPracticeId', 'p1500')->call('choosePractice');

        $user = User::where('email', 'talha@practice.com')->first();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Unique Needle Clinic', $user->practice->name);
        $this->assertSame('p1500', $user->practice->external_practice_id);
    }

    /** A practice first created without details gets its phone and address on a later sign-in. */
    public function test_a_returning_carecloud_user_gets_a_missing_practice_phone_and_address_filled_in(): void
    {
        $this->enableCarecloud();
        $user = User::factory()->create(['email' => 'talha@practice.com', 'external_id' => '18759d01-226c-4355-89a9-b49b2892d502']);
        $practice = Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'cch', 'external_practice_id' => '77b81aa8',
            'phone' => null, 'address' => null,
        ]);
        $this->fakeCarecloud($this->carecloudPayload());

        $this->carecloudLogin();

        $practice->refresh();
        $this->assertSame('3052654200', $practice->phone);
        $this->assertSame('786 BOSTON POST ROAD, MADISON, CT, 064433036', $practice->address);
    }

    public function test_a_returning_carecloud_user_keeps_an_already_saved_phone_but_takes_the_partner_address(): void
    {
        $this->enableCarecloud();
        $user = User::factory()->create(['email' => 'talha@practice.com', 'external_id' => '18759d01-226c-4355-89a9-b49b2892d502']);
        $practice = Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'cch', 'external_practice_id' => '77b81aa8',
            'phone' => '2015550100', 'address' => '1 Main St, Newark, NJ, 07102',
        ]);
        $this->fakeCarecloud($this->carecloudPayload());

        $this->carecloudLogin();

        $practice->refresh();
        // The phone is only filled when blank; the address follows CareCloud (refreshed each sign-in).
        $this->assertSame('2015550100', $practice->phone);
        $this->assertSame('786 BOSTON POST ROAD, MADISON, CT, 064433036', $practice->address);
        $this->assertTrue($practice->isPartnerLocked('phone'), 'a phone that is filled in is read-only');
        $this->assertTrue($practice->isPartnerLocked('address'));
    }

    /** The response's phone belongs to the selected practice: picking another one must not take it. */
    public function test_picking_a_practice_other_than_the_selected_one_never_takes_its_phone(): void
    {
        $this->enableCarecloud();
        $user = User::factory()->create(['email' => 'talha@practice.com', 'external_id' => '18759d01-226c-4355-89a9-b49b2892d502']);
        $practice = Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'cch', 'external_practice_id' => null,
            'phone' => null, 'address' => null,
        ]);
        $this->fakeCarecloud($this->carecloudPayload([
            'practices' => [['id' => '77b81aa8', 'name' => 'CareCloud Clinic', 'user_name' => 'u1'], ['id' => 'other1', 'name' => 'Nephrology Assoc', 'user_name' => 'u2']],
        ]));

        $this->carecloudLogin()
            ->set('pickedPracticeId', 'other1')
            ->call('choosePractice');

        $practice->refresh();
        $this->assertSame('other1', $practice->external_practice_id);
        $this->assertNull($practice->phone);
        $this->assertNull($practice->address);
    }

    public function test_the_pending_multi_practice_login_is_not_kept_in_the_session(): void
    {
        $this->enableCarecloud();
        $practices = collect(range(1, 50))->map(fn ($i) => ['id' => "p{$i}", 'name' => "Practice {$i}", 'user_name' => 'u'])->all();
        $this->fakeCarecloud($this->carecloudPayload(['practices' => $practices, 'selected_practice_id' => 'p1']));

        $this->carecloudLogin();

        $this->assertNull(session('sso_pending'));
        $this->assertNotNull(session('sso_pending_key'));
        $this->assertStringStartsWith('sso_pending:', session('sso_pending_key'));
        // Stored as plain data, because the real cache stores won't unserialize objects.
        $this->assertIsArray(Cache::get(session('sso_pending_key'))['result']);
        $this->assertGuest();
    }

    public function test_a_talkehr_login_never_hits_the_carecloud_endpoint(): void
    {
        config(['services.empower_sso_api.providers.carecloud' => 'https://cch.example.test/EmpowerSSOAPI']);
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        $this->ssoLogin('talkehr');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'cch.example.test'));
        $this->assertSame('talkehr', User::where('email', 'jane@practice.com')->first()->practice->source_system);
    }

    public function test_a_successful_talkehr_login_flashes_a_success_toast(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        $this->ssoLogin('talkehr');

        // First sign-in through the partner creates the account, so it is announced as a sign-up.
        $this->assertSame('Account created successfully. Welcome to Empower Marketplace! Please continue with purchasing the package', session('toast'));
        $this->assertSame('success', session('toast_type'));
    }

    public function test_a_returning_talkehr_user_still_sees_login_successful(): void
    {
        User::factory()->create(['email' => 'jane@practice.com', 'external_id' => '544109']);
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        $this->ssoLogin('talkehr');

        $this->assertStringStartsWith('Login successful', (string) session('toast'));
        $this->assertSame(1, User::where('email', 'jane@practice.com')->count());
    }

    public function test_a_talkehr_login_carries_on_to_the_package_being_purchased(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload());
        session([
            'intended_package' => 'professional',
            'intended_billing_cycle' => 'monthly',
            'intended_billable_providers' => 4,
        ]);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertRedirect(route('portal', [
                'package' => 'professional',
                'billing_cycle' => 'monthly',
                'billable_providers' => 4,
            ]));
    }

    public function test_without_a_chosen_package_a_new_talkehr_client_lands_on_the_pricing_section(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertRedirect(route('home').'#pricing');
    }

    public function test_a_failed_talkehr_login_shows_an_error_toast_and_the_inline_error(): void
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response(['success' => false, 'message' => 'Invalid username or password.'], 401),
        ]);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 'wrong')
            ->call('loginViaSso')
            ->assertHasErrors(['ssoPassword'])
            ->assertDispatched('toast', message: 'Invalid username or password.', type: 'error');

        $this->assertGuest();
        $this->assertNull(session('toast'));
    }

    public function test_missing_talkehr_fields_show_an_error_toast(): void
    {
        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->call('loginViaSso')
            ->assertHasErrors(['ssoUsername', 'ssoPassword'])
            ->assertDispatched('toast', message: 'Please enter your username/email and password.', type: 'error');
    }

    public function test_an_unreachable_talkehr_service_shows_an_error_toast(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertDispatched('toast', message: 'Could not reach the sign-in service. Please try again.', type: 'error');
    }

    public function test_a_normal_email_login_failure_shows_an_error_toast(): void
    {
        Livewire::test('auth.login-form')
            ->set('email', 'nobody@practice.com')
            ->set('password', 'wrong-password')
            ->call('login')
            ->assertDispatched('toast', message: 'These credentials do not match our records.', type: 'error');
    }

    public function test_the_toast_is_present_on_the_sign_in_page_so_flashes_can_show(): void
    {
        foreach (['login', 'home', 'register'] as $route) {
            $html = $this->withoutVite()->get(route($route))->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, 'x-on:toast.window'), "{$route} should have exactly one toast, or every message would show twice.");
        }
    }

    public function test_the_register_page_remembers_the_package_for_the_sign_in_detour(): void
    {
        Package::factory()->create(['slug' => 'advanced', 'annual_price' => 1699, 'is_active' => true]);

        $this->withoutVite()->get(route('register', ['package' => 'advanced', 'billing_cycle' => 'monthly']))->assertOk();

        $this->assertSame('advanced', session('intended_package'));
        $this->assertSame('monthly', session('intended_billing_cycle'));
    }

    public function test_the_partner_specialization_fills_the_practice_specialty(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        $this->ssoLogin();

        $this->assertSame('Cardiology', User::where('email', 'jane@practice.com')->first()->practice->specialty);
    }

    public function test_a_specialization_outside_our_list_is_kept_as_sent(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload(['specialization' => 'Exercise Physiology']));

        $this->ssoLogin();

        $this->assertSame('Exercise Physiology', User::where('email', 'jane@practice.com')->first()->practice->specialty);
    }

    public function test_an_existing_specialty_is_not_overwritten_but_a_blank_one_is_filled(): void
    {
        $withSpecialty = User::factory()->create(['email' => 'jane@practice.com', 'external_id' => '544109']);
        Practice::factory()->create(['user_id' => $withSpecialty->id, 'specialty' => 'Pediatrics']);
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        $this->ssoLogin();

        $this->assertSame('Pediatrics', $withSpecialty->practice->fresh()->specialty);

        $withSpecialty->practice->update(['specialty' => null]);
        auth()->logout();

        $this->ssoLogin();

        $this->assertSame('Cardiology', $withSpecialty->practice->fresh()->specialty);
    }

    public function test_a_client_who_chose_a_package_gets_the_purchasing_toast_too(): void
    {
        $this->fakeEmpowerSsoApi($this->ssoPayload());
        session(['intended_package' => 'advanced']);

        $this->ssoLogin();

        $this->assertSame('Account created successfully. Welcome to Empower Marketplace! Please continue with purchasing the package', session('toast'));
    }

    public function test_a_returning_client_with_orders_gets_the_plain_toast_and_the_portal(): void
    {
        $user = User::factory()->create(['email' => 'jane@practice.com', 'external_id' => '544109']);
        Order::factory()->create(['user_id' => $user->id]);
        $this->fakeEmpowerSsoApi($this->ssoPayload());

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertRedirect(route('portal'));

        $this->assertSame('Login successful', session('toast'));
    }

    public function test_a_partner_sign_in_never_signs_in_an_admin_matched_by_email(): void
    {
        $admin = User::factory()->create(['email' => 'boss@empower.test', 'role' => UserRole::Admin]);

        $this->fakeEmpowerSsoApi(['external_user_id' => '777001', 'email' => 'boss@empower.test', 'first_name' => 'Not', 'last_name' => 'Boss']);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertHasErrors('ssoPassword');

        $this->assertGuest();
        $this->assertNull($admin->fresh()->external_id);
    }

    public function test_a_partner_user_id_does_not_match_an_account_of_the_other_partner(): void
    {
        $carecloudUser = User::factory()->create(['email' => 'cc@practice.com', 'external_id' => '544109']);
        Practice::factory()->create(['user_id' => $carecloudUser->id, 'source_system' => 'cch', 'external_practice_id' => '9']);

        $this->fakeEmpowerSsoApi(['external_user_id' => '544109', 'email' => 'jane@practice.com', 'first_name' => 'Jane', 'last_name' => 'Provider']);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')
            ->set('ssoPassword', 't@lkTest@1234')
            ->call('loginViaSso')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs(User::where('email', 'jane@practice.com')->firstOrFail());
        $this->assertSame('cc@practice.com', $carecloudUser->fresh()->email);
    }
}
