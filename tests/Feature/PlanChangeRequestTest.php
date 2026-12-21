<?php

namespace Tests\Feature;

use App\Enums\AdminEmail;
use App\Enums\BillingCycle;
use App\Enums\PackageTier;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\PackageChangeRequestMail;
use App\Mail\PlanChangeRequestMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/** My Account › Plan › Request a change: the client asks, an admin changes it in the admin panel. */
class PlanChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake();
    }

    private function client(array $orderAttributes = [], array $practiceAttributes = []): array
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        $practice = Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 3, ...$practiceAttributes]);
        $package = Package::factory()->create(['slug' => PackageTier::Professional->value, 'name' => 'Professional Compliance', 'annual_price' => 1200, 'monthly_price' => 120]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::Paid,
            'billing_cycle' => BillingCycle::Annual,
            'next_bill_date' => now()->addMonths(6),
            ...$orderAttributes,
        ]);

        return [$user, $order, $practice];
    }

    public function test_a_card_client_sends_a_request_that_emails_and_notifies_the_admins(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $optedOut = User::factory()->create(['role' => UserRole::Admin, 'notification_preferences' => [AdminEmail::PlanChangeRequests->value => false]]);
        [$user, $order, $practice] = $this->client();

        Livewire::actingAs($user)->test('account.plan')
            ->assertSeeHtml('data-request-plan-change')
            ->call('startRequest')
            ->assertSet('requestedProviders', 3)
            ->assertSet('requestedCycle', 'annual')
            ->set('requestedProviders', 5)
            ->set('requestedCycle', 'monthly')
            ->set('note', 'From next month please')
            ->call('sendRequest')
            ->assertHasNoErrors()
            ->assertSet('requesting', false)
            ->assertDispatched('toast')
            ->assertSee('Change requested on');

        // Nothing changes or is charged until an admin does it.
        $this->assertSame(3, $practice->fresh()->billable_providers_count);
        $this->assertSame(BillingCycle::Annual, $order->fresh()->billing_cycle);
        Http::assertNothingSent();

        Mail::assertQueued(PlanChangeRequestMail::class, fn ($mail) => $mail->hasTo($admin->email)
            && $mail->change['providers'] === 5 && $mail->change['cycle'] === 'monthly' && $mail->change['note'] === 'From next month please'
            // The email itself has to render: a template error here is caught and only logged.
            && str_contains($mail->render(), 'Plan change requested') && str_contains($mail->render(), 'From next month please'));
        Mail::assertNotQueued(PlanChangeRequestMail::class, fn ($mail) => $mail->hasTo($optedOut->email));
        $this->assertSame('Plan change requested', $admin->notifications()->first()?->data['title']);
        $this->assertSame(1, $optedOut->notifications()->count(), 'Opting out of the email keeps the bell.');
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'plan.change_requested', 'user_id' => $user->id, 'description' => 'Requested a plan change: 3 → 5 billable providers, billed monthly, note added']);
    }

    public function test_an_unchanged_request_with_no_note_is_refused(): void
    {
        [$user] = $this->client();

        Livewire::actingAs($user)->test('account.plan')
            ->call('startRequest')
            ->call('sendRequest')
            ->assertHasErrors(['requestedProviders']);

        Mail::assertNothingOutgoing();
    }

    public function test_monthly_cannot_be_requested_without_a_monthly_price(): void
    {
        [$user, $order] = $this->client();
        $order->package->update(['monthly_price' => null]);

        Livewire::actingAs($user)->test('account.plan')
            ->call('startRequest')
            ->assertDontSeeHtml('<option value="monthly">')
            ->set('requestedCycle', 'monthly')
            ->call('sendRequest')
            ->assertHasErrors(['requestedCycle']);
    }

    public function test_requests_are_limited_to_three_an_hour(): void
    {
        [$user] = $this->client();
        $component = Livewire::actingAs($user)->test('account.plan');

        foreach ([4, 5, 6] as $providers) {
            $component->call('startRequest')->set('requestedProviders', $providers)->call('sendRequest')->assertHasNoErrors();
        }

        $component->call('startRequest')->set('requestedProviders', 7)->call('sendRequest')->assertHasErrors(['requestedProviders']);
        $this->assertSame(3, ActivityLog::where('event_type', 'plan.change_requested')->count());
    }

    public function test_partner_billed_clients_request_a_package_change_here_too(): void
    {
        [$user] = $this->client(['payment_status' => PaymentStatus::ExternallyBilled], ['source_system' => 'talkehr']);

        $user->update(['is_practice_admin' => true]);

        Livewire::actingAs($user)->test('account.plan')
            ->assertSeeHtml('data-request-plan-change')
            ->assertSee('use Request a change above')
            ->call('startRequest')
            ->assertSet('requesting', true);
    }

    public function test_only_the_practice_admin_can_request_a_package_change(): void
    {
        // A talkEHR user who is not one of the practice's admins.
        [$user] = $this->client(['payment_status' => PaymentStatus::ExternallyBilled], ['source_system' => 'talkehr']);
        $user->update(['is_practice_admin' => false]);

        Livewire::actingAs($user)->test('account.plan')
            ->assertDontSeeHtml('data-request-plan-change')
            ->assertSee('Only your practice administrator can request a package change.')
            ->call('startRequest')
            ->assertForbidden();

        $user->update(['is_practice_admin' => true]);

        Livewire::actingAs($user->fresh())->test('account.plan')->assertSeeHtml('data-request-plan-change');
    }

    public function test_a_colleague_cannot_request_a_package_change(): void
    {
        [$owner, $order] = $this->client();
        $colleague = User::factory()->create(['is_practice_admin' => false]);
        $practice = Practice::factory()->create(['user_id' => $colleague->id, 'account_id' => $owner->practice->account_id]);

        $this->assertTrue($colleague->fresh()->isPracticeMember());
        $this->assertFalse($colleague->fresh()->canRequestPlanChange());
        $this->assertTrue($owner->canRequestPlanChange());
    }

    public function test_the_upgrade_link_opens_the_request_form_with_the_chosen_package(): void
    {
        [$user] = $this->client();
        $other = Package::factory()->create(['slug' => 'advanced', 'name' => 'Advanced Compliance', 'annual_price' => 2499, 'is_active' => true]);

        $this->actingAs($user);

        Livewire::withQueryParams(['change' => 1, 'package' => 'advanced'])->test('account.plan')
            ->assertSet('requesting', true)
            ->assertSet('requestedPackage', (string) $other->id);
    }

    public function test_admins_apply_the_billing_period_on_the_order_and_the_client_sees_it(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, $order] = $this->client(['scheduled_billing_cycle' => BillingCycle::Monthly]);
        $nextBill = $order->next_bill_date->toDateString();

        Livewire::actingAs($admin)->test('admin.order-form', ['order' => $order])
            ->assertSet('billingCycle', 'annual')
            ->set('billingCycle', 'monthly')
            ->call('save')
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertSame(BillingCycle::Monthly, $order->billing_cycle);
        $this->assertNull($order->scheduled_billing_cycle);
        $this->assertSame($nextBill, $order->next_bill_date->toDateString());

        Livewire::actingAs($user)->test('account.activity-log')
            ->assertSee('Billing period changed to monthly by the Empower team')
            ->assertSee('Empower team');
    }

    public function test_admins_apply_the_provider_count_and_the_client_sees_it(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, , $practice] = $this->client();

        Livewire::actingAs($admin)->test('admin.user-form', ['user' => $user])
            ->set('practiceBillableProvidersCount', 5)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(5, $practice->fresh()->billable_providers_count);

        Livewire::actingAs($user)->test('account.activity-log')
            ->assertSee('Billable providers changed to 5 by the Empower team');
    }

    public function test_a_client_can_ask_for_another_package_and_it_reaches_the_admin_lists(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, $order] = $this->client();
        $advanced = Package::factory()->create(['slug' => PackageTier::Advanced->value, 'name' => 'Advanced Compliance', 'annual_price' => 2400, 'monthly_price' => 240, 'is_active' => true]);

        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->assertSeeHtml('data-requested-package')
            ->set('requestedPackage', 'not-a-package')->call('sendRequest')->assertHasErrors('requestedPackage')
            ->set('requestedPackage', (string) $advanced->id)->call('sendRequest')->assertHasNoErrors();

        $request = PlanChangeRequest::firstOrFail();
        $this->assertSame([$user->account->id, $order->package_id, $advanced->id, 'pending', $user->id], [$request->account_id, $request->from_package_id, $request->to_package_id, $request->status, $request->requested_by]);
        Mail::assertQueued(PlanChangeRequestMail::class, fn ($m) => $m->hasTo($admin->email) && $m->change['package'] === 'Advanced Compliance');
        Mail::assertNotQueued(PackageChangeRequestMail::class);
        $this->assertSame(1, DB::table('notifications')->where('notifiable_id', $admin->id)->count());
    }

    public function test_keeping_the_package_creates_no_package_request(): void
    {
        [$user] = $this->client();

        Livewire::actingAs($user)->test('account.plan')->call('startRequest')->set('requestedProviders', 5)->call('sendRequest')->assertHasNoErrors();

        $this->assertSame(0, PlanChangeRequest::count());
    }

    /** QA: a talkEHR / CareCloud practice's provider count is the partner's, in "Request a change" and "Upgrade Your Package". */
    public function test_a_partner_practices_provider_count_is_read_only_in_the_change_request(): void
    {
        [$user, $order, $practice] = $this->client(['payment_status' => PaymentStatus::ExternallyBilled], ['source_system' => 'talkehr']);
        $user->forceFill(['is_practice_admin' => true])->save();

        foreach (['talkehr' => 'talkEHR', 'cch' => 'CareCloud'] as $source => $name) {
            $practice->update(['source_system' => $source]);
            $user = $user->fresh();

            $form = Livewire::actingAs($user)->test('account.plan')->call('startRequest')
                ->assertSet('requestedProviders', 3)
                ->assertSeeHtml('data-partner-locked="billable_providers_count"')
                ->assertSee("From your {$name} account.");
            $this->assertMatchesRegularExpression('/data-requested-providers[^>]*readonly/s', $form->html());

            // A tampered request keeps the partner's count: changing only the count is "no change".
            $form->set('requestedProviders', 9)->set('note', '')->call('sendRequest')
                ->assertHasErrors(['requestedProviders']);
            $this->assertSame(3, $practice->fresh()->billable_providers_count);
            $this->assertDatabaseMissing('activity_logs', ['event_type' => 'plan.change_requested']);
        }

        // "Upgrade Your Package" opens the same form with the package chosen: still the partner's count.
        $practice->update(['source_system' => 'talkehr']);
        $other = Package::factory()->create(['slug' => 'advanced', 'name' => 'Advanced Compliance', 'annual_price' => 2000, 'is_active' => true]);
        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $other->id)->set('requestedProviders', 8)->call('sendRequest')->assertHasNoErrors();
        $this->assertSame(3, $practice->fresh()->billable_providers_count);
        $this->assertSame(3, ActivityLog::where('event_type', 'plan.change_requested')->sole()->metadata['providers']);
    }

    public function test_a_direct_clients_provider_count_stays_editable(): void
    {
        [$user] = $this->client();

        $form = Livewire::actingAs($user)->test('account.plan')->call('startRequest')->assertDontSeeHtml('data-partner-locked');
        $this->assertDoesNotMatchRegularExpression('/data-requested-providers[^>]*readonly/s', $form->html());
    }

    public function test_the_request_form_names_the_current_package_and_an_unpriced_order_shows_the_package_price(): void
    {
        [$user, $order] = $this->client(['original_price' => 0]);

        Livewire::actingAs($user)->test('account.plan')
            ->call('startRequest')
            ->assertSee('Keep my current package (Professional Compliance)')
            ->assertSee('$3,600 / year invoice')
            ->assertDontSee('$0 /');

        $order->update(['original_price' => 1200]);

        Livewire::actingAs($user)->test('account.plan')->assertSee('$1,200 / year invoice');
    }

    public function test_a_discounted_plan_shows_the_price_after_the_code_and_the_list_price(): void
    {
        [$user, $order] = $this->client(['original_price' => 3600, 'discount_amount' => 1800, 'discount_code' => 'TALK50', 'discount_percentage' => 50]);

        Livewire::actingAs($user)->test('account.plan')
            ->assertSee('$1,800 / year invoice')
            ->assertSee('data-invoice-list-price', false)
            ->assertSee('$3,600')
            ->assertSee('TALK50')
            ->assertSee('50% off');

        // No amount saved: the package price is worked out and the code's percentage applied.
        $order->update(['original_price' => 0, 'discount_amount' => 0]);

        Livewire::actingAs($user)->test('account.plan')->assertSee('$1,800 / year invoice')->assertSee('$3,600');
    }
}
