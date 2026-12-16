<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\ClientLmsAccessMail;
use App\Mail\WelcomeCredentialsMail;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\PackageChangeOrders;
use App\Services\PlanChangeRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * LMS practice onboarding (decision 2026-12-03): placing an order with an LMS package no longer
 * creates the LMS account. The client sets it up on their first "Go to LMS" by picking a role,
 * so the order only tells them the LMS is on: in the welcome email for a new sign-up, or in
 * "Your training access is ready" / "now on" for an existing client.
 */
class LmsOrderAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.moodle.token' => 'test-token', 'services.moodle.base_url' => 'https://lms.test']);
        Http::fake([
            'lms.test/*' => Http::response(['exception' => 'x', 'errorcode' => 'should_not_be_called']),
            config('services.clover_mtbc.base_url') => Http::response([
                'status' => true,
                'message' => 'Payment Successful',
                'data' => ['id' => 'TEST_TXN_ID', 'amount' => 1, 'paid' => true, 'status' => 'succeeded'],
            ]),
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/tokenize' => Http::response([
                'status' => true,
                'data' => ['token' => '4111114281501111', 'firstSix' => '411111', 'lastFour' => '1111', 'referenceNumber' => 'REF123'],
            ]),
        ]);
    }

    private function guestCheckout(string $slug): Testable
    {
        $package = Package::factory()->create(['slug' => $slug, 'annual_price' => 1299, 'is_active' => true]);

        return Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'jane@practice.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873');
    }

    private function essentialClient(): User
    {
        $user = User::factory()->create(['email' => 'jane@practice.com']);
        Practice::factory()->create(['user_id' => $user->id, 'address' => '12 Main St, Austin, TX 78701', 'billable_providers_count' => 2]);
        $essential = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id, 'package_id' => $essential->id,
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now()->subMonth(),
        ]);

        return $user;
    }

    private function assertNoLmsCalls(): void
    {
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'lms.test'));
    }

    public function test_an_lms_sign_up_gets_one_welcome_email_at_checkout_explaining_go_to_lms(): void
    {
        $this->guestCheckout('professional')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        Mail::assertQueued(WelcomeCredentialsMail::class, 1);
        Mail::assertQueued(WelcomeCredentialsMail::class, function (WelcomeCredentialsMail $mail) {
            $html = $mail->render();

            return $mail->includesLms && str_contains($html, 'Go to LMS') && str_contains($html, 'pick your role')
                && str_contains($html, route('lms.launch'));
        });
        Mail::assertNotQueued(ClientLmsAccessMail::class);
        $this->assertNoLmsCalls();
    }

    public function test_an_essential_sign_up_gets_the_welcome_email_without_the_lms_part(): void
    {
        $this->guestCheckout('essential')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        Mail::assertQueued(WelcomeCredentialsMail::class, fn (WelcomeCredentialsMail $mail) => ! $mail->includesLms && ! str_contains($mail->render(), 'Go to LMS'));
        $this->assertNoLmsCalls();
    }

    public function test_a_free_trial_of_an_lms_package_also_mentions_the_lms(): void
    {
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        $this->guestCheckout('advanced')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        Mail::assertQueued(WelcomeCredentialsMail::class, fn (WelcomeCredentialsMail $mail) => $mail->includesLms);
        $this->assertNoLmsCalls();
    }

    public function test_an_essential_client_whose_upgrade_is_approved_is_told_lms_access_is_now_on_with_the_same_login(): void
    {
        $user = $this->essentialClient();
        $passwordHash = $user->password;
        $professional = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $account = $user->practice->account;
        $request = app(PlanChangeRequests::class)->request($account, $user->orders()->first()->package, $professional->id, 'annual', 'now', 'Practice request', null, $user, false);

        app(PackageChangeOrders::class)->approve($request->refresh(), $admin);

        Mail::assertQueued(ClientLmsAccessMail::class, function (ClientLmsAccessMail $mail) {
            $html = $mail->render();

            return $mail->upgrade && $mail->envelope()->subject === 'Your Empower LMS access is now on'
                && str_contains($html, 'no new password') && str_contains($html, 'pick your role');
        });
        Mail::assertNotQueued(WelcomeCredentialsMail::class);
        $this->assertSame($passwordHash, $user->fresh()->password);
        $this->assertTrue($user->fresh()->hasLmsAccess());
        $this->assertNoLmsCalls();
    }

    public function test_a_talkehr_order_form_tells_the_client_their_training_access_is_ready(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'external_practice_id' => '42', 'address' => '12 Main St, Austin, TX 78701']);
        $package = Package::factory()->create(['slug' => 'advanced', 'annual_price' => 1299, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 3)
            ->call('continuePartnerCheckout')
            ->assertHasNoErrors();

        Mail::assertQueued(ClientLmsAccessMail::class, fn (ClientLmsAccessMail $mail) => ! $mail->upgrade
            && $mail->envelope()->subject === 'Your Empower LMS training access is ready');
        $this->assertNoLmsCalls();
    }

    public function test_a_client_who_already_had_the_lms_is_not_told_again(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'external_practice_id' => '42']);
        $professional = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id, 'package_id' => $professional->id,
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now()->subMonth(),
        ]);
        $advanced = Package::factory()->create(['slug' => 'advanced', 'annual_price' => 1599, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $advanced->id)
            ->set('billableProviders', 3)
            ->call('continuePartnerCheckout')
            ->assertHasNoErrors();

        Mail::assertNotQueued(ClientLmsAccessMail::class);
    }

    public function test_a_partner_essential_order_says_nothing_about_the_lms(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'external_practice_id' => '7']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->call('continuePartnerCheckout')
            ->assertHasNoErrors();

        Mail::assertNotQueued(ClientLmsAccessMail::class);
        $this->assertNoLmsCalls();
    }
}
