<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Enums\CardBrand;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\DiscountCode;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\User;
use App\Services\CloverPayApiClient;
use App\Services\TrialBillingService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * MTBC's CloverPayAPI with Clover's secure card fields (clover-payments-plan.md). Reply shapes
 * are the real ones seen on UAT on 2026-12-03.
 */
class CloverPayTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://pay.test/CloverPayAPI';

    /** What Clover's card fields hand the page: a one-time token and display details. */
    private const CARD = ['token' => 'clv_1TESTtoken', 'brand' => 'VISA', 'last4' => '4242', 'first6' => '424242', 'expMonth' => 12, 'expYear' => 2030];

    /** @var array<string, mixed> wsfunction-like overrides: path suffix => reply */
    private array $replies = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Cache::forget(CloverPayApiClient::TOKEN_CACHE_KEY);

        config(['services.clover_pay' => [
            'base_url' => self::API,
            'secret_key' => 'test-secret',
            'username' => 'empower-test',
            'password' => 'Plain@Pass1',
            'business_name' => 'CloverMerchantDemo',
            'application_name' => 'Empower Marketplace',
            'sdk_url' => 'https://checkout.sandbox.dev.clover.com/sdk.js',
            'public_key' => 'pk_test',
            'merchant_id' => 'MID123',
        ]]);

        Http::fake(function ($request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            foreach ($this->replies as $suffix => $reply) {
                if (str_ends_with($path, $suffix)) {
                    return is_callable($reply) ? $reply($request) : $reply;
                }
            }

            return match (true) {
                str_ends_with($path, '/api/Auth/login') => Http::response(['token' => 'jwt-1', 'tokenType' => 'Bearer', 'expiresAtUtc' => now()->addHour()->toIso8601String()]),
                str_ends_with($path, '/save-card') => Http::response(['status' => true, 'message' => 'Card saved successfully', 'data' => ['customerId' => 'CUST123', 'cardId' => 'CARD1']]),
                // Like the real API: what was charged, in cents.
                str_ends_with($path, '/charge-saved-card'), str_ends_with($path, '/charge') => Http::response(['status' => true, 'message' => 'Payment Successful', 'data' => ['id' => 'TXN123', 'amount' => (int) round($request['amount'] * 100), 'paid' => true, 'status' => 'succeeded']]),
                default => Http::response(['unexpected' => $path], 500),
            };
        });
    }

    private function declineReply(string $cloverMessage = 'DECLINED: Over limit / Insufficient funds.'): PromiseInterface
    {
        return Http::response(['status' => false, 'data' => null, 'message' => json_encode([
            'message' => '402 Payment Required',
            'error' => ['code' => 'card_declined', 'message' => $cloverMessage, 'charge' => 'CH_DECLINED', 'declineCode' => 'issuer_declined'],
        ])], 400);
    }

    private function sent(string $suffix): Collection
    {
        return Http::recorded(fn ($request) => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), $suffix));
    }

    private function checkout(string $slug = 'professional'): Testable
    {
        $package = Package::where('slug', $slug)->first() ?? Package::factory()->create(['slug' => $slug, 'annual_price' => 1299, 'is_active' => true]);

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

    // --- The API client ---

    public function test_it_is_only_switched_on_with_every_setting(): void
    {
        $this->assertTrue(CloverPayApiClient::enabled());

        config(['services.clover_pay.merchant_id' => null]);
        $this->assertFalse(CloverPayApiClient::enabled());
    }

    public function test_the_login_sends_the_secret_key_and_the_hashed_password_and_the_token_is_reused(): void
    {
        $client = app(CloverPayApiClient::class);
        $client->charge(['name' => 'Jane', 'address1' => '1 Main', 'city' => 'NY', 'state' => 'NY', 'zip' => '10001'], 'Pro', 10, 'clv_a');
        $client->charge(['name' => 'Jane', 'address1' => '1 Main', 'city' => 'NY', 'state' => 'NY', 'zip' => '10001'], 'Pro', 10, 'clv_b');

        $this->assertCount(1, $this->sent('/api/Auth/login'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/Auth/login')
            && $request->header('X-Secret-Key') === ['test-secret']
            && $request['username'] === 'empower-test'
            && $request['password'] === hash('sha256', 'Plain@Pass1'));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/iframe-payment/charge') && $request->header('Authorization') === ['Bearer jwt-1']);
    }

    public function test_a_charge_sends_the_token_application_and_merchant_with_cleaned_fields(): void
    {
        $result = app(CloverPayApiClient::class)->charge(
            ['name' => 'Dr. José O\'Neil 3rd', 'address1' => '7 Clyde Road, Suite #2', 'city' => 'Somerset 1', 'state' => 'NJ', 'zip' => '08873'],
            'Professional Compliance',
            1299.999,
            'clv_abc',
        );

        $this->assertTrue($result->success);
        $this->assertSame('TXN123', $result->transactionId);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/api/iframe-payment/charge')
            && $request['cloverToken'] === 'clv_abc'
            && $request['application_Name'] === 'Empower Marketplace'
            && $request['business_Name'] === 'CloverMerchantDemo'
            && $request['name'] === 'Dr. José O\'Neil rd'
            && $request['city'] === 'Somerset'
            && $request['address1'] === '7 Clyde Road, Suite #2'
            && $request['amount'] === 1300.0);
    }

    public function test_a_charge_for_the_amount_requested_raises_no_alert(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        // 0.01 dollars is reported back as 1 cent, 12.34 as 1234.
        foreach ([0.01, 12.34, 1299.0] as $amount) {
            $this->assertTrue(app(CloverPayApiClient::class)->chargeSavedCard(['name' => 'Jane'], 'Pro', $amount, 'CUST1')->success);
        }

        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'payment.amount_mismatch']);
        $this->assertSame(0, $admin->notifications()->count());
    }

    public function test_a_charge_for_a_different_amount_still_succeeds_but_alerts_the_admins(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->replies['/charge-saved-card'] = Http::response(['status' => true, 'data' => ['id' => 'TXNX', 'amount' => 10, 'status' => 'succeeded']]);

        $result = app(CloverPayApiClient::class)->chargeSavedCard(['name' => 'Jane'], 'Professional Compliance', 0.01, 'CUST1');

        $this->assertTrue($result->success, 'The money moved, so the payment counts.');
        $this->assertSame('TXNX', $result->transactionId);
        $this->assertDatabaseHas('activity_logs', [
            'event_type' => 'payment.amount_mismatch',
            'description' => 'Clover charged $0.10 for Professional Compliance, but $0.01 was requested (transaction TXNX). Please check this payment in Clover.',
        ]);
        $notification = $admin->notifications()->sole();
        $this->assertSame('Payment amount mismatch', $notification->data['title']);
        $this->assertSame(route('admin.payment-logs'), $notification->data['url']);
    }

    public function test_a_reply_without_an_amount_is_not_treated_as_a_mismatch(): void
    {
        $this->replies['/charge'] = Http::response(['status' => true, 'data' => ['id' => 'TXN0']]);

        $this->assertTrue(app(CloverPayApiClient::class)->charge(['name' => 'Jane'], 'Pro', 10, 'clv_a')->success);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'payment.amount_mismatch']);
    }

    public function test_a_decline_gives_the_reason_and_keeps_cloverss_charge_id(): void
    {
        $this->replies['/charge'] = $this->declineReply();

        $result = app(CloverPayApiClient::class)->charge(['name' => 'Jane'], 'Pro', 10, 'clv_a');

        $this->assertFalse($result->success);
        $this->assertSame('Your card was declined: Over limit / Insufficient funds.', $result->declineMessage);
        $this->assertSame('CH_DECLINED', $result->transactionId);
    }

    public function test_save_card_returns_the_customer_and_splits_the_name(): void
    {
        $result = app(CloverPayApiClient::class)->saveCard('Jane Mary Provider', 'jane@practice.com', 'clv_a');

        $this->assertTrue($result->success);
        $this->assertSame('CUST123', $result->customerId);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/save-card')
            && $request['firstName'] === 'Jane' && $request['lastName'] === 'Mary Provider'
            && $request['email'] === 'jane@practice.com' && $request['cloverToken'] === 'clv_a'
            && ! isset($request['application_Name']));
    }

    public function test_a_card_that_fails_verification_is_explained(): void
    {
        $this->replies['/save-card'] = $this->declineReply('Token verification failed for token clv_x');

        $result = app(CloverPayApiClient::class)->saveCard('Jane Provider', 'jane@practice.com', 'clv_x');

        $this->assertFalse($result->success);
        $this->assertSame('Your card could not be verified. Please check the details or try a different card.', $result->declineMessage);
    }

    public function test_an_expired_service_token_is_replaced_and_the_call_retried_once(): void
    {
        Cache::put(CloverPayApiClient::TOKEN_CACHE_KEY, 'old-jwt', 3600);
        $this->replies['/charge-saved-card'] = fn ($request) => $request->header('Authorization') === ['Bearer old-jwt']
            ? Http::response('', 401, ['WWW-Authenticate' => 'Bearer error="invalid_token"'])
            : Http::response(['status' => true, 'data' => ['id' => 'TXN9']]);

        $result = app(CloverPayApiClient::class)->chargeSavedCard(['name' => 'Jane'], 'Pro', 10, 'CUST1');

        $this->assertTrue($result->success);
        $this->assertSame('jwt-1', Cache::get(CloverPayApiClient::TOKEN_CACHE_KEY));
    }

    public function test_an_unreachable_api_is_a_decline_not_an_exception(): void
    {
        $this->replies['/api/Auth/login'] = Http::response(['title' => 'Unauthorized'], 401);

        $result = app(CloverPayApiClient::class)->chargeSavedCard(['name' => 'Jane'], 'Pro', 10, 'CUST1');

        $this->assertFalse($result->success);
        $this->assertSame('Could not reach the payment processor. Please try again.', $result->declineMessage);
    }

    // --- Checkout ---

    public function test_the_checkout_shows_clovers_secure_fields_and_allows_its_hosts(): void
    {
        $package = Package::factory()->create(['slug' => 'professional', 'is_active' => true]);

        $response = $this->get(route('portal', ['package' => $package->slug]));

        $response->assertOk()
            ->assertSee('id="checkout-card-number"', false)
            ->assertSee('Card details are entered securely with Clover')
            ->assertDontSee('placeholder="4242424242424242"', false);
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://checkout.sandbox.dev.clover.com', $csp);
        $this->assertStringContainsString('https://token-sandbox.dev.clover.com', $csp);
        // The SDK's footer icons (lock, Clover logo).
        $this->assertMatchesRegularExpression("#img-src 'self' data: https://checkout\.sandbox\.dev\.clover\.com#", $csp);
    }

    public function test_paying_saves_the_card_at_clover_then_charges_it(): void
    {
        $this->checkout()->call('pay', 'Jane Provider', '', '', '', true, self::CARD)->assertHasNoErrors();

        $order = Order::sole();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('TXN123', $order->payment_reference);
        $this->assertSame('CUST123', $order->clover_customer_id);
        $this->assertNull($order->clover_card_token);
        $this->assertSame(['4242', CardBrand::Visa, 12, 2030, 'Jane Provider'], [$order->card_last_four, $order->card_brand, $order->card_expiry_month, $order->card_expiry_year, $order->card_holder_name]);

        // A token works once: save-card first, then the saved card is charged.
        $paths = Http::recorded()->map(fn ($pair) => (string) parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
        $this->assertSame(['/CloverPayAPI/api/Auth/login', '/CloverPayAPI/api/iframe-payment/save-card', '/CloverPayAPI/api/iframe-payment/charge-saved-card'], $paths);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/charge-saved-card') && $request['customerId'] === 'CUST123' && $request['amount'] === 1299.0);
        // No card data anywhere.
        Http::assertNotSent(fn ($request) => isset($request['cardNumber']) || isset($request['cvv']));
    }

    public function test_a_declined_payment_creates_nothing_and_says_why(): void
    {
        $this->replies['/charge-saved-card'] = $this->declineReply();

        $this->checkout()->call('pay', 'Jane Provider', '', '', '', true, self::CARD)
            ->assertHasErrors(['cardNumber', 'payment']);

        $this->assertSame(0, Order::count());
        $this->assertSame(0, User::where('email', 'jane@practice.com')->count());
        $this->assertDatabaseHas('payment_logs', ['success' => false, 'message' => 'Your card was declined: Over limit / Insufficient funds.']);
    }

    public function test_a_card_clover_cannot_save_is_not_charged(): void
    {
        $this->replies['/save-card'] = $this->declineReply('Token verification failed for token clv_1TESTtoken');

        $this->checkout()->call('pay', 'Jane Provider', '', '', '', true, self::CARD)->assertHasErrors(['cardNumber']);

        $this->assertCount(0, $this->sent('/charge-saved-card'));
        $this->assertSame(0, Order::count());
    }

    public function test_no_token_or_an_expired_card_is_refused_before_any_call(): void
    {
        $this->checkout()->call('validatePayment', 'Jane Provider', '', '', '', null)
            ->assertHasErrors(['cardNumber'])
            ->assertReturned(false);

        $this->checkout()->call('validatePayment', 'Jane Provider', '', '', '', [...self::CARD, 'expYear' => 2020])
            ->assertHasErrors(['cardNumber']);

        $this->checkout()->call('validatePayment', 'Jane Provider', '', '', '', self::CARD)->assertReturned(true);
        Http::assertNothingSent();
    }

    public function test_a_free_trial_only_saves_the_card(): void
    {
        DiscountCode::factory()->freeTrial(30)->create(['code' => 'TRIAL30']);

        $this->checkout('advanced')
            ->set('discountCodeInput', 'TRIAL30')
            ->call('applyDiscountCode')
            ->call('payFreeTrial', 'Jane Provider', '', '', '', true, self::CARD)
            ->assertHasNoErrors();

        $order = Order::sole();
        $this->assertSame(PaymentStatus::Trialing, $order->payment_status);
        $this->assertSame('CUST123', $order->clover_customer_id);
        $this->assertCount(1, $this->sent('/save-card'));
        $this->assertCount(0, $this->sent('/charge-saved-card'));
    }

    // --- After checkout: update card, trial conversion, renewals ---

    public function test_updating_the_card_saves_a_new_clover_customer_and_moves_older_subscriptions_over(): void
    {
        $order = Order::factory()->trialing()->create(['card_holder_name' => 'Jane Provider']);
        $this->replies['/save-card'] = Http::response(['status' => true, 'data' => ['customerId' => 'CUSTNEW', 'cardId' => 'C2']]);

        Livewire::actingAs($order->user)->test('portal')
            ->call('updateTrialCard', $order->id, '', '', '', [...self::CARD, 'last4' => '1111', 'brand' => 'MC', 'first6' => '510510'])
            ->assertReturned(true);

        $order->refresh();
        $this->assertSame('CUSTNEW', $order->clover_customer_id);
        $this->assertNull($order->clover_card_token, 'Moved off the older API.');
        $this->assertSame('1111', $order->card_last_four);
        $this->assertSame(CardBrand::Mastercard, $order->card_brand);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'order.card_updated', 'order_id' => $order->id]);
    }

    public function test_a_failed_card_update_keeps_the_old_card(): void
    {
        $order = Order::factory()->trialing()->create(['clover_customer_id' => 'CUSTOLD']);
        $this->replies['/save-card'] = $this->declineReply('Token verification failed for token clv_x');

        Livewire::actingAs($order->user)->test('portal')
            ->call('updateTrialCard', $order->id, '', '', '', self::CARD)
            ->assertReturned(false)
            ->assertHasErrors(['payment']);

        $this->assertSame('CUSTOLD', $order->fresh()->clover_customer_id);
    }

    public function test_trial_conversion_charges_the_saved_clover_customer(): void
    {
        $order = Order::factory()->trialing()->create(['clover_customer_id' => 'CUST123', 'clover_card_token' => null, 'original_price' => 1299]);

        $result = app(TrialBillingService::class)->convertTrialToPaid($order);

        $this->assertTrue($result->success);
        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/charge-saved-card') && $request['customerId'] === 'CUST123' && $request['amount'] === 1299.0);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'detokenize'));
    }

    public function test_a_renewal_charges_the_saved_clover_customer(): void
    {
        $order = Order::factory()->create([
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'billing_cycle' => BillingCycle::Annual,
            'clover_customer_id' => 'CUST123', 'card_expiry_month' => 12, 'card_expiry_year' => (int) now()->addYears(2)->format('Y'),
            'next_bill_date' => now()->subDay(), 'original_price' => 999,
        ]);

        $this->artisan('subscriptions:process-billing');

        $this->assertSame(PaymentStatus::Paid, $order->fresh()->payment_status);
        $this->assertTrue($order->fresh()->next_bill_date->isFuture());
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/charge-saved-card') && $request['customerId'] === 'CUST123');
    }

    public function test_an_older_subscription_keeps_renewing_through_the_older_api(): void
    {
        $order = Order::factory()->trialing()->create(['clover_customer_id' => null]);
        $this->replies['/api/payment/detokenize'] = Http::response(['status' => false, 'message' => 'test stop']);
        config(['services.empower_payment_api.base_url' => 'https://old-api.test']);
        $this->replies['/api/auth/token'] = Http::response(['status' => true, 'data' => ['accessToken' => 'old']]);

        app(TrialBillingService::class)->convertTrialToPaid($order);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'old-api.test/api/payment/detokenize'));
        $this->assertCount(0, $this->sent('/charge-saved-card'));
    }

    public function test_with_the_settings_missing_checkout_keeps_the_older_card_form(): void
    {
        config(['services.clover_pay.public_key' => null]);
        $package = Package::factory()->create(['slug' => 'professional', 'is_active' => true]);

        $this->get(route('portal', ['package' => $package->slug]))
            ->assertSee('placeholder="4242424242424242"', false)
            ->assertDontSee('id="checkout-card-number"', false);
    }

    // --- Money that may have moved (audit H-10, H-11, H-15, H-16) ---

    /** The request was sent and the reply never came: cURL's read timeout. */
    private function noAnswer(): \Closure
    {
        return fn () => throw new ConnectionException('cURL error 28: Operation timed out after 45001 milliseconds with 0 bytes received');
    }

    public function test_a_charge_that_gets_no_answer_is_not_called_a_decline(): void
    {
        User::factory()->create(['role' => UserRole::Admin]);
        $this->replies['/charge-saved-card'] = $this->noAnswer();

        $this->checkout()
            ->call('pay', 'Jane Provider', '', '', '', true, self::CARD)
            ->assertHasErrors('payment')
            ->assertSee("couldn't confirm whether your card was charged")
            ->assertDontSee("haven't been charged");

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'payment.outcome_unknown']);
        $this->assertSame(1, PaymentLog::where('success', false)->where('message', 'like', 'OUTCOME UNKNOWN%')->count());
        $this->assertSame(1, User::where('role', UserRole::Admin)->first()->notifications()->count());
    }

    public function test_a_charge_that_could_not_be_sent_is_still_an_ordinary_failure(): void
    {
        $this->replies['/charge-saved-card'] = fn () => throw new ConnectionException('cURL error 7: Failed to connect to pay.test port 443');

        $result = app(CloverPayApiClient::class)->chargeSavedCard(['name' => 'Jane', 'address1' => '1 Road', 'city' => 'Town', 'state' => 'NJ', 'zip' => '08873'], 'Professional', 10, 'CUST123');

        $this->assertFalse($result->success);
        $this->assertFalse($result->outcomeUnknown);
    }

    public function test_a_charge_is_on_record_even_when_the_order_cannot_be_saved(): void
    {
        User::factory()->create(['role' => UserRole::Admin]);
        // The order insert fails after the card has been charged.
        Order::creating(fn () => throw new \RuntimeException('database went away'));

        $this->checkout()
            ->call('pay', 'Jane Provider', '', '', '', true, self::CARD)
            ->assertHasErrors('payment')
            ->assertSee('Your card was charged, but we could not finish setting up your order');

        Order::flushEventListeners();

        // Nothing half-made: no account, no order. But the charge is written down and flagged.
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'jane@practice.com']);
        $this->assertDatabaseCount('orders', 0);
        $log = PaymentLog::where('transaction_id', 'TXN123')->sole();
        $this->assertTrue((bool) $log->success);
        $this->assertStringStartsWith('CHARGED, ORDER NOT CREATED', $log->message);
        $this->assertSame('jane@practice.com', $log->guest_email);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'payment.charged_without_order']);
    }

    public function test_a_successful_payment_leaves_one_payment_log_tied_to_the_order(): void
    {
        $this->checkout()->call('pay', 'Jane Provider', '', '', '', true, self::CARD)->assertHasNoErrors();

        $log = PaymentLog::sole();
        $this->assertSame(Order::sole()->id, $log->order_id);
        $this->assertNull($log->message);
        $this->assertNull($log->guest_email);
    }

    public function test_checkout_stops_after_too_many_payment_attempts(): void
    {
        $this->replies['/charge-saved-card'] = $this->declineReply();

        foreach (range(1, 6) as $attempt) {
            $this->checkout()->call('pay', 'Jane Provider', '', '', '', true, self::CARD)->assertDontSee('Too many attempts');
        }

        $this->checkout()->call('pay', 'Jane Provider', '', '', '', true, self::CARD)->assertSee('Too many attempts');
        $this->assertCount(6, $this->sent('/charge-saved-card'));
    }

    public function test_a_renewal_that_gets_no_answer_is_held_not_failed_or_retried(): void
    {
        $order = Order::factory()->create([
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'billing_cycle' => BillingCycle::Annual,
            'clover_customer_id' => 'CUST123', 'card_expiry_month' => 12, 'card_expiry_year' => (int) now()->addYears(2)->format('Y'),
            'next_bill_date' => now()->subDay(), 'original_price' => 999,
        ]);
        $this->replies['/charge-saved-card'] = $this->noAnswer();

        $this->artisan('subscriptions:process-billing');

        $order->refresh();
        $this->assertNotNull($order->renewal_hold_at);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame(0, $order->renewal_attempts);
        Mail::assertNothingQueued();

        // The next day's run leaves it alone.
        $this->artisan('subscriptions:process-billing');
        $this->assertSame(1, PaymentLog::where('message', 'like', 'OUTCOME UNKNOWN%')->count());

        // Checked in Clover: it did go through.
        $this->artisan('subscriptions:release-hold', ['order' => $order->id, '--charged' => true, '--transaction' => 'TXN999'])->assertSuccessful();

        $order->refresh();
        $this->assertNull($order->renewal_hold_at);
        $this->assertSame('TXN999', $order->payment_reference);
        $this->assertTrue($order->next_bill_date->isFuture());
    }

    public function test_lifting_a_hold_without_a_charge_lets_the_next_run_try_again(): void
    {
        $order = Order::factory()->create([
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'billing_cycle' => BillingCycle::Annual,
            'clover_customer_id' => 'CUST123', 'card_expiry_month' => 12, 'card_expiry_year' => (int) now()->addYears(2)->format('Y'),
            'next_bill_date' => now()->subDay(), 'original_price' => 999, 'renewal_hold_at' => now(),
        ]);

        $this->artisan('subscriptions:release-hold', ['order' => $order->id])->assertSuccessful();
        $this->artisan('subscriptions:process-billing');

        $this->assertTrue($order->fresh()->next_bill_date->isFuture());
        $this->assertCount(1, $this->sent('/charge-saved-card'));
    }

    public function test_a_trial_that_is_already_being_charged_or_was_cancelled_is_not_charged(): void
    {
        $order = Order::factory()->trialing()->create(['clover_customer_id' => 'CUST123', 'clover_card_token' => null, 'original_price' => 1299]);

        // Someone else is charging it right now.
        $lock = Cache::lock("order-charge:{$order->id}", 60);
        $lock->get();
        $this->assertFalse(app(TrialBillingService::class)->convertTrialToPaid($order)->success);
        $lock->release();

        // Cancelled a moment ago, on a copy of the order loaded before that.
        $stale = Order::find($order->id);
        $order->update(['status' => OrderStatus::Cancelled]);
        $this->assertFalse(app(TrialBillingService::class)->convertTrialToPaid($stale)->success);

        $this->assertCount(0, $this->sent('/charge-saved-card'));
        $this->assertSame(PaymentStatus::Trialing, $order->fresh()->payment_status);
    }

    public function test_a_very_long_decline_message_or_browser_name_does_not_break_the_record(): void
    {
        $order = Order::factory()->create([
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'billing_cycle' => BillingCycle::Annual,
            'clover_customer_id' => 'CUST123', 'card_expiry_month' => 12, 'card_expiry_year' => (int) now()->addYears(2)->format('Y'),
            'next_bill_date' => now()->subDay(), 'original_price' => 999,
        ]);
        $this->replies['/charge-saved-card'] = $this->declineReply(str_repeat('Declined by the issuer. ', 40));

        $this->artisan('subscriptions:process-billing');

        $this->assertSame(1, $order->fresh()->renewal_attempts);
        $this->assertLessThanOrEqual(255, strlen($order->fresh()->last_renewal_error));

        $this->withHeader('User-Agent', str_repeat('Mozilla ', 80));
        request()->headers->set('User-Agent', str_repeat('Mozilla ', 80));
        $this->assertLessThanOrEqual(255, strlen(ActivityLog::record('test.event', 'Long browser name.')->user_agent));
    }
}
