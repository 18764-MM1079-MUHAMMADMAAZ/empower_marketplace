<?php

namespace Tests\Feature;

use App\Enums\AiExtractionStatus;
use App\Enums\BillingCycle;
use App\Enums\CardBrand;
use App\Enums\DocumentType;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\IntakeUploadType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\CareCloudMsaController;
use App\Http\Controllers\OrderFormController;
use App\Jobs\GenerateComplianceDocument;
use App\Jobs\ProcessIntakeUpload;
use App\Mail\AdminIntakeSubmittedMail;
use App\Mail\AdminPaymentReceivedMail;
use App\Mail\ClientPaymentReceiptMail;
use App\Mail\ClientTrialCancelledMail;
use App\Mail\ClientTrialStartedMail;
use App\Mail\OrderFormMail;
use App\Mail\WelcomeCredentialsMail;
use App\Models\ActivityLog;
use App\Models\CompliancePolicy;
use App\Models\DiscountCode;
use App\Models\GeneratedDocument;
use App\Models\IntakeQuestion;
use App\Models\IntakeSection;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\MtbcCardCipher;
use App\Services\OrderFormPdfGenerator;
use Database\Seeders\QuestionnaireSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class PortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(QuestionnaireSeeder::class);
    }

    /**
     * Http::fake() resolves stubs in registration order and stops at the first match, so a
     * blanket default in setUp() can never be overridden by a later, more specific fake in an
     * individual test — every test that reaches pay()'s charge step registers its own.
     */
    /**
     * Also fakes the Empower Payment API's auth/tokenize endpoints: pay() tokenizes the card
     * (for recurring billing) right after a successful charge, so every test reaching pay()'s
     * charge step must have both faked or it'll make a real network call to MTBC's UAT sandbox.
     */
    private function fakeSuccessfulCharge(): void
    {
        Http::fake([
            config('services.clover_mtbc.base_url') => Http::response([
                'status' => true,
                'message' => 'Payment Successful',
                'data' => ['id' => 'TEST_TXN_ID', 'amount' => 1, 'paid' => true, 'status' => 'succeeded'],
            ]),
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/tokenize' => Http::response([
                'status' => true,
                'message' => 'Card tokenized successfully',
                'data' => ['token' => '4111114281501111', 'firstSix' => '411111', 'lastFour' => '1111', 'referenceNumber' => 'REF123'],
            ]),
        ]);
    }

    private function fakeSuccessfulTokenize(): void
    {
        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/tokenize' => Http::response([
                'status' => true,
                'message' => 'Card tokenized successfully',
                'data' => ['token' => '4111114281501111', 'firstSix' => '411111', 'lastFour' => '1111', 'referenceNumber' => 'REF123'],
            ]),
        ]);
    }

    private function fakeSuccessfulDetokenizeAndCharge(): void
    {
        $cipher = new MtbcCardCipher;

        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/detokenize' => Http::response([
                'status' => true,
                'data' => ['value' => $cipher->encrypt('4111111111111111'), 'cvv' => $cipher->encrypt('123'), 'referenceNumber' => 'REF123'],
            ]),
            '*/api/payment/Create_Charge' => Http::response([
                'status' => true,
                'message' => 'Payment Successful',
                'data' => ['id' => 'TEST_RENEWAL_TXN_ID'],
            ]),
        ]);
    }

    // ── Guest access ────────────────────────────────────────────────────────

    public function test_guest_can_view_portal_and_sees_account_creation_fields(): void
    {
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $this->withoutVite()->get(route('portal', ['package' => 'essential']))
            ->assertOk()
            ->assertSee('Account Information')
            ->assertSee('Payment Details');
    }

    public function test_without_a_chosen_package_step_1_asks_for_one_instead_of_defaulting_to_essential(): void
    {
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $this->withoutVite()->get(route('portal'))
            ->assertOk()
            ->assertSee('Choose a package to continue')
            ->assertSeeInOrder(['View', 'packages'])
            ->assertDontSee('Payment Details')
            ->assertDontSee('Selected package: Essential');

        Livewire::test('portal')->assertSet('selectedPackageId', null);
    }

    public function test_a_signed_in_client_with_no_orders_and_no_package_is_asked_to_choose_one(): void
    {
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs(User::factory()->create())
            ->test('portal')
            ->assertSet('selectedPackageId', null)
            ->assertSee('Choose a package to continue');
    }

    public function test_a_package_from_the_link_or_the_remembered_choice_still_selects_it(): void
    {
        $advanced = Package::factory()->create(['slug' => 'advanced', 'annual_price' => 1699, 'is_active' => true]);

        Livewire::withQueryParams(['package' => 'advanced'])->test('portal')->assertSet('selectedPackageId', $advanced->id);

        session(['intended_package' => 'advanced']);
        Livewire::test('portal')->assertSet('selectedPackageId', $advanced->id);
    }

    public function test_paying_without_a_package_is_refused_with_an_error_toast(): void
    {
        Livewire::test('portal')
            ->call('validatePayment', 'Jane', '4242424242424242', '12/30', '123')
            ->assertDispatched('toast', message: 'Please choose a package first.', type: 'error');
    }

    public function test_authenticated_user_sees_portal(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        $this->withoutVite()->actingAs($user)->get(route('portal'))->assertOk();
    }

    public function test_admin_visiting_portal_is_redirected_to_admin_dashboard(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('portal')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_visiting_portal_without_a_practice_creates_one(): void
    {
        $user = User::factory()->create();
        $this->assertNull($user->practice);

        Livewire::actingAs($user)->test('portal');

        $this->assertNotNull($user->fresh()->practice);
    }

    public function test_guest_cannot_call_save_profile_directly(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(HttpException::class);

        Livewire::test('portal')->call('saveProfile');
    }

    public function test_guest_cannot_call_finalize_intake_directly(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(HttpException::class);

        Livewire::test('portal')->call('finalizeIntake');
    }

    public function test_osha_location_can_be_added_even_if_practice_was_missing_on_load(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('portal');
        $practice = $user->fresh()->practice;

        Livewire::actingAs($user)->test('portal.osha-location-modal', ['practiceId' => $practice->id])
            ->dispatch('open-osha-modal')
            ->set('name', 'Main Office')
            ->call('save');

        $this->assertDatabaseHas('osha_locations', [
            'practice_id' => $practice->id,
            'name' => 'Main Office',
        ]);
    }

    public function test_the_osha_location_employee_count_must_be_a_whole_number(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test('portal');
        $practice = $user->fresh()->practice;

        Livewire::actingAs($user)->test('portal.osha-location-modal', ['practiceId' => $practice->id])
            ->dispatch('open-osha-modal')
            ->set('name', 'Main Office')
            ->set('employeesPerYear', 'lots')
            ->call('save')
            ->assertHasErrors(['employeesPerYear'])
            ->set('employeesPerYear', '12')
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_every_checkout_sign_up_field_is_checked_on_the_server(): void
    {
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        $pay = fn (array $over = [], string $cardName = 'Jane Provider') => Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', $over['billableProviders'] ?? 3)
            ->set('accountName', $over['accountName'] ?? 'Jane Provider')
            ->set('accountEmail', $over['accountEmail'] ?? 'jane@practice.com')
            ->set('billingAddress1', $over['billingAddress1'] ?? '7 Clyde Road')
            ->set('billingCity', $over['billingCity'] ?? 'Somerset')
            ->set('billingState', $over['billingState'] ?? 'NJ')
            ->set('billingZip', $over['billingZip'] ?? '08873')
            ->call('pay', $cardName, '4242 4242 4242 4242', '12/99', '123', true);

        $pay(['accountName' => 'J'])->assertHasErrors(['accountName']);
        $pay(['accountName' => 'Jane 99'])->assertHasErrors(['accountName']);
        $pay(['accountName' => str_repeat('a', 101)])->assertHasErrors(['accountName']);
        $pay(['accountEmail' => 'jane@practice'])->assertHasErrors(['accountEmail']);
        $pay(['accountEmail' => 'jane smith@practice.com'])->assertHasErrors(['accountEmail']);
        $pay(['accountEmail' => str_repeat('a', 145).'@x.com'])->assertHasErrors(['accountEmail']);
        $pay(['billableProviders' => 0])->assertHasErrors(['billableProviders']);
        $pay(['billableProviders' => -2])->assertHasErrors(['billableProviders']);
        $pay(['billingAddress1' => '   '])->assertHasErrors(['billingAddress1']);
        $pay(['billingAddress1' => '###'])->assertHasErrors(['billingAddress1']);
        $pay(['billingAddress1' => str_repeat('a', 256)])->assertHasErrors(['billingAddress1']);
        $pay(['billingCity' => '123'])->assertHasErrors(['billingCity']);
        $pay(['billingCity' => '...'])->assertHasErrors(['billingCity']);
        $pay(['billingState' => 'Narnia'])->assertHasErrors(['billingState']);
        $pay(['billingState' => 'ZZ'])->assertHasErrors(['billingState']);
        $pay(['billingZip' => '1234'])->assertHasErrors(['billingZip']);
        $pay(['billingZip' => '12345-678'])->assertHasErrors(['billingZip']);
        $pay([], '')->assertHasErrors(['cardName']);
        $pay([], 'Jane 99')->assertHasErrors(['cardName']);
    }

    public function test_valid_names_cities_states_and_zips_are_accepted_at_checkout(): void
    {
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        $component = Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->set('accountName', "  Mary-Jane O'Brien Jr.  ")
            ->set('accountEmail', 'mary.jane@practice.com')
            ->set('billingAddress1', '12 N. Main St, Suite 4')
            ->set('billingCity', 'St. Louis')
            ->set('billingState', 'Missouri')
            ->set('billingZip', '12345-6789');

        // A state typed or autofilled as its full name is kept as its 2-letter code.
        $component->assertSet('billingState', 'MO');

        $component->call('validatePayment', "Mary-Jane O'Brien", '4242424242424242', '12/99', '123')
            ->assertHasNoErrors(['accountName', 'accountEmail', 'billableProviders', 'billingAddress1', 'billingCity', 'billingState', 'billingZip', 'cardName']);
    }

    public function test_checkout_billing_city_state_and_zip_are_format_checked(): void
    {
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        $component = fn (string $city, string $state, string $zip) => Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 3)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'jane@practice.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', $city)
            ->set('billingState', $state)
            ->set('billingZip', $zip)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/99', '123', true);

        $component('Somerset', 'NJ', '0887')->assertHasErrors(['billingZip']);
        $component('Somerset', 'NJ', 'ABCDE')->assertHasErrors(['billingZip']);
        $component('Some3rset', 'N1', '08873')->assertHasErrors(['billingCity', 'billingState']);
        $component("St. John's", 'New Jersey', '08873-1234')->assertHasNoErrors(['billingCity', 'billingState', 'billingZip']);
    }

    // ── Step 1: Payment ─────────────────────────────────────────────────────

    public function test_guest_paying_creates_account_practice_and_order(): void
    {
        Mail::fake();
        $this->fakeSuccessfulCharge();

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'jane@practice.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertSee('Payment of $999 received')
            ->assertSeeText('Account created for Jane Provider')
            ->assertSeeText('jane@practice.com');

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertNotNull($user);
        $this->assertNotNull($user->practice);
        $this->assertAuthenticatedAs($user);

        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::Paid->value,
            'payment_reference' => 'TEST_TXN_ID',
        ]);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('7 Clyde Road', $order->billing_address['address1']);

        $this->assertDatabaseHas('payment_logs', [
            'user_id' => $user->id,
            'order_id' => $order->id,
            'success' => true,
            'transaction_id' => 'TEST_TXN_ID',
        ]);

        $this->assertNotNull($order->terms_accepted_at);
        $this->assertNotNull($order->terms_accepted_ip);

        $this->assertDatabaseHas('activity_logs', [
            'event_type' => 'order.terms_accepted',
            'user_id' => $user->id,
            'order_id' => $order->id,
        ]);
    }

    public function test_public_launch_gate_replaces_the_payment_form_with_sign_up_for_updates(): void
    {
        config(['app.public_launch_at' => now()->addMonth()]);

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertSee('not quite open to the public yet')
            ->assertSee('Sign up for updates')
            ->assertDontSee('Payment Details')
            ->set('updatesEmail', 'interested@practice.com')
            ->call('signUpForUpdates')
            ->assertHasNoErrors()
            ->assertSeeInOrder(['email you as soon as this', 'package is available']);

        $this->assertDatabaseHas('leads', [
            'email' => 'interested@practice.com',
            'package_interest' => 'essential',
        ]);
    }

    public function test_public_launch_gate_does_not_apply_once_the_date_passes(): void
    {
        config(['app.public_launch_at' => now()->subDay()]);

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertDontSee('not quite open to the public yet')
            ->assertSee('Payment Details');
    }

    public function test_step_1_never_says_payment_of_zero_received_for_a_priced_order_with_nothing_collected(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => null, 'billable_providers_count' => 3]);
        $package = Package::factory()->create(['slug' => 'advanced', 'monthly_price' => 169, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id, 'package_id' => $package->id, 'billing_cycle' => 'monthly',
            'original_price' => 507, 'amount_paid' => 0, 'discount_amount' => 0, 'status' => OrderStatus::Paid,
            'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
        ]);

        Livewire::actingAs($user)->test('portal')->set('orderIds', [$order->id])->set('step', 1)
            ->assertDontSee('Payment of $0')
            ->assertSee('No payment has been collected yet. $507 is due for this order.')
            ->assertSee('Pending')
            ->assertSee('3 providers');
    }

    public function test_carecloud_client_can_enroll_without_payment_and_sends_the_order_form(): void
    {
        Mail::fake();

        $finance = User::factory()->create(['role' => UserRole::Admin, 'email' => 'finance@example.com']);
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id,
            'source_system' => 'cch',
            'billable_providers_count' => 0,
        ]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $page = Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertSee('CareCloud billing')
            ->assertSee('No payment is collected here')
            ->assertDontSee('Payment Details')
            ->set('billableProviders', 4)
            ->assertSee('$999.00 per provider / year')
            ->assertSee('$3,996.00')
            ->call('continuePartnerCheckout')
            ->assertHasNoErrors()
            ->assertSee('Your subscription is connected')
            // The linked card names the cycle the way the rest of the portal does ("Annual"/"Monthly"), not "year"/"month".
            ->assertSee('Annual · 4 billable providers')
            ->assertDontSee('year · 4 billable providers')
            ->assertDontSee('Payment Details');

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(PaymentStatus::ExternallyBilled, $order->payment_status);

        // Finance's copy waits for the client to accept the Terms, so that it shows the acceptance.
        Mail::assertNotQueued(OrderFormMail::class);
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertEquals(3996, (float) $order->original_price);

        $this->assertEquals(0, (float) $order->amount_paid);
        $this->assertNotNull($order->paid_at);
        $this->assertTrue($order->isPaid());
        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'billable_providers_count' => 4,
        ]);

        // The client reads the Terms (the link records it) and accepts them in the popup.
        $this->actingAs($user)->get(route('carecloud.msa'));
        $page->call('acceptPartnerTerms', true)->assertHasNoErrors();

        Mail::assertQueued(OrderFormMail::class, fn (OrderFormMail $mail) => $mail->order->is($order) && $mail->hasTo($finance->email));
        Http::assertNothingSent();
    }

    public function test_a_partner_client_can_choose_monthly_or_annual_billing(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'monthly_price' => 99, 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 2)
            ->assertSee('Billing frequency')
            ->assertSee('9.00 per provider / year')
            ->set('billingCycle', 'monthly')
            ->assertSee('.00 per provider / month')
            ->assertSee('8.00')
            ->call('continuePartnerCheckout')
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(BillingCycle::Monthly, $order->billing_cycle);
        $this->assertEquals(198, (float) $order->original_price);
    }

    public function test_a_partner_order_carries_the_billing_address_the_partner_sent_at_sign_in(): void
    {
        Mail::fake();

        $address = ['address1' => '1701 East South Blvd', 'city' => 'Miami Beach', 'state' => 'FL', 'zip' => '33139-0005'];
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'billable_providers_count' => 1, 'billing_address' => $address]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('continuePartnerCheckout');

        $this->assertSame($address, Order::where('user_id', $user->id)->firstOrFail()->billing_address);
    }

    public function test_a_partner_order_without_a_partner_billing_address_has_none(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'billable_providers_count' => 1]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('continuePartnerCheckout');

        $this->assertNull(Order::where('user_id', $user->id)->firstOrFail()->billing_address);
    }

    public function test_a_provider_count_the_partner_sent_cannot_be_changed_at_partner_checkout(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'billable_providers_count' => 28]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 100, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertSee('data-partner-locked="billable_providers_count"', false)
            ->assertSeeHtml('type="text" value="28" readonly')
            ->assertDontSee('From your CareCloud account. To change it, update it there.')
            ->assertDontSeeHtml('aria-label="More providers"')
            ->call('incrementProviders')
            ->assertSet('billableProviders', 28)
            ->set('billableProviders', 3)
            ->call('continuePartnerCheckout')
            ->assertHasNoErrors();

        $this->assertEquals(2800, (float) Order::where('user_id', $user->id)->firstOrFail()->original_price);
        $this->assertSame(28, $user->practice->fresh()->billable_providers_count);
    }

    public function test_a_provider_count_the_partner_is_blank_stays_editable_at_partner_checkout(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 100, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertDontSee('data-partner-locked="billable_providers_count"', false)
            ->call('incrementProviders')
            ->assertSet('billableProviders', 1);
    }

    public function test_a_partner_client_accepts_the_terms_in_a_popup_before_the_practice_intake(): void
    {
        Mail::fake();
        session()->forget(CareCloudMsaController::SESSION_KEY);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance', 'annual_price' => 100, 'is_active' => true]);

        // The popup comes with Continue on the plan screen, before anything is linked.
        $page = Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 2)
            ->assertSeeHtml('data-partner-terms-open')
            ->assertSeeHtml('data-partner-terms')
            ->assertDontSeeHtml('data-order-form-link')
            ->assertDontSee('Order Form')
            ->assertSee('I agree to the MSA, BAA and PST.')
            ->assertSee('Before you start your practice intake');
        $this->assertSame(0, Order::where('user_id', $user->id)->count());

        // Box not ticked.
        $page->call('acceptPartnerTerms', false)->assertHasErrors(['termsAccepted'])->assertSet('step', 1);

        // Ticked, but the Terms & Conditions were never opened.
        $page->call('acceptPartnerTerms', true)
            ->assertHasErrors(['termsAccepted'])
            ->assertSee('Please open and review the MSA, BAA and PST before agreeing to them.')
            ->assertSet('step', 1);
        $this->assertSame(0, Order::where('user_id', $user->id)->count());

        // Opened (the link goes through this route), then agreed.
        $this->actingAs($user)->get(route('carecloud.msa'));
        $page->call('acceptPartnerTerms', true)->assertHasNoErrors()->assertSet('step', 2);

        $order = Order::where('user_id', $user->id)->sole();
        $this->assertNotNull($order->terms_accepted_at);
        $this->assertNotNull($order->terms_accepted_ip);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'order.terms_accepted', 'order_id' => $order->id, 'user_id' => $user->id]);
        $this->assertSame(PaymentStatus::ExternallyBilled, $order->payment_status);
        $this->assertSame(0.0, (float) $order->amount_paid);

        // Asked once: back on Step 1 the ordinary button is there, and it goes straight on.
        $page->dispatch('go-to-payment-step')
            ->assertSet('step', 1)
            ->assertDontSeeHtml('data-partner-terms-open')
            ->call('goToStep', 2)
            ->assertSet('step', 2);
        $this->assertSame(1, ActivityLog::where('event_type', 'order.terms_accepted')->count());
    }

    public function test_a_direct_client_cannot_use_the_partner_terms_action(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)->test('portal')->call('acceptPartnerTerms', true)->assertForbidden();
    }

    public function test_the_intake_back_button_returns_to_step_1_and_continue_goes_forward_again(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 100, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 2)
            ->call('continuePartnerCheckout')
            // The first time, the Terms & Conditions popup stands between Step 1 and the intake.
            ->call('acceptPartnerTerms', true)
            ->assertSet('step', 2)
            // The wizard's "Back to checkout" button dispatches this event.
            ->dispatch('go-to-payment-step')
            ->assertSet('step', 1)
            ->assertSee('Your subscription is connected')
            ->call('goToStep', 2)
            ->assertSet('step', 2);
    }

    public function test_a_linked_partner_client_can_switch_between_the_two_step_1_screens(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 100, 'is_active' => true]);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertSee('Confirm your Empower plan')
            ->assertDontSeeHtml('data-back-to-plan')
            ->assertDontSeeHtml('data-forward-to-connected')
            ->set('billableProviders', 2)
            ->call('continuePartnerCheckout')
            ->assertSee('Your subscription is connected')
            ->assertSeeHtml('data-back-to-plan')
            ->set('reviewingPartnerPlan', true)
            ->assertSee('Confirm your Empower plan')
            ->assertSeeHtml('data-plan-review')
            ->assertSeeHtml('data-partner-terms-open')
            ->assertDontSee('Change package')
            ->set('reviewingPartnerPlan', false)
            ->assertSee('Your subscription is connected');
    }

    public function test_a_partner_package_without_monthly_pricing_says_it_is_billed_annually(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'billable_providers_count' => 1]);
        $package = Package::factory()->create(['slug' => 'essential', 'monthly_price' => null, 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertSee('This package is billed annually.')
            ->assertDontSee('Monthly');
    }

    public function test_linking_a_partner_subscription_refreshes_the_header_lms_button_without_a_reload(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'billable_providers_count' => 1]);
        $package = Package::factory()->create(['slug' => 'advanced', 'monthly_price' => 99, 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)->test('header-lms-button')
            ->assertSee('data-lms-button-locked', false)
            ->assertDontSee('data-lms-button ', false);

        Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 2)
            ->call('continuePartnerCheckout')
            ->assertDispatched('lms-access-changed');

        Livewire::actingAs($user)->test('header-lms-button')
            ->call('refreshAccess')
            ->assertSee('data-lms-button', false)
            ->assertDontSee('data-lms-button-locked', false);
    }

    public function test_partner_client_cannot_invoke_card_payment_directly(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['payment']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
        Http::assertNothingSent();
    }

    public function test_guest_paying_emails_the_generated_password_and_it_works_for_login(): void
    {
        Mail::fake();
        $this->fakeSuccessfulCharge();

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'jane@practice.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        $capturedPassword = null;

        Mail::assertQueued(WelcomeCredentialsMail::class, function ($mail) use (&$capturedPassword) {
            $capturedPassword = $mail->password;

            return $mail->hasTo('jane@practice.com') && strlen($mail->password) >= 16;
        });

        $user = User::where('email', 'jane@practice.com')->first();

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', $capturedPassword)
            ->call('login')
            // The emailed password is temporary: first login goes to My Account to replace it.
            ->assertRedirect(route('account').'#security');
    }

    public function test_guest_pay_requires_account_fields(): void
    {
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123')
            ->assertHasErrors(['accountName', 'accountEmail']);
    }

    public function test_guest_pay_rejects_duplicate_email(): void
    {
        Mail::fake();

        User::factory()->create(['email' => 'taken@example.com']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'taken@example.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123')
            ->assertHasErrors(['accountEmail']);

        Mail::assertNothingOutgoing();
    }

    public function test_authenticated_user_paying_does_not_require_account_fields(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();
    }

    public function test_paying_creates_order_and_shows_confirmation_on_step_1(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create([
            'slug' => 'essential',
            'annual_price' => 999,
            'is_active' => true,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertSet('step', 1)
            ->assertSee('Payment of $999 received')
            ->assertDontSee('Account created for');

        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::Paid->value,
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'event_type' => 'order.paid',
        ]);
    }

    public function test_paying_charges_per_provider_and_persists_the_count(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 1]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 3)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertSee('Payment of $2,997 received')
            ->assertSeeText('3 providers');

        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'package_id' => $package->id,
            'original_price' => 2997,
            'amount_paid' => 2997,
        ]);

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'billable_providers_count' => 3,
        ]);

        Http::assertSent(fn ($request) => ($request['amount'] ?? null) === 2997.0);
    }

    public function test_paying_notifies_every_admin_by_email(): void
    {
        Mail::fake();
        $this->fakeSuccessfulCharge();

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $otherAdmin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        Mail::assertQueued(AdminPaymentReceivedMail::class, fn ($mail) => $mail->hasTo($admin->email));
        Mail::assertQueued(AdminPaymentReceivedMail::class, fn ($mail) => $mail->hasTo($otherAdmin->email));
        Mail::assertNotQueued(AdminPaymentReceivedMail::class, fn ($mail) => $mail->hasTo($user->email));

        $order = Order::where('user_id', $user->id)->firstOrFail();
        Mail::assertQueued(OrderFormMail::class, fn ($mail) => $mail->order->is($order) && $mail->hasTo($admin->email) && $mail->hasTo($otherAdmin->email) && ! $mail->hasTo($user->email));
    }

    public function test_paying_also_creates_an_in_app_notification_for_every_admin(): void
    {
        $this->fakeSuccessfulCharge();

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        $this->assertSame(1, $admin->fresh()->unreadNotifications()->count());
        $this->assertSame('Payment received', $admin->fresh()->notifications()->first()->data['title']);
    }

    public function test_paying_emails_the_client_a_receipt_with_a_pdf_attached(): void
    {
        Mail::fake();
        $this->fakeSuccessfulCharge();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        Mail::assertQueued(ClientPaymentReceiptMail::class, fn ($mail) => $mail->hasTo($user->email));
    }

    public function test_continuing_after_payment_advances_to_step_2(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 1)
            ->call('goToStep', 2)
            ->assertSet('step', 2);
    }

    public function test_registering_with_a_package_preselects_it_on_the_payment_step(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $this->withoutVite()->actingAs($user)->get('/portal?package=essential')
            ->assertOk()
            ->assertSee('Payment Details');
    }

    public function test_falls_back_to_session_intended_package_when_no_query_string(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        session(['intended_package' => 'essential']);

        $this->withoutVite()->actingAs($user)->get('/portal')
            ->assertOk()
            ->assertSee('Payment Details');

        $this->assertNull(session('intended_package'));
    }

    public function test_selecting_a_different_package_after_an_existing_purchase_goes_to_the_change_request(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $this->makeApprovedOrder($user);
        Package::factory()->create(['slug' => 'advanced', 'annual_price' => 2499, 'is_active' => true]);

        // No second checkout or intake: a client with a package changes it by request.
        Livewire::withQueryParams(['package' => 'advanced'])->actingAs($user)->test('portal')->assertRedirect(route('account', ['change' => 1, 'package' => 'advanced']).'#plan');
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_selecting_an_already_purchased_package_returns_to_its_existing_order(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $this->makeApprovedOrder($user);

        $this->withoutVite()->actingAs($user)->get('/portal?package=essential')
            ->assertOk()
            ->assertSee('Welcome back');
    }

    public function test_pay_requires_package_and_card_fields(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->call('pay')
            ->assertHasErrors(['selectedPackageId', 'cardName', 'cardNumber', 'cardExpiry', 'cardCvc']);
    }

    public function test_checkout_requires_billable_provider_count_before_processing_payment(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('billableProviders', 0)
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['billableProviders']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
    }

    public function test_free_trial_requires_billable_provider_count_before_tokenizing(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 0]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['billableProviders']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
        Http::assertNothingSent();
    }

    public function test_a_discount_code_only_applies_to_customers_of_its_own_domain(): void
    {
        $talkehrUser = User::factory()->create();
        Practice::factory()->create(['user_id' => $talkehrUser->id, 'source_system' => 'talkehr']);
        $marketplaceUser = User::factory()->create();
        Practice::factory()->create(['user_id' => $marketplaceUser->id, 'source_system' => null]);
        $code = DiscountCode::factory()->create(['code' => 'TEHR10', 'source' => 'talkehr']);

        Livewire::actingAs($talkehrUser)->test('portal')
            ->set('discountCodeInput', 'tehr10')->call('applyDiscountCode')
            ->assertHasNoErrors()->assertSet('appliedDiscountCodeId', $code->id);

        Livewire::actingAs($marketplaceUser)->test('portal')
            ->set('discountCodeInput', 'TEHR10')->call('applyDiscountCode')
            ->assertHasErrors(['discountCodeInput'])->assertSet('appliedDiscountCodeId', null);
    }

    public function test_a_partner_client_can_apply_their_domains_percentage_code_and_the_order_records_the_discount(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'external_practice_id' => '42', 'billable_providers_count' => 2]);
        $package = Package::factory()->create(['slug' => 'advanced', 'annual_price' => 1000, 'is_active' => true]);
        $code = DiscountCode::factory()->create(['code' => 'TEHR10', 'source' => 'talkehr', 'percentage' => 10]);
        DiscountCode::factory()->create(['code' => 'MKT10', 'source' => 'marketplace']);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TEHRTRIAL', 'source' => 'talkehr']);

        $component = Livewire::actingAs($user)->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 2);

        // Another domain's code, and a free trial, are both refused.
        $component->set('discountCodeInput', 'MKT10')->call('applyDiscountCode')->assertHasErrors(['discountCodeInput']);
        $component->set('discountCodeInput', 'TEHRTRIAL')->call('applyDiscountCode')->assertHasErrors(['discountCodeInput']);

        $component->set('discountCodeInput', 'tehr10')->call('applyDiscountCode')
            ->assertHasNoErrors()->assertSet('appliedDiscountCodeId', $code->id)
            ->call('continuePartnerCheckout')->assertHasNoErrors();

        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id, 'payment_status' => 'externally_billed', 'amount_paid' => 0,
            'original_price' => 2000, 'discount_amount' => 200, 'discount_code' => 'TEHR10', 'discount_percentage' => 10,
        ]);
        $this->assertSame(1, $code->fresh()->used_count);
    }

    public function test_new_practices_default_to_an_unanswered_provider_count(): void
    {
        $user = User::factory()->create();

        $practice = Practice::create([
            'user_id' => $user->id,
            'name' => 'New Practice',
        ]);

        $this->assertSame(0, $practice->refresh()->billable_providers_count);
    }

    /**
     * Regression test: card field errors previously vanished the moment any other Livewire
     * request fired (e.g. live-validating an unrelated field), because Livewire only persists
     * error-bag entries for real bound properties across requests — and cardName/cardNumber/
     * etc. are deliberately not properties (see pay()'s docblock). See $cardErrors + boot().
     */
    public function test_card_field_errors_survive_editing_an_unrelated_live_validated_field(): void
    {
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay')
            ->assertHasErrors(['cardName', 'cardNumber', 'cardExpiry', 'cardCvc', 'accountName', 'accountEmail'])
            ->set('accountName', 'Jane Provider')
            ->assertHasNoErrors(['accountName'])
            ->assertHasErrors(['cardName', 'cardNumber', 'cardExpiry', 'cardCvc']);
    }

    /**
     * Card number/expiry/CVC are deliberately NOT bound Livewire properties (see pay()'s
     * docblock), so they can no longer validate live as the client types — only the billing
     * address fields (never cardholder data) can. This test replaces the old card-focused one.
     */
    public function test_billing_fields_validate_live_without_calling_pay(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '')
            ->assertHasErrors(['billingAddress1'])
            ->set('billingAddress1', '7 Clyde Road')
            ->assertHasNoErrors(['billingAddress1'])
            ->set('billingZip', str_repeat('1', 25))
            ->assertHasErrors(['billingZip']);
    }

    public function test_guest_account_fields_validate_live_without_calling_pay(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('accountName', '')
            ->assertHasErrors(['accountName'])
            ->set('accountName', 'Jane Provider')
            ->assertHasNoErrors(['accountName'])
            ->set('accountEmail', 'taken@example.com')
            ->assertHasErrors(['accountEmail'])
            ->set('accountEmail', 'jane@practice.com')
            ->assertHasNoErrors(['accountEmail']);
    }

    /** Regression test: Laravel's default "email" rule uses lenient RFC validation, which
     *  allows a domain with no TLD at all (e.g. "jane@gmail" passes). Requiring the "filter"
     *  driver too (PHP's filter_var) catches this. */
    public function test_account_email_requires_a_full_domain_with_a_tld(): void
    {
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('accountEmail', 'jane@gmail')
            ->assertHasErrors(['accountEmail'])
            ->set('accountEmail', 'jane@gmail.com')
            ->assertHasNoErrors(['accountEmail']);
    }

    public function test_pay_rejects_a_card_number_with_the_wrong_digit_count(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '4242', '12/27', '123')
            ->assertHasErrors(['cardNumber']);
    }

    public function test_pay_rejects_a_card_number_that_is_not_exactly_16_digits(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '424242424242424', '12/27', '123')
            ->assertHasErrors(['cardNumber']);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '42424242424242424', '12/27', '123')
            ->assertHasErrors(['cardNumber']);
    }

    public function test_pay_accepts_a_spaced_out_card_number(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors(['cardNumber']);
    }

    public function test_pay_rejects_an_expiry_month_outside_01_to_12(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '13/27', '123')
            ->assertHasErrors(['cardExpiry']);
    }

    public function test_pay_rejects_an_expired_card(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '01/20', '123')
            ->assertHasErrors(['cardExpiry']);
    }

    /** Regression test: the expiry check used to compare only the year, so a card expiring
     *  earlier in the *current* year (e.g. May when it's now August) was never flagged. */
    public function test_pay_rejects_a_card_that_expired_earlier_this_year(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $expiry = now()->subMonth()->format('m/y');

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', $expiry, '123')
            ->assertHasErrors(['cardExpiry']);
    }

    public function test_pay_accepts_a_card_expiring_this_month(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $expiry = now()->format('m/y');

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', $expiry, '123', true)
            ->assertHasNoErrors(['cardExpiry']);
    }

    public function test_pay_rejects_a_cvc_that_is_too_short(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '12')
            ->assertHasErrors(['cardCvc']);
    }

    public function test_a_declined_charge_shows_an_error_and_creates_no_order(): void
    {
        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            config('services.clover_mtbc.base_url') => Http::response([
                'status' => false,
                'message' => 'Your card was declined.',
                'data' => null,
            ], 400),
        ]);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['payment']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);

        $this->assertDatabaseHas('payment_logs', [
            'user_id' => $user->id,
            'order_id' => null,
            'success' => false,
            'message' => 'Your card was declined.',
        ]);
    }

    public function test_a_declined_charge_shows_both_a_field_reason_and_a_reassurance_banner(): void
    {
        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            config('services.clover_mtbc.base_url') => Http::response([
                'status' => false,
                'message' => 'Insufficient funds.',
                'data' => null,
            ], 400),
        ]);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        $component = Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        $this->assertSame('Insufficient funds.', $component->errors()->first('cardNumber'));
        $this->assertSame("Payment didn't go through. You haven't been charged.", $component->errors()->first('payment'));
    }

    public function test_a_declined_charge_for_a_guest_creates_no_account(): void
    {
        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            config('services.clover_mtbc.base_url') => Http::response(['status' => false, 'message' => 'Card declined.', 'data' => null], 400),
        ]);

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'jane@practice.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['payment']);

        $this->assertDatabaseMissing('users', ['email' => 'jane@practice.com']);
        $this->assertGuest();

        $this->assertDatabaseHas('payment_logs', [
            'user_id' => null,
            'guest_email' => 'jane@practice.com',
            'success' => false,
            'message' => 'Card declined.',
        ]);
    }

    public function test_paying_charges_exactly_once_for_the_selected_packages_price(): void
    {
        $this->fakeSuccessfulCharge();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        // The charge itself must still fire exactly once (not once per package); the other two
        // requests are the tokenize call afterward for recurring billing (an access-token fetch,
        // then the tokenize call itself).
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => ($request['amount'] ?? null) === 1299.0);
    }

    public function test_paying_prefills_step_2_practice_address_with_the_full_billing_address(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'address' => null]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertSet('practiceAddress', '7 Clyde Road, Somerset, NJ, 08873');
    }

    public function test_pay_requires_terms_to_be_accepted(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123')
            ->assertHasErrors(['termsAccepted']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
    }

    public function test_pay_requires_the_carecloud_msa_to_have_been_opened(): void
    {
        $this->fakeSuccessfulCharge();
        session()->forget(CareCloudMsaController::SESSION_KEY);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->assertSeeHtml('href="'.route('carecloud.msa').'"')
            ->assertSee('Before we process your payment, please confirm you agree to our Terms &amp; Conditions.', false)
            ->assertSee('Read the Terms &amp; Conditions', false)
            ->assertDontSee('MSA')
            ->assertSee('Please open and review the Terms &amp; Conditions before agreeing.', false)
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['termsAccepted'])
            ->assertSee('Please open and review the Terms &amp; Conditions before agreeing to them.', false);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
    }

    public function test_free_trial_requires_the_carecloud_msa_to_have_been_opened(): void
    {
        $this->fakeSuccessfulTokenize();
        session()->forget(CareCloudMsaController::SESSION_KEY);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['termsAccepted']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
    }

    public function test_opening_the_carecloud_msa_link_records_it_and_redirects_to_the_msa(): void
    {
        config(['services.carecloud.msa_url' => 'https://carecloud.example/msa']);
        session()->forget(CareCloudMsaController::SESSION_KEY);

        $this->get(route('carecloud.msa'))
            ->assertRedirect('https://carecloud.example/msa')
            ->assertSessionHas(CareCloudMsaController::SESSION_KEY);
    }

    public function test_pay_succeeds_when_terms_are_accepted(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();
    }

    public function test_accepting_terms_is_recorded_on_the_order(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertNotNull($order->terms_accepted_at);
        $this->assertSame('127.0.0.1', $order->terms_accepted_ip);
    }

    public function test_validate_payment_passes_and_charges_nothing_when_fields_are_valid(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('validatePayment', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123')
            ->assertHasNoErrors();

        Http::assertNothingSent();
        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
    }

    public function test_validate_payment_reports_an_invalid_card_number_without_opening_the_terms_step(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('validatePayment', 'Jane Provider', '4242', '12/27', '123')
            ->assertHasErrors(['cardNumber']);
    }

    // ── Discount codes ──────────────────────────────────────────────────────

    public function test_applying_a_valid_discount_code_reduces_the_total(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $discountCode = DiscountCode::factory()->create(['code' => 'SAVE20', 'percentage' => 20]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'save20')
            ->call('applyDiscountCode')
            ->assertHasNoErrors()
            ->assertSet('appliedDiscountCodeId', $discountCode->id)
            ->assertSee('-$199.80')
            ->assertSee('$799.20');
    }

    public function test_removing_a_discount_code_restores_the_full_total(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $discountCode = DiscountCode::factory()->create(['code' => 'SAVE20', 'percentage' => 20]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'SAVE20')
            ->call('applyDiscountCode')
            ->assertSet('appliedDiscountCodeId', $discountCode->id)
            ->call('removeDiscountCode')
            ->assertSet('appliedDiscountCodeId', null)
            ->assertSee('$999');
    }

    public function test_applying_an_invalid_discount_code_shows_an_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'NOPE123')
            ->call('applyDiscountCode')
            ->assertHasErrors(['discountCodeInput'])
            ->assertSee('This discount code is invalid.');
    }

    public function test_applying_an_expired_discount_code_shows_an_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->create(['code' => 'OLD10', 'percentage' => 10, 'expires_at' => now()->subDay()]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'OLD10')
            ->call('applyDiscountCode')
            ->assertHasErrors(['discountCodeInput'])
            ->assertSee('This discount code has expired.');
    }

    public function test_applying_an_inactive_discount_code_shows_an_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->create(['code' => 'OFF10', 'percentage' => 10, 'is_active' => false]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'OFF10')
            ->call('applyDiscountCode')
            ->assertHasErrors(['discountCodeInput'])
            ->assertSee('This discount code is inactive.');
    }

    public function test_applying_a_discount_code_that_reached_its_usage_limit_shows_an_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->create(['code' => 'LIMIT1', 'percentage' => 10, 'max_uses' => 1, 'used_count' => 1]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'LIMIT1')
            ->call('applyDiscountCode')
            ->assertHasErrors(['discountCodeInput'])
            ->assertSee('This discount code has reached its usage limit.');
    }

    public function test_applying_a_discount_code_that_is_not_yet_active_shows_an_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->create(['code' => 'FUTURE10', 'percentage' => 10, 'starts_at' => now()->addWeek()]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'FUTURE10')
            ->call('applyDiscountCode')
            ->assertHasErrors(['discountCodeInput'])
            ->assertSee('This discount code is not active yet. It can be used from '.now()->addWeek()->startOfDay()->format('M j, Y'));
    }

    /**
     * QA: a code whose "Valid From" is today (saved by the admin form as a bare date) was rejected
     * as "not yet active", and one whose "Expires On" is today was already "expired". Both dates
     * are whole days.
     */
    public function test_a_discount_code_works_all_day_on_its_valid_from_and_expires_on_dates(): void
    {
        $this->travelTo(now()->setTime(15, 30));
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->create(['code' => 'TODAYONLY', 'percentage' => 10, 'starts_at' => now()->format('Y-m-d'), 'expires_at' => now()->format('Y-m-d')]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'TODAYONLY')
            ->call('applyDiscountCode')
            ->assertHasNoErrors();

        $this->travelTo(now()->addDay()->startOfDay()->addMinute());
        $this->assertTrue(DiscountCode::where('code', 'TODAYONLY')->first()->isExpired());
    }

    public function test_a_discount_code_dated_for_tomorrow_is_not_usable_yet_and_shows_as_scheduled_to_admins(): void
    {
        $code = DiscountCode::factory()->create(['code' => 'TOMORROW', 'percentage' => 10, 'starts_at' => now()->addDay()->format('Y-m-d')]);

        $this->assertTrue($code->hasNotStarted());
        $this->assertFalse($code->isCurrentlyValid());

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->get(route('admin.discount-codes'))->assertOk()->assertSee('Scheduled');

        $this->travelTo(now()->addDay()->startOfDay());
        $this->assertTrue($code->fresh()->isCurrentlyValid());
    }

    public function test_paying_with_a_valid_discount_code_charges_the_discounted_amount_and_records_it(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $discountCode = DiscountCode::factory()->create(['code' => 'SAVE20', 'percentage' => 20]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'SAVE20')
            ->call('applyDiscountCode')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        Http::assertSent(fn ($request) => ($request['amount'] ?? null) === 799.2);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('799.20', $order->amount_paid);
        $this->assertSame('999.00', $order->original_price);
        $this->assertSame('199.80', $order->discount_amount);
        $this->assertSame('SAVE20', $order->discount_code);
        $this->assertSame(20, $order->discount_percentage);
        $this->assertSame($discountCode->id, $order->discount_code_id);

        $this->assertSame(1, $discountCode->fresh()->used_count);
    }

    public function test_paying_rejects_a_discount_code_that_was_deactivated_after_being_applied(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $discountCode = DiscountCode::factory()->create(['code' => 'SAVE20', 'percentage' => 20]);

        $component = Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'SAVE20')
            ->call('applyDiscountCode')
            ->assertHasNoErrors();

        // Simulates an admin deactivating the code in the time between the client applying it
        // and actually submitting payment — pay() must re-check, not trust the earlier apply.
        $discountCode->update(['is_active' => false]);

        $component->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['discountCodeInput']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
        Http::assertNothingSent();
    }

    public function test_revisiting_portal_before_saving_profile_prefills_practice_address_from_checkout(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'address' => null]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::Paid,
            'status' => OrderStatus::Paid,
            'billing_address' => ['name' => 'Jane Provider', 'address1' => '7 Clyde Road', 'city' => 'Somerset', 'state' => 'NJ', 'zip' => '08873'],
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('practiceAddress', '7 Clyde Road, Somerset, NJ, 08873');
    }

    // ── Billing cycle ────────────────────────────────────────────────────────

    /**
     * The Annually/Monthly toggle was removed from Step 1 — the cycle is now chosen on the
     * pricing page and carried into checkout via the billing_cycle query param instead.
     */
    public function test_billing_cycle_toggle_no_longer_renders_in_step_1(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->assertSet('billingCycle', 'annual')
            ->assertDontSee('Please choose your billing cycle');
    }

    public function test_billing_cycle_is_set_from_the_query_string_carried_over_from_the_pricing_page(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);

        $this->withoutVite()->actingAs($user)->get('/portal?package=essential&billing_cycle=monthly')
            ->assertOk()
            ->assertSee('$100')
            ->assertSee('/ month', false);
    }

    public function test_an_invalid_billing_cycle_query_value_falls_back_to_the_annual_default(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);

        $this->withoutVite()->actingAs($user)->get('/portal?package=essential&billing_cycle=garbage')
            ->assertOk()
            ->assertSee('$999')
            ->assertSee('/ year', false);
    }

    public function test_selecting_monthly_billing_updates_the_displayed_price_and_discount(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);
        DiscountCode::factory()->create(['code' => 'SAVE20', 'percentage' => 20]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'SAVE20')
            ->call('applyDiscountCode')
            ->set('billingCycle', 'monthly')
            ->assertSee('-$20.00')
            ->assertSee('$80.00');
    }

    public function test_switching_to_a_package_without_monthly_pricing_resets_billing_cycle_to_annual(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $monthlyPackage = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);
        $annualOnlyPackage = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'monthly_price' => null, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $monthlyPackage->id)
            ->set('billingCycle', 'monthly')
            ->assertSet('billingCycle', 'monthly')
            ->set('selectedPackageId', $annualOnlyPackage->id)
            ->assertSet('billingCycle', 'annual');
    }

    public function test_paying_monthly_charges_the_flat_monthly_price_and_persists_the_cycle(): void
    {
        $this->fakeSuccessfulCharge();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'monthly_price' => 129, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingCycle', 'monthly')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        Http::assertSent(fn ($request) => ($request['amount'] ?? null) === 129.0);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(BillingCycle::Monthly, $order->billing_cycle);
        $this->assertEquals(129.0, (float) $order->original_price);
        $this->assertEquals(129.0, (float) $order->amount_paid);

        // Recurring billing: a direct-pay order now also tokenizes its card and schedules the
        // next renewal exactly like the free-trial-converted path does.
        $this->assertSame('4111114281501111', $order->clover_card_token);
        $this->assertSame('1111', $order->card_last_four);
        $this->assertSame(CardBrand::Visa, $order->card_brand);
        $this->assertSame('Jane Provider', $order->card_holder_name);
        $this->assertSame('REF123', $order->mtbc_reference_number);
        $this->assertNotNull($order->next_bill_date);
        $this->assertTrue($order->next_bill_date->isSameDay(now()->addMonth()));
    }

    public function test_a_forged_monthly_billing_cycle_is_clamped_back_to_annual_when_the_package_has_no_monthly_price(): void
    {
        $this->fakeSuccessfulCharge();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => null, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            // Never reachable via the UI (the toggle doesn't render for this package) — simulates
            // a forged Livewire request bypassing the client-side hide.
            ->set('billingCycle', 'monthly')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(BillingCycle::Annual, $order->billing_cycle);
        $this->assertEquals(999.0, (float) $order->original_price);
    }

    public function test_paying_annually_stores_a_reusable_card_token_and_schedules_the_next_renewal(): void
    {
        $this->fakeSuccessfulCharge();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('4111114281501111', $order->clover_card_token);
        $this->assertSame(12, $order->card_expiry_month);
        $this->assertSame(2027, $order->card_expiry_year);
        $this->assertSame('1111', $order->card_last_four);
        $this->assertSame('REF123', $order->mtbc_reference_number);
        $this->assertNotNull($order->next_bill_date);
        $this->assertTrue($order->next_bill_date->isSameDay(now()->addYear()));
    }

    public function test_pay_still_completes_checkout_when_tokenizing_the_card_for_renewal_fails(): void
    {
        Http::fake([
            config('services.clover_mtbc.base_url') => Http::response([
                'status' => true,
                'message' => 'Payment Successful',
                'data' => ['id' => 'TEST_TXN_ID'],
            ]),
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/tokenize' => Http::response(['status' => false, 'message' => 'Invalid card number', 'data' => null]),
        ]);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        // The charge already succeeded above, so a tokenize failure must not surface as a
        // checkout error — the client already paid and expects a completed order.
        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertNull($order->clover_card_token);
        $this->assertNotNull($order->next_bill_date);
    }

    public function test_free_trial_checkout_on_monthly_billing_freezes_the_monthly_price_and_persists_the_cycle(): void
    {
        Mail::fake();
        $this->fakeSuccessfulTokenize();

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingCycle', 'monthly')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(BillingCycle::Monthly, $order->billing_cycle);
        $this->assertEquals(100.0, (float) $order->original_price);
        $this->assertEquals(0, (float) $order->amount_paid);
    }

    public function test_proceed_with_payment_on_a_monthly_trial_advances_next_bill_date_by_one_month(): void
    {
        Mail::fake();
        $this->fakeSuccessfulDetokenizeAndCharge();

        $package = Package::factory()->create(['annual_price' => 999, 'monthly_price' => 100, 'is_active' => true]);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'billing_cycle' => BillingCycle::Monthly,
            'original_price' => 100,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->call('convertTrialToPaid', $order->id)
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertEquals(100.0, (float) $order->amount_paid);
        $this->assertTrue($order->next_bill_date->isSameDay(now()->addMonth()));
    }

    // ── Free trial checkout ─────────────────────────────────────────────────

    public function test_applying_a_free_trial_code_succeeds(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->assertHasNoErrors()
            ->assertSet('appliedDiscountCodeId', fn ($id) => $id !== null)
            ->assertSee('Free Trial (TRIAL30)')
            ->assertSee('Due Today')
            ->assertSee('$0.00')
            ->assertSee('Start Free Trial');
    }

    public function test_free_trial_checkout_tokenizes_card_and_creates_trialing_order(): void
    {
        Mail::fake();
        $this->fakeSuccessfulTokenize();

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();

        $this->assertSame(PaymentStatus::Trialing, $order->payment_status);
        $this->assertEquals(0, (float) $order->amount_paid);
        $this->assertSame('4111114281501111', $order->clover_card_token);
        $this->assertSame(12, $order->card_expiry_month);
        $this->assertSame(2027, $order->card_expiry_year);
        $this->assertSame('1111', $order->card_last_four);
        $this->assertSame(CardBrand::Visa, $order->card_brand);
        $this->assertSame('Jane Provider', $order->card_holder_name);
        $this->assertSame('REF123', $order->mtbc_reference_number);
        $this->assertNotNull($order->trial_ends_at);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $order->trial_ends_at->timestamp, 5);

        Mail::assertQueued(ClientTrialStartedMail::class);
    }

    public function test_free_trial_checkout_freezes_the_per_provider_price_and_persists_the_count(): void
    {
        Mail::fake();
        $this->fakeSuccessfulTokenize();

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 1]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 4)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $order = Order::where('user_id', $user->id)->firstOrFail();

        $this->assertEquals(0, (float) $order->amount_paid);
        $this->assertEquals(3996, (float) $order->original_price);
        $this->assertEquals(3996, (float) $order->discount_amount);

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'billable_providers_count' => 4,
        ]);
    }

    public function test_free_trial_checkout_fails_gracefully_when_tokenize_fails(): void
    {
        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/tokenize' => Http::response(['status' => false, 'message' => 'Invalid card number', 'data' => null]),
        ]);

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasErrors(['payment']);

        $this->assertDatabaseMissing('orders', ['user_id' => $user->id]);
    }

    public function test_guest_can_start_free_trial_and_account_is_created(): void
    {
        Mail::fake();
        $this->fakeSuccessfulTokenize();

        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        Livewire::test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billableProviders', 1)
            ->set('accountName', 'Jane Provider')
            ->set('accountEmail', 'jane@practice.com')
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        $user = User::where('email', 'jane@practice.com')->first();
        $this->assertNotNull($user);
        $this->assertNotNull($user->practice);
        $this->assertAuthenticatedAs($user);
    }

    public function test_proceed_with_payment_converts_trial_to_paid(): void
    {
        Mail::fake();
        $this->fakeSuccessfulDetokenizeAndCharge();

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $package = Package::factory()->create(['annual_price' => 999, 'is_active' => true]);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'original_price' => 999,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->call('convertTrialToPaid', $order->id)
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertNotNull($order->trial_confirmed_at);
        $this->assertNotNull($order->next_bill_date);
        $this->assertEquals(999.0, (float) $order->amount_paid);

        Mail::assertQueued(ClientPaymentReceiptMail::class);
        $this->assertSame(1, $admin->fresh()->unreadNotifications()->count());
    }

    public function test_proceed_with_payment_shows_decline_message_on_failed_conversion(): void
    {
        $cipher = new MtbcCardCipher;

        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/detokenize' => Http::response([
                'status' => true,
                'data' => ['value' => $cipher->encrypt('4111111111111111'), 'cvv' => $cipher->encrypt('123'), 'referenceNumber' => 'REF123'],
            ]),
            '*/api/payment/Create_Charge' => Http::response(['status' => false, 'message' => 'Card declined', 'data' => null], 400),
        ]);

        $package = Package::factory()->create(['annual_price' => 999, 'is_active' => true]);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'original_price' => 999,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->call('convertTrialToPaid', $order->id)
            ->assertHasErrors(['payment']);

        $order->refresh();
        $this->assertSame(PaymentStatus::Trialing, $order->payment_status);
    }

    public function test_client_can_update_the_stored_card_on_a_trial_order(): void
    {
        $this->fakeSuccessfulTokenize();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create(['user_id' => $user->id]);
        // The dashboard is only reached once the intake is approved.
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->call('updateTrialCard', $order->id, '4242 4242 4242 4242', '11/28', '321')
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertSame('4111114281501111', $order->clover_card_token);
        $this->assertSame(11, $order->card_expiry_month);
        $this->assertSame(2028, $order->card_expiry_year);
        $this->assertSame('1111', $order->card_last_four);

        $this->assertDatabaseHas('activity_logs', [
            'event_type' => 'order.card_updated',
            'order_id' => $order->id,
        ]);
    }

    public function test_updating_the_stored_card_rejects_an_invalid_card_number(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create(['user_id' => $user->id]);
        // The dashboard is only reached once the intake is approved.
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->call('updateTrialCard', $order->id, '123', '11/28', '321')
            ->assertHasErrors(['cardNumber']);

        Http::assertNothingSent();
    }

    public function test_dashboard_shows_an_active_trial_banner_with_proceed_and_cancel_actions(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create(['user_id' => $user->id]);
        // The dashboard is only reached once the intake is approved.
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->assertSee('Free trial active')
            ->assertSee('Proceed with Payment')
            ->assertSeeHtml('confirmCancel('.$order->id.',');
    }

    public function test_client_can_cancel_trial_subscription(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialing()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->call('cancelSubscription', $order->id);

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);

        Mail::assertQueued(ClientTrialCancelledMail::class);
    }

    public function test_dashboard_shows_a_past_due_banner_with_the_last_renewal_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->pastDue()->create(['user_id' => $user->id]);
        // The dashboard is only reached once the intake is approved.
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->assertSee('couldn')
            ->assertSee($order->last_renewal_error);
    }

    public function test_dashboard_shows_a_renewal_date_and_cancel_link_for_a_healthy_subscription(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->convertedFromTrial()->create(['user_id' => $user->id]);
        // The dashboard is only reached once the intake is approved.
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('dashboardOrderId', $order->id)
            ->assertSee('Renews')
            ->assertSee($order->next_bill_date->format('M j, Y'));
    }

    public function test_a_client_with_a_cancelled_trial_cannot_submit_intake(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        Order::factory()->trialCancelled()->create(['user_id' => $user->id]);
        Bus::fake();

        $this->viewOrderForms();
        Livewire::actingAs($user)
            ->test('portal')
            ->call('finalizeIntake')
            ->assertHasErrors(['payment']);

        Bus::assertNotDispatched(GenerateComplianceDocument::class);
    }

    // ── Step 2: Practice Profile ────────────────────────────────────────────

    public function test_back_button_returns_to_step_1(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'is_profile_locked' => false]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->call('goToStep', 2)
            ->call('goToStep', 1)
            ->assertSet('step', 1);
    }

    public function test_step2_delegates_to_the_practice_intake_wizard_component(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'is_profile_locked' => false]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->call('goToStep', 2)
            ->assertSee('portal.practice-intake-wizard', false);
    }

    public function test_save_profile_does_not_require_a_new_logo_once_profile_is_locked(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $this->makeApprovedOrder($user);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->call('editProfile')
            ->call('saveProfile')
            ->assertHasNoErrors(['logoFile']);
    }

    // ── Step 2: OSHA Modal ──────────────────────────────────────────────────

    public function test_osha_modal_opens_and_creates_location(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id]);

        $component = Livewire::actingAs($user)->test('portal.osha-location-modal', [
            'practiceId' => $practice->id,
        ]);

        $component->dispatch('open-osha-modal')
            ->assertSet('open', true);

        $component->set('name', 'Main Office')
            ->set('address', '123 Elm St')
            ->call('save')
            ->assertSet('open', false);

        $this->assertDatabaseHas('osha_locations', [
            'practice_id' => $practice->id,
            'name' => 'Main Office',
            'address' => '123 Elm St',
        ]);
    }

    // ── Step 2/3: Practice Intake wizard routing ─────────────────────────────

    public function test_draft_submission_mid_wizard_routes_to_step_2_on_reload(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'basics',
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 2);
    }

    public function test_step_3_answers_review_reflects_gate_decisions_and_excluded_questions(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id, 'committee_none' => true]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        $section = IntakeSection::create(['key' => 'compliance_program', 'label' => 'Compliance program', 'sort_order' => 1]);
        $policy = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-01', 'title' => 'Oversight', 'requirements' => []]);
        $committeeQuestion = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 1, 'title' => 'Compliance Committee', 'requires_compliance_committee' => true]);
        $committeeQuestion->policies()->sync([$policy->id]);
        $keptQuestion = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 2, 'title' => 'Owner & board oversight']);
        $keptQuestion->policies()->sync([$policy->id]);

        // A second section whose gate hasn't been resolved yet (e.g. skipped for now) — its
        // question must count as "Open", not get folded into the raw IntakeQuestion total.
        $sectionTwo = IntakeSection::create(['key' => 'patient_privacy', 'label' => 'Patient privacy', 'sort_order' => 2]);
        $openQuestion = IntakeQuestion::create(['intake_section_id' => $sectionTwo->id, 'sort_order' => 1, 'title' => 'Notice of Privacy Practices']);
        $openQuestion->policies()->sync([$policy->id]);

        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
            'wizard_selected_services' => [],
            'wizard_section_gates' => [(string) $section->id => ['mode' => 'none', 'picked' => []]],
        ]);

        $component = Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3)
            ->assertSee('grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3', false)
            ->assertSee('Documented procedures (section gate)')
            ->assertSee('No documented procedures · policy defaults for all 1')
            ->assertSee('Skipped by your answers (section removed)')
            ->assertSee('No Compliance Committee (from your intake)');

        $this->assertSame(
            ['answered' => 0, 'policyDefault' => 1, 'open' => 1],
            $component->instance()->workflowAnswerCounts
        );
    }

    public function test_admin_can_edit_a_workflow_answer_inline_from_the_review_screen(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        $section = IntakeSection::create(['key' => 'compliance_program', 'label' => 'Compliance program', 'sort_order' => 1]);
        $policy = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-01', 'title' => 'Oversight', 'requirements' => []]);
        $question = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 1, 'title' => 'Owner & board oversight']);
        $question->policies()->sync([$policy->id]);

        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
            'wizard_selected_services' => [],
            'wizard_section_gates' => [(string) $section->id => ['mode' => 'some', 'picked' => [$question->id]]],
        ]);

        $component = Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3)
            ->call('startInlineEdit', $question->id)
            ->assertSet('inlineEditQuestionId', $question->id)
            ->set('inlineEditHasDocumentedProcess', true)
            ->set('inlineEditResponse', '')
            ->call('saveInlineEdit')
            ->assertHasErrors('inlineEditResponse')
            ->set('inlineEditResponse', 'The managing partners review compliance quarterly.')
            ->call('saveInlineEdit')
            ->assertHasNoErrors()
            ->assertSet('inlineEditQuestionId', null)
            ->assertSee('The managing partners review compliance quarterly.');

        $this->assertDatabaseHas('intake_answers', [
            'intake_submission_id' => $submission->id,
            'intake_question_id' => $question->id,
            'response' => 'The managing partners review compliance quarterly.',
            'has_documented_process' => 1,
        ]);

        // Editing again pre-fills from the saved answer, then switching to "no documented answer"
        // clears the stored response instead of leaving the old text behind.
        $component->call('startInlineEdit', $question->id)
            ->assertSet('inlineEditResponse', 'The managing partners review compliance quarterly.')
            ->set('inlineEditHasDocumentedProcess', false)
            ->call('saveInlineEdit')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('intake_answers', [
            'intake_submission_id' => $submission->id,
            'intake_question_id' => $question->id,
            'response' => null,
            'has_documented_process' => 0,
        ]);
    }

    public function test_draft_submission_with_wizard_done_routes_to_step_3_on_reload(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3);
    }

    public function test_rejected_submission_still_routes_to_step_4_on_reload(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Rejected,
            'reviewer_notes' => 'Please clarify your HIPAA privacy officer contact.',
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 4)
            ->assertSee('Please clarify your HIPAA privacy officer contact.');
    }

    public function test_reupload_button_reopens_the_submission_as_draft_and_routes_to_step_2(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Rejected,
            'wizard_screen' => 'done',
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 4)
            ->call('reuploadForOrder', $order->id)
            ->assertSet('step', 2);

        $this->assertSame(IntakeSubmissionStatus::Draft, $submission->fresh()->status);
    }

    // ── Step 3: Upload & Confirm ─────────────────────────────────────────────

    public function test_step3_certification_title_starts_from_the_partner_provider_title(): void
    {
        $user = User::factory()->create(['title' => 'MD']);
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done']);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3)
            ->assertSet('certifiedByTitle', 'MD');
    }

    public function test_step3_certified_by_name_and_title_are_read_only_for_partner_clients(): void
    {
        $user = User::factory()->create(['name' => 'JON ABBEY', 'title' => 'PHARM.D.']);
        Practice::factory()->locked()->create(['user_id' => $user->id, 'source_system' => 'talkehr']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id, 'package_id' => $package->id,
            'payment_status' => PaymentStatus::ExternallyBilled, 'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done',
            'certified_by_name' => 'JON ABBEY QA-EDIT', 'certified_by_title' => 'PHARM.D. QA-EDIT',
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3)
            ->assertSeeHtml('data-partner-locked="certifiedByName"')
            ->assertSeeHtml('data-partner-locked="certifiedByTitle"')
            // Even an earlier saved "QA-EDIT" is replaced by what talkEHR sent.
            ->assertSet('certifiedByName', 'JON ABBEY')
            ->assertSet('certifiedByTitle', 'PHARM.D.')
            // A forged edit is put straight back and never saved.
            ->set('certifiedByName', 'Someone Else')
            ->set('certifiedByTitle', 'CEO')
            ->assertSet('certifiedByName', 'JON ABBEY')
            ->assertSet('certifiedByTitle', 'PHARM.D.');

        $this->assertDatabaseHas('intake_submissions', ['order_id' => $order->id, 'certified_by_name' => 'JON ABBEY', 'certified_by_title' => 'PHARM.D.']);
    }

    public function test_step3_shows_a_summary_and_requires_certification_fields(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id, 'name' => 'Sunrise Family Medicine']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);
        IntakeUpload::factory()->completed()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'original_filename' => 'employee-handbook.pdf',
        ]);

        $this->viewOrderForms();
        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3)
            ->assertSet('certifiedByName', $user->name)
            ->assertSet('certifiedByTitle', 'Account Holder')
            ->assertSee('divide-y divide-[#eef2f6] border border-[#eef2f6] rounded-xl', false)
            ->assertSee('Sunrise Family Medicine')
            ->assertSee('employee-handbook.pdf')
            ->call('finalizeIntake')
            ->assertHasErrors(['certifiedSignature', 'certifyChecked'])
            ->assertHasNoErrors(['certifiedByName', 'certifiedByTitle']);
    }

    /** QA: the "finish the questionnaire" message is not the signature's error, and says what is left. */
    public function test_submitting_with_an_unfinished_questionnaire_names_the_open_sections_and_leaves_the_signature_alone(): void
    {
        $user = User::factory()->create(['name' => 'Jon Abbey']);
        Practice::factory()->locked()->create([
            'user_id' => $user->id, 'name' => 'Sunrise Family Medicine', 'legal_practice_name' => 'Sunrise Family Medicine LLC', 'main_phone' => '(732) 555-0148',
            'compliance_governing_board_members' => [['name' => 'Dr. Jo Park', 'title' => 'Owner']],
            // The security officer was never filled in, so that screen has no answer even though it was visited.
            'compliance_officer_name' => null, 'it_mode' => null, 'uses_ehcp_hotline' => false, 'compliance_hotline_number' => null, 'compliance_hotline_email' => null,
        ]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::SimulatedPaid, 'status' => OrderStatus::Paid]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'services',
            'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo', 't_practice', 't_officers', 't_it', 't_hotline', 't_leadership'],
        ]);

        $this->viewOrderForms();
        $page = Livewire::actingAs($user)->test('portal')
            ->dispatch('intake-wizard-review-requested')
            ->set('certifiedByName', 'Jon Abbey')->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Jon Abbey')->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertHasErrors(['intake'])
            ->assertHasNoErrors(['certifiedSignature'])
            ->assertSeeHtml('data-intake-incomplete')
            ->assertSee('Please finish the intake questionnaire before submitting for review.')
            ->assertSeeHtml('data-incomplete-section="Your services"')
            ->assertSee('(0/1)');

        // The link takes them there, even though that section was never reached.
        $page->call('editIntakeAnswer', 'services')->assertSet('step', 2)->assertSet('editIntakeScreen', 'services');
    }

    /** QA: screens moved past with "Skip for now" are not counted as done in Step 3's "Your answers". */
    public function test_step_3_answers_do_not_count_skipped_screens_as_done(): void
    {
        $user = User::factory()->create(['name' => 'Jon Abbey']);
        Practice::factory()->locked()->create([
            'user_id' => $user->id, 'name' => 'Sunrise Family Medicine', 'legal_practice_name' => 'Sunrise Family Medicine LLC', 'main_phone' => '(732) 555-0148',
            'compliance_governing_board_members' => [['name' => 'Dr. Jo Park', 'title' => 'Owner']],
            // The security officer was never filled in, so that screen has no answer even though it was visited.
            'compliance_officer_name' => null, 'it_mode' => null, 'uses_ehcp_hotline' => false, 'compliance_hotline_number' => null, 'compliance_hotline_email' => null,
        ]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::SimulatedPaid, 'status' => OrderStatus::Paid]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'services',
            'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo', 't_practice', 't_officers', 't_it', 't_hotline', 't_leadership'],
            'wizard_skipped_screens' => ['t_officers', 't_it', 't_hotline'],
        ]);

        $rows = collect(Livewire::actingAs($user)->test('portal')->dispatch('intake-wizard-review-requested')->instance()->answerSummaryRows)->keyBy('label');

        $this->assertSame(4, $rows['Practice basics']['done']);
        $this->assertSame(2, $rows['Your team']['done']);
        $this->assertSame(5, $rows['Your team']['total']);
        $this->assertSame(3, $rows['Your team']['skipped']);
        $this->assertSame(0, $rows['Practice basics']['skipped']);

        $details = collect($rows['Your team']['details'])->keyBy('screen');
        $this->assertTrue($details['t_practice']['done']);
        $this->assertFalse($details['t_officers']['done']);
        $this->assertFalse($details['t_it']['done']);
        $this->assertSame('Skipped', $details['t_it']['badge']['label']);
    }

    /**
     * A client can type a custom name/title over the defaults, step back into the practice
     * intake wizard (e.g. to fix an answer), and return to Step 3 without losing what they typed
     * — autosaved via updatedCertifiedByName()/updatedCertifiedByTitle() onto the submission
     * record itself, not just the component's in-memory state.
     */
    public function test_custom_certification_fields_survive_a_trip_back_into_the_wizard_and_forward(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id, 'name' => 'Sunrise Family Medicine']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);

        $component = Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 3)
            ->set('certifiedByName', 'Dr. Jane Custom')
            ->set('certifiedByTitle', 'Practice Manager');

        $this->assertDatabaseHas('intake_submissions', [
            'order_id' => $order->id,
            'certified_by_name' => 'Dr. Jane Custom',
            'certified_by_title' => 'Practice Manager',
        ]);

        $component->call('goToStep', 2)->assertSet('step', 2);
        $component->call('onIntakeWizardComplete')
            ->assertSet('step', 3)
            ->assertSet('certifiedByName', 'Dr. Jane Custom')
            ->assertSet('certifiedByTitle', 'Practice Manager');
    }

    public function test_certifying_needs_the_order_form_to_have_been_viewed(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::SimulatedPaid, 'status' => OrderStatus::Paid]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done']);
        IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'upload_type' => IntakeUploadType::ClientDocumentForReview]);

        $page = Livewire::actingAs($user)->test('portal')
            ->assertSeeHtml('data-view-order-form')
            ->assertSee('Please view your Order Form before you certify.')
            ->set('certifiedByName', 'Jane Provider')
            ->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Jane Provider')
            ->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertHasErrors(['certifyChecked']);
        $this->assertSame(IntakeSubmissionStatus::Draft, $submission->fresh()->status);

        // Opening the Order Form (a real PDF) is what unlocks it.
        $this->mock(OrderFormPdfGenerator::class, fn ($mock) => $mock->shouldReceive('generate')->andReturn('%PDF-1.4 test'));
        $this->actingAs($user)->get(route('orders.order-form', $order))->assertOk();
        $this->assertTrue(session()->has(OrderFormController::VIEWED_KEY.$order->id));
        $page->call('finalizeIntake')->assertHasNoErrors();
    }

    public function test_finalize_intake_certifies_submits_and_notifies_admins(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);
        // Essential can't be submitted without at least one document of its own.
        IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'upload_type' => IntakeUploadType::ClientDocumentForReview]);

        $this->viewOrderForms();
        Livewire::actingAs($user)
            ->test('portal')
            ->set('certifiedByName', 'Jane Provider')
            ->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Jane Provider')
            ->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertHasNoErrors()
            // Lands straight on step 4 — its own "sending/uploading/queuing" transition is
            // purely cosmetic and clears itself client-side once its timer finishes.
            ->assertSet('step', 4)
            ->assertSet('justSubmitted', true);

        $this->assertDatabaseHas('intake_submissions', [
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::UnderReview->value,
            'certified_by_name' => 'Jane Provider',
            'certified_by_title' => 'Owner',
            'certified_signature' => 'Jane Provider',
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $user->id,
            'order_id' => $order->id,
            'event_type' => 'submission.submitted',
        ]);

        Mail::assertQueued(AdminIntakeSubmittedMail::class, fn ($mail) => $mail->hasTo($admin->email));

        $this->assertSame(1, $admin->fresh()->unreadNotifications()->count());
        $this->assertSame('Intake submitted for review', $admin->fresh()->notifications()->first()->data['title']);
    }

    public function test_finalize_intake_creates_a_submission_for_every_order_in_the_batch(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $essential = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $professional = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        $batchId = (string) Str::ulid();
        $orderA = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $essential->id,
            'checkout_batch_id' => $batchId,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $orderB = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $professional->id,
            'checkout_batch_id' => $batchId,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        $primarySubmission = IntakeSubmission::factory()->create([
            'order_id' => $orderA->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);
        IntakeUpload::factory()->completed()->create([
            'intake_submission_id' => $primarySubmission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'original_filename' => 'handbook.pdf',
        ]);

        $this->viewOrderForms();
        Livewire::actingAs($user)
            ->test('portal')
            ->set('certifiedByName', 'Jane Provider')
            ->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Jane Provider')
            ->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertSet('step', 4);

        $this->assertDatabaseHas('intake_submissions', ['order_id' => $orderA->id, 'status' => IntakeSubmissionStatus::UnderReview->value]);
        $this->assertDatabaseHas('intake_submissions', ['order_id' => $orderB->id, 'status' => IntakeSubmissionStatus::UnderReview->value]);

        $this->assertDatabaseCount('intake_uploads', 2);
        $this->assertDatabaseHas('intake_uploads', ['original_filename' => 'handbook.pdf']);
    }

    public function test_finalize_intake_dispatches_ai_review_only_for_untouched_document_uploads(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);
        // Still sitting at the wizard's reference-only default — this is the one finalizing
        // should pick up and send for AI review.
        $draftUpload = IntakeUpload::factory()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::NotApplicable,
        ]);
        // Already ran through AI review by some other means (e.g. admin test data) — finalizing
        // must leave it alone rather than re-queuing it.
        $alreadyProcessedUpload = IntakeUpload::factory()->completed()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
        ]);

        $this->viewOrderForms();
        Livewire::actingAs($user)
            ->test('portal')
            ->set('certifiedByName', 'Jane Provider')
            ->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Jane Provider')
            ->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertHasNoErrors();

        $this->assertEquals(AiExtractionStatus::Pending, $draftUpload->fresh()->ai_extraction_status);
        $this->assertEquals(AiExtractionStatus::Completed, $alreadyProcessedUpload->fresh()->ai_extraction_status);

        Bus::assertDispatched(ProcessIntakeUpload::class, fn ($job) => $job->upload->id === $draftUpload->id);
        Bus::assertNotDispatched(ProcessIntakeUpload::class, fn ($job) => $job->upload->id === $alreadyProcessedUpload->id);
    }

    // ── Step 4: Review Status ───────────────────────────────────────────────

    public function test_check_approval_advances_to_step_5_when_approved(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::UnderReview, 'wizard_screen' => 'done']);

        $page = Livewire::actingAs($user)->test('portal')->assertSet('step', 4);

        $submission->update(['status' => IntakeSubmissionStatus::Approved, 'reviewed_at' => now()]);

        $page->call('checkApproval')->assertSet('step', 5);
    }

    public function test_the_waiting_screen_follows_a_submission_that_was_sent_back(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::UnderReview, 'wizard_screen' => 'done']);

        $page = Livewire::actingAs($user)->test('portal')->assertSet('step', 4);

        // Nothing changed: the check leaves the client where they are.
        $page->call('checkApproval')->assertSet('step', 4);

        $submission->update(['status' => IntakeSubmissionStatus::Draft]);

        $page->call('checkApproval')->assertSet('step', 3);
    }

    public function test_step_4_shows_every_order_in_the_batch_and_waits_for_all_to_be_approved(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $essential = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance', 'annual_price' => 999, 'is_active' => true]);
        $professional = Package::factory()->create(['slug' => 'professional', 'name' => 'Professional Compliance', 'annual_price' => 1299, 'is_active' => true]);

        $batchId = (string) Str::ulid();
        $orderA = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $essential->id,
            'checkout_batch_id' => $batchId,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $orderB = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $professional->id,
            'checkout_batch_id' => $batchId,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        IntakeSubmission::factory()->approved()->create(['order_id' => $orderA->id]);
        IntakeSubmission::factory()->create(['order_id' => $orderB->id, 'status' => IntakeSubmissionStatus::UnderReview]);

        $component = Livewire::actingAs($user)
            ->test('portal')
            ->set('orderIds', [$orderA->id, $orderB->id])
            ->set('step', 4)
            ->assertSee('Essential Compliance')
            ->assertSee('Professional Compliance')
            ->assertSee('In review');

        // Not every order is approved yet — stays on step 4.
        $component->call('checkApproval')->assertSet('step', 4);

        IntakeSubmission::where('order_id', $orderB->id)->update(['status' => IntakeSubmissionStatus::Approved]);

        $component->call('checkApproval')->assertSet('step', 5);
    }

    // ── Step 5: Dashboard ───────────────────────────────────────────────────

    private function makeApprovedOrder(User $user): Order
    {
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Approved,
        ]);
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        return $order;
    }

    public function test_approved_document_shows_ready_with_a_working_download_link(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $order = $this->makeApprovedOrder($user);
        IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ComplianceEthicsQuestionnaire,
        ]);
        GeneratedDocument::factory()->completed()->approved()->create([
            'order_id' => $order->id,
            'document_type' => DocumentType::ComplianceEthicsManual,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->assertSee('Current')
            ->assertSee('Download')
            ->assertDontSee('Pending Review');
    }

    public function test_dashboard_shows_no_expected_documents_when_nothing_was_uploaded(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $this->makeApprovedOrder($user);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->assertDontSee('Compliance & Ethics Manual')
            ->assertDontSee('HIPAA Business Associate Manual');
    }

    public function test_dashboard_shows_the_exclusions_screening_report_for_every_tier(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create([
            'slug' => 'essential',
            'is_active' => true,
            'included_document_types' => [DocumentType::ExclusionsScreeningReport->value],
        ]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Approved,
        ]);
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);
        GeneratedDocument::factory()->completed()->approved()->create([
            'order_id' => $order->id,
            'document_type' => DocumentType::ExclusionsScreeningReport,
        ]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->assertSee('Exclusions Screening Report')
            ->assertSee('Current');
    }

    /** Regression: the new practice intake wizard generates Professional/Advanced's manuals
     *  directly from typed answers — no "questionnaire upload" ever exists to drive the legacy
     *  per-upload-type matching above, so expectedDocuments() must also list the package's
     *  included_document_types directly. */
    public function test_client_can_upload_an_additional_document_for_ai_review(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $order = $this->makeApprovedOrder($user);

        $file = UploadedFile::fake()->create('extra-policy.pdf', 100, 'application/pdf');

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->set('dashboardOrderId', $order->id)
            ->set('additionalDocumentFile', $file)
            ->set('additionalDocumentCategory', 'training_materials')
            ->call('uploadAdditionalDocument')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('intake_uploads', [
            'intake_submission_id' => $order->intakeSubmission->id,
            'original_filename' => 'extra-policy.pdf',
            'document_category' => 'training_materials',
            'upload_type' => IntakeUploadType::ClientDocumentForReview->value,
            'ai_extraction_status' => AiExtractionStatus::Pending->value,
        ]);

        Bus::assertDispatched(ProcessIntakeUpload::class);

        $this->assertDatabaseHas('activity_logs', [
            'order_id' => $order->id,
            'event_type' => 'upload.additional_document_submitted',
        ]);
    }

    public function test_uploading_an_additional_document_requires_a_file(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $order = $this->makeApprovedOrder($user);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->set('dashboardOrderId', $order->id)
            ->call('uploadAdditionalDocument')
            ->assertHasErrors(['additionalDocumentFile']);
    }

    public function test_a_client_with_a_cancelled_trial_cannot_upload_an_additional_document(): void
    {
        Bus::fake();

        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $order = Order::factory()->trialCancelled()->create(['user_id' => $user->id]);
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->set('dashboardOrderId', $order->id)
            ->call('uploadAdditionalDocument')
            ->assertHasErrors(['additionalDocumentFile']);

        Bus::assertNotDispatched(ProcessIntakeUpload::class);
    }

    public function test_update_practice_info_button_enters_edit_mode_and_returns_to_dashboard(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id, 'address' => 'old address']);
        $this->makeApprovedOrder($user);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->call('editProfile')
            ->assertSet('step', 2)
            ->assertSet('editingProfile', true)
            ->set('practiceAddress', 'new address')
            ->call('saveProfile')
            ->assertSet('step', 5)
            ->assertSet('editingProfile', false);

        $this->assertDatabaseHas('practices', ['user_id' => $user->id, 'address' => 'new address']);
    }

    public function test_cannot_switch_to_another_users_order(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $this->makeApprovedOrder($user);

        $otherPackage = Package::factory()->create(['slug' => 'advanced']);
        $otherOrder = Order::factory()->create(['package_id' => $otherPackage->id]);

        $this->withoutExceptionHandling();
        $this->expectException(ModelNotFoundException::class);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('step', 5)
            ->call('switchOrder', $otherOrder->id);
    }

    // ── Step navigation ─────────────────────────────────────────────────────

    public function test_cannot_navigate_to_unreachable_step(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->assertSet('step', 1)
            ->call('goToStep', 3)
            ->assertSet('step', 1); // step 3 not reachable without payment + profile
    }

    public function test_a_new_order_form_goes_to_finance_and_the_copy_addresses_straight_away_for_a_paid_order(): void
    {
        Mail::fake();
        $this->fakeSuccessfulCharge();
        config([
            'services.finance.report_email' => 'finance@empowerhci.com',
            'services.finance.order_form_copy_emails' => 'financeops@carecloud.com,info@empowerhci.com',
        ]);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->call('pay', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true);

        Mail::assertQueued(OrderFormMail::class, function (OrderFormMail $mail) {
            $attachment = $mail->attachments()[0];

            return $mail->hasTo('finance@empowerhci.com')
                && $mail->hasCc('financeops@carecloud.com')
                && $mail->hasCc('info@empowerhci.com')
                && $attachment->as === 'order-form-'.$mail->order->id.'.pdf';
        });
    }

    public function test_a_free_trial_order_form_is_sent_to_finance_straight_away_too(): void
    {
        Mail::fake();
        $this->fakeSuccessfulTokenize();
        config(['services.finance.report_email' => 'finance@empowerhci.com']);
        $package = Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($user)
            ->test('portal')
            ->set('selectedPackageId', $package->id)
            ->set('billingAddress1', '7 Clyde Road')
            ->set('billingCity', 'Somerset')
            ->set('billingState', 'NJ')
            ->set('billingZip', '08873')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '4242 4242 4242 4242', '12/27', '123', true)
            ->assertHasNoErrors();

        Mail::assertQueued(OrderFormMail::class, fn (OrderFormMail $mail) => $mail->hasTo('finance@empowerhci.com'));
    }
}
