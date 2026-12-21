<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\OrderFormIncomplete;
use App\Mail\OrderFormMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\FinanceOrderForms;
use App\Services\OrderFormDetails;
use App\Services\OrderFormPdfGenerator;
use App\Services\OrderTermsAcceptance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** The Order Form: one template for every order, the 12-month term, the discount and the acceptance. */
class OrderFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-18 14:12:00 UTC');
        config(['services.finance.acceptance_required_from' => '2026-12-01']);
    }

    private int $clients = 0;

    private function order(array $order = [], array $practice = [], array $user = []): Order
    {
        // The first client is the one in the sample order form; any other in the same test gets its own address.
        $email = $this->clients++ === 0 ? 'dana.reyes@example.com' : 'dana.reyes'.$this->clients.'@example.com';
        $client = User::factory()->create($user + ['name' => 'Dana Reyes', 'email' => $email, 'is_practice_admin' => true]);
        Practice::factory()->create($practice + [
            'user_id' => $client->id, 'name' => 'Sample Family Clinic', 'address' => '100 Main Street, Somerset, NJ 08873',
            'phone' => '(732) 555-0100', 'specialty' => 'Family Medicine', 'source_system' => 'talkehr',
            'external_practice_id' => '1234567', 'billable_providers_count' => 3,
        ]);

        return Order::factory()->create($order + [
            'user_id' => $client->id,
            'package_id' => Package::factory()->create(['slug' => 'professional-'.$this->clients, 'name' => 'Professional Compliance', 'monthly_price' => 129, 'annual_price' => 1299])->id,
            'billing_cycle' => BillingCycle::Monthly,
            'payment_status' => PaymentStatus::ExternallyBilled,
            'status' => OrderStatus::Paid,
            'original_price' => 387,
            'amount_paid' => 0,
            'discount_code' => null,
            'discount_percentage' => null,
            'discount_amount' => 0,
            'trial_ends_at' => null,
            'notes' => 'Subscription billed through talkEHR; no payment was collected through the Empower portal.',
            'terms_accepted_at' => now(),
            'terms_accepted_ip' => '203.0.113.9',
            'terms_accepted_by_name' => 'Dana Reyes',
            'terms_accepted_by_title' => 'Practice administrator',
            'terms_accepted_by_email' => 'dana.reyes@example.com',
            'terms_accepted_user_agent' => 'Mozilla/5.0 (TestBrowser)',
        ]);
    }

    private function html(Order $order): string
    {
        return view('documents.order-form-pdf', ['d' => OrderFormDetails::for($order->fresh())])->render();
    }

    public function test_the_initial_term_is_twelve_months_for_monthly_and_annual_billing(): void
    {
        foreach ([BillingCycle::Monthly, BillingCycle::Annual] as $cycle) {
            $html = $this->html($this->order(['billing_cycle' => $cycle]));

            $this->assertStringContainsString('12 Months (renews annually)', $html);
            $this->assertStringNotContainsString('1 Month (renews monthly)', $html);
            $this->assertStringContainsString('Term Start:', $html);
            $this->assertStringContainsString('December 18, 2026', $html);
            $this->assertStringContainsString('Renewal Date:', $html);
            $this->assertStringContainsString('December 18, 2027', $html);
            $this->assertStringContainsString('Billing Cycle:', $html);
            $this->assertStringContainsString($cycle === BillingCycle::Monthly ? 'Monthly' : 'Annual', $html);
        }
    }

    public function test_the_glance_table_uses_the_new_labels_and_drops_the_old_rows(): void
    {
        $html = $this->html($this->order());

        $this->assertStringContainsString('Total Billable Providers:', $html);
        $this->assertStringNotContainsString('Total Providers:', $html);
        $this->assertStringNotContainsString('Non-Billable Users', $html);
        $this->assertStringNotContainsString('Subscription / Account ID', $html);
        $this->assertStringNotContainsString('Next Renewal', $html);
        $this->assertStringContainsString('Questions? Contact us', $html);
        $this->assertStringNotContainsString('Contact me', $html);
        // One space is not left in front of the plan wording.
        $this->assertStringContainsString('>As per your talkEHR plan</td>', $html);
    }

    public function test_an_order_with_a_discount_code_shows_the_row_and_the_note_and_nothing_in_the_glance_table(): void
    {
        $order = $this->order([
            'discount_code' => 'TALK50', 'discount_percentage' => 50, 'discount_amount' => 193.50, 'original_price' => 387,
        ]);

        $html = $this->html($order);

        $this->assertStringContainsString('Discount: TALK50 (50% off)', $html);
        $this->assertStringContainsString('>-50%</td>', $html);
        $this->assertStringContainsString('>-$193.50 / month</td>', $html);
        $this->assertStringContainsString('$193.50 / month', $html); // the total charged
        $this->assertStringContainsString('Discount TALK50 was applied on December 18, 2026. It applies for the first 12-month term, until December 17, 2027. After that, the standard price of $387.00 / month applies.', $html);

        // Nothing about the discount sits above the Products & Services table.
        $glance = substr($html, 0, strpos($html, 'Products &amp; Services'));
        $this->assertStringNotContainsString('TALK50', $glance);
        $this->assertStringNotContainsString('Discount', $glance);
    }

    public function test_an_order_without_a_discount_code_has_no_discount_row_note_or_zero_line(): void
    {
        $html = $this->html($this->order());

        $this->assertStringNotContainsString('Discount', $html);
        $this->assertStringNotContainsString('>-', $html);
        $this->assertStringContainsString('$387.00 / month', $html);
    }

    public function test_optional_fields_with_no_value_are_left_out_instead_of_shown_as_a_dash(): void
    {
        $html = $this->html($this->order(['notes' => null, 'billing_address' => null], ['phone' => null, 'main_phone' => null, 'specialty' => null, 'billing_address' => null]));

        foreach (['Practice Phone:', 'Specialty:', 'Billing Address:', 'Comments:'] as $label) {
            $this->assertStringNotContainsString($label, $html);
        }
        $this->assertStringNotContainsString('—', $html);

        $full = $this->html($this->order(['billing_address' => ['name' => 'Dana Reyes', 'address1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701']]));

        foreach (['Practice Phone:', 'Specialty:', 'Billing Address:', 'Comments:'] as $label) {
            $this->assertStringContainsString($label, $full);
        }
    }

    public function test_the_acceptance_section_shows_who_when_and_how_but_not_the_ip_address_or_device(): void
    {
        $html = $this->html($this->order());

        $this->assertStringContainsString('Acceptance', $html);
        $this->assertStringContainsString('Accepted by (Client)', $html);
        $this->assertStringContainsString('Dana Reyes, Practice administrator', $html);
        $this->assertStringContainsString('dana.reyes@example.com', $html);
        $this->assertStringContainsString('December 18, 2026, 9:12 AM EST', $html);
        $this->assertStringContainsString('Electronically accepted on Empower Marketplace by ticking', $html);
        $this->assertStringNotContainsString('203.0.113.9', $html);
        $this->assertStringNotContainsString('TestBrowser', $html);

        $order = $this->order();
        $this->assertSame('203.0.113.9', $order->terms_accepted_ip);
        $this->assertSame('Mozilla/5.0 (TestBrowser)', $order->terms_accepted_user_agent);
    }

    public function test_a_summer_acceptance_is_shown_in_daylight_time(): void
    {
        Carbon::setTestNow('2027-07-10 14:12:00 UTC');

        $this->assertStringContainsString('July 10, 2027, 10:12 AM EDT', $this->html($this->order()));
    }

    public function test_a_missing_required_field_stops_the_form_and_alerts_the_admins(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        config(['services.finance.report_email' => 'finance@example.com']);
        $order = $this->order([], ['external_practice_id' => null, 'address' => null]);
        $order->user->practice->update(['billing_address' => null]);
        $order->update(['billing_address' => null]);

        $this->assertSame(['Practice Address'], OrderFormDetails::missingFor($order->fresh()));

        try {
            app(OrderFormPdfGenerator::class)->generate($order->fresh());
            $this->fail('The order form should not have been generated.');
        } catch (OrderFormIncomplete $e) {
            $this->assertSame(['Practice Address'], $e->missing);
        }

        $this->assertFalse(app(FinanceOrderForms::class)->sendNewOrder($order->fresh()));
        Mail::assertNotQueued(OrderFormMail::class);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'order_form.blocked', 'order_id' => $order->id]);
        $this->assertSame(1, $admin->notifications()->count());

        // The client is told it is being prepared, not what is missing, and the admins are not told twice.
        $this->actingAs($order->user)->get(route('orders.order-form', $order))->assertStatus(409)->assertSee('Your order form is being prepared')->assertDontSee('Practice Address')->assertDontSee('Something is broken');
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(1, ActivityLog::where('event_type', 'order_form.blocked')->count());
    }

    public function test_a_new_direct_client_with_no_practice_address_yet_uses_the_checkout_billing_address(): void
    {
        $order = $this->order(
            ['billing_address' => ['name' => 'Dana Reyes', 'address1' => '7 Clyde Road', 'city' => 'Somerset', 'state' => 'NJ', 'zip' => '08873'], 'payment_status' => PaymentStatus::Paid],
            ['name' => '', 'address' => null, 'source_system' => null, 'external_practice_id' => null, 'phone' => null, 'specialty' => null],
        );

        $this->assertSame([], OrderFormDetails::missingFor($order->fresh()));

        $html = $this->html($order);

        $this->assertStringContainsString('7 Clyde Road, Somerset, NJ, 08873', $html);
        // The account is the client until the practice has a name.
        $this->assertMatchesRegularExpression('#Bill-to Account:</td><td[^>]*>Dana Reyes</td>#', $html);
        $this->assertStringContainsString('Direct (Empower Marketplace)', $html);
    }

    public function test_the_acceptance_is_required_only_for_a_new_clients_first_order_after_the_cutoff(): void
    {
        $noAcceptance = ['terms_accepted_at' => null, 'terms_accepted_ip' => null, 'terms_accepted_by_name' => null, 'terms_accepted_by_title' => null, 'terms_accepted_by_email' => null, 'terms_accepted_user_agent' => null];

        // After the cutoff, a first order with no acceptance cannot be made.
        $first = $this->order($noAcceptance);
        $this->assertSame(['Acceptance'], OrderFormDetails::missingFor($first->fresh()));

        // A replacement order shows the client's earlier acceptance.
        $second = Order::factory()->create($noAcceptance + ['user_id' => $first->user_id, 'package_id' => $first->package_id, 'billing_cycle' => BillingCycle::Annual, 'original_price' => 1299, 'amount_paid' => 0, 'payment_status' => PaymentStatus::ExternallyBilled]);
        $first->update(['terms_accepted_at' => now(), 'terms_accepted_by_name' => 'Dana Reyes', 'terms_accepted_by_email' => 'dana.reyes@example.com']);
        $this->assertSame([], OrderFormDetails::missingFor($second->fresh()));
        $this->assertStringContainsString('Dana Reyes', $this->html($second));

        // An order from before the cutoff says it was not recorded online, and is still made.
        config(['services.finance.acceptance_required_from' => '2027-01-01']);
        $old = $this->order($noAcceptance);
        $this->assertSame([], OrderFormDetails::missingFor($old->fresh()));
        $this->assertStringContainsString('Not recorded online', $this->html($old));
        $this->assertStringStartsWith('%PDF', app(OrderFormPdfGenerator::class)->generate($old->fresh()));
    }

    public function test_the_order_form_pdf_renders_for_every_kind_of_order(): void
    {
        foreach ([
            [],
            ['discount_code' => 'TALK50', 'discount_percentage' => 50, 'discount_amount' => 193.50],
            ['discount_code' => 'TRIAL30', 'discount_amount' => 387, 'payment_status' => PaymentStatus::Trialing, 'trial_ends_at' => now()->addDays(30), 'amount_paid' => 0],
        ] as $attributes) {
            $pdf = app(OrderFormPdfGenerator::class)->generate($this->order($attributes));

            $this->assertStringStartsWith('%PDF', $pdf);
            // The practice at a glance is page 1; products, terms and acceptance are page 2.
            $this->assertSame(2, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
        }
    }

    public function test_a_free_trial_order_shows_the_trial_and_no_twelve_month_discount_note(): void
    {
        $html = $this->html($this->order([
            'discount_code' => 'TRIAL30', 'discount_amount' => 387, 'payment_status' => PaymentStatus::Trialing,
            'trial_ends_at' => now()->addDays(30), 'amount_paid' => 0,
        ]));

        $this->assertStringContainsString('Free trial: TRIAL30', $html);
        $this->assertStringContainsString('Due today (free trial)', $html);
        $this->assertStringNotContainsString('12-month term, until', $html);
    }

    public function test_a_direct_client_accepting_at_checkout_stores_who_and_the_device(): void
    {
        $user = User::factory()->create(['name' => 'Dana Reyes', 'email' => 'dana.reyes@example.com', 'title' => null, 'is_practice_admin' => true]);

        $request = Request::create('/portal', 'POST', server: ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (CheckoutBrowser)']);
        app()->instance('request', $request);

        $stored = OrderTermsAcceptance::fields($user);

        $this->assertSame('Dana Reyes', $stored['terms_accepted_by_name']);
        $this->assertSame('Practice administrator', $stored['terms_accepted_by_title']);
        $this->assertSame('dana.reyes@example.com', $stored['terms_accepted_by_email']);
        $this->assertSame('198.51.100.7', $stored['terms_accepted_ip']);
        $this->assertSame('Mozilla/5.0 (CheckoutBrowser)', $stored['terms_accepted_user_agent']);
    }

    public function test_the_finance_email_box_shows_the_term_and_the_discount_only_when_there_is_one(): void
    {
        $plain = (new OrderFormMail($this->order()))->render();

        $this->assertStringContainsString('Initial term:', $plain);
        $this->assertStringContainsString('12 Months (renews annually)', $plain);
        $this->assertStringContainsString('Term start:', $plain);
        $this->assertStringContainsString('December 18, 2026', $plain);
        $this->assertStringContainsString('Renewal date:', $plain);
        $this->assertStringContainsString('December 18, 2027', $plain);
        $this->assertStringNotContainsString('Discount:', $plain);

        $discounted = (new OrderFormMail($this->order(['discount_code' => 'TALK50', 'discount_percentage' => 50, 'discount_amount' => 193.50])))->render();

        $this->assertStringContainsString('Discount:', $discounted);
        $this->assertStringContainsString('TALK50 (50% off), -$193.50 / month, for the first 12-month term', $discounted);

        $trial = (new OrderFormMail($this->order(['discount_code' => 'TRIAL30', 'discount_amount' => 387, 'payment_status' => PaymentStatus::Trialing, 'trial_ends_at' => now()->addDays(30), 'amount_paid' => 0])))->render();

        $this->assertStringContainsString('TRIAL30 (free trial), -$387.00', $trial);
        $this->assertStringNotContainsString('first 12-month term', $trial);
    }
}
