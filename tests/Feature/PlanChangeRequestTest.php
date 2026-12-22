<?php

namespace Tests\Feature;

use App\Enums\AdminEmail;
use App\Enums\BillingCycle;
use App\Enums\PackageTier;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\ClientPlanChangeDecisionMail;
use App\Mail\PackageChangeRequestMail;
use App\Mail\PlanChangeRequestMail;
use App\Models\ActivityLog;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlanChangeApprover;
use App\Models\PlanChangeRequest;
use App\Models\Practice;
use App\Models\User;
use App\Services\PackageChangeOrders;
use App\Services\PlanChangeApprovers;
use App\Services\PlanChangeRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
            ->set('requestedPackage', (string) $advanced->id)->call('sendRequest')->assertHasNoErrors()->assertSet('confirming', true)
            ->set('agreed', true)->call('confirmRequest')->assertHasNoErrors();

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
            ->set('requestedPackage', (string) $other->id)->set('requestedProviders', 8)->call('sendRequest')->assertHasNoErrors()
            ->set('agreed', true)->call('confirmRequest')->assertHasNoErrors();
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

    /** @return array{0: User, 1: Order, 2: Package, 3: Package, 4: Package} a Professional client and the other three packages */
    private function packageClient(): array
    {
        [$user, $order] = $this->client(['created_at' => now()->subDays(3)]);
        $order->package->update(['monthly_price' => 129, 'annual_price' => 1548]);
        $essential = Package::factory()->create(['slug' => PackageTier::Essential->value, 'name' => 'Essential Compliance', 'monthly_price' => 99, 'annual_price' => 1188, 'is_active' => true]);
        $advanced = Package::factory()->create(['slug' => PackageTier::Advanced->value, 'name' => 'Advanced Compliance', 'monthly_price' => 169, 'annual_price' => 2028, 'is_active' => true]);
        $complete = Package::factory()->create(['slug' => PackageTier::Complete->value, 'name' => 'Complete Compliance', 'monthly_price' => null, 'annual_price' => 0, 'is_active' => true]);

        return [$user, $order, $essential, $advanced, $complete];
    }

    public function test_the_form_heading_and_live_summary_follow_the_picked_package(): void
    {
        [$user, $order, $essential, $advanced, $complete] = $this->packageClient();
        $user->practice->update(['billable_providers_count' => 3]);

        $form = Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->assertSee('Current Plan: Professional')
            ->assertSee('Keep my current package (Professional Compliance)')
            ->assertSet('requestedPackage', '')
            ->assertSeeHtml('data-send-request')
            ->assertSeeHtml('disabled');

        $form->set('requestedPackage', (string) $essential->id)
            ->assertSeeHtml('data-change-type="downgrade"')
            ->assertSee('Downgrade · takes effect at renewal')
            ->assertSee('New price: $297 / month (3 × $99) · Total annual: $3,564', false)
            ->assertSee('Compliance & Ethics Program');

        $form->set('requestedPackage', (string) $advanced->id)
            ->assertSeeHtml('data-change-type="upgrade"')
            ->assertSee('New price: $507 / month (3 × $169) · Total annual: $6,084', false)
            ->assertSee('Your employee manual')
            ->assertSee('Periodic Compliance Meeting');

        $form->set('requestedPackage', (string) $complete->id)
            ->assertSee('New price: custom quote')
            ->assertSee('Customized Compliance Program');
    }

    public function test_keeping_the_current_package_sends_nothing(): void
    {
        [$user] = $this->packageClient();

        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->call('sendRequest')->assertHasErrors(['requestedProviders'])->assertSet('confirming', false);

        $this->assertSame(0, PlanChangeRequest::count());
    }

    public function test_a_downgrade_needs_the_terms_ticked_and_saves_the_agreement(): void
    {
        [$user, $order, $essential] = $this->packageClient();
        Carbon::setTestNow('2026-12-21 10:00:00 UTC');
        $order->forceFill(['created_at' => '2026-12-18 12:00:00'])->saveQuietly();

        request()->server->set('REMOTE_ADDR', '203.0.113.9');
        request()->headers->set('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120');

        $form = Livewire::actingAs($user)
            ->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $essential->id)->set('note', 'Fewer services needed next year')
            ->call('sendRequest')
            ->assertSet('confirming', true)
            ->assertSee('Confirm downgrade request')
            ->assertSee('fees for the current term cannot be cancelled')
            ->assertSee('None for the rest of the current term');

        // Submit does nothing until the box is ticked.
        $form->call('confirmRequest')->assertHasErrors('agreed');
        $this->assertSame(0, PlanChangeRequest::count());

        // Cancel creates no request.
        $form->set('confirming', false);
        $this->assertSame(0, PlanChangeRequest::count());

        $form->call('sendRequest')->set('agreed', true)->call('confirmRequest')->assertHasNoErrors()->assertSet('confirming', false)->assertSet('requesting', false);

        $request = PlanChangeRequest::sole();
        $this->assertSame('pending', $request->status);
        $this->assertSame('downgrade', $request->change_type);
        $this->assertSame('2027-12-18', $request->effective_on->toDateString());
        $this->assertSame('v1', $request->terms_version);
        $this->assertSame($user->id, $request->requested_by);
        $this->assertNotEmpty($request->terms_accepted_ip);
        $this->assertNotEmpty($request->terms_accepted_user_agent);
        $this->assertNotNull($request->terms_accepted_at);
        $this->assertStringContainsString('No refund or credit', $request->terms_text);
        $this->assertSame($order->package_id, $request->from_package_id);
        $this->assertSame($essential->id, $request->to_package_id);
        // The plan itself is untouched.
        $this->assertSame($order->package_id, $order->fresh()->package_id);

        Carbon::setTestNow();
    }

    public function test_an_upgrade_starts_on_the_next_monthly_subscription_date_and_the_renewal_stays(): void
    {
        [$user, $order, , $advanced] = $this->packageClient();
        Carbon::setTestNow('2026-12-21 10:00:00 UTC');
        $order->forceFill(['created_at' => '2026-12-18 12:00:00'])->saveQuietly();

        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $advanced->id)
            ->assertSee('Upgrade · takes effect Jan 18, 2027 (monthly subscription date)')
            ->call('sendRequest')
            ->assertSee('Confirm upgrade request')
            ->assertSee('Your renewal date does not change')
            ->set('agreed', true)->call('confirmRequest');

        $request = PlanChangeRequest::sole();
        $this->assertSame('upgrade', $request->change_type);
        $this->assertSame('2027-01-18', $request->effective_on->toDateString());

        Carbon::setTestNow();
    }

    public function test_a_second_request_is_blocked_while_one_is_open_and_the_card_says_so(): void
    {
        [$user, $order, $essential, $advanced] = $this->packageClient();
        Carbon::setTestNow('2026-12-21 10:00:00 UTC');
        $order->forceFill(['created_at' => '2026-12-18 12:00:00'])->saveQuietly();

        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $essential->id)->call('sendRequest')->set('agreed', true)->call('confirmRequest');

        Livewire::actingAs($user)->test('account.plan')
            ->assertSeeHtml('data-request-pending')
            ->assertSee('Request pending')
            ->assertSee('Downgrade to Essential Compliance requested on Dec 21, 2026 – waiting for Empower approval')
            ->assertSee('If approved, Essential Compliance starts on Dec 18, 2027 (your renewal date).')
            ->assertDontSeeHtml('data-request-plan-change');

        // Even a tampered call can't open a second request.
        Livewire::actingAs($user)->test('account.plan')->set('requesting', true)->set('requestedPackage', (string) $advanced->id)->call('sendRequest')->assertHasErrors('requestedPackage');
        $this->assertSame(1, PlanChangeRequest::count());

        Carbon::setTestNow();
    }

    public function test_the_card_shows_what_the_empower_team_answered(): void
    {
        [$user, $order, $essential] = $this->packageClient();
        Carbon::setTestNow('2026-12-21 10:00:00 UTC');
        $request = PlanChangeRequest::create([
            'account_id' => $user->account->id, 'requested_by' => $user->id, 'from_package_id' => $order->package_id, 'to_package_id' => $essential->id,
            'billing_cycle' => 'annual', 'effective' => 'next', 'reason' => 'Practice request', 'status' => PlanChangeRequest::APPROVED,
            'change_type' => 'downgrade', 'effective_on' => '2027-12-18', 'decided_at' => now(),
        ]);

        Livewire::actingAs($user)->test('account.plan')
            ->assertSee('Downgrade approved by the Empower team on Dec 21, 2026')
            ->assertSee('You stay on Professional until Dec 17, 2027')
            ->assertSee('start on Dec 18, 2027, at renewal')
            ->assertSee('Change scheduled')
            ->assertDontSeeHtml('data-request-plan-change');

        $request->update(['status' => PlanChangeRequest::MORE_INFO, 'admin_comment' => 'Please confirm how many billable providers you expect next year.']);
        Livewire::actingAs($user)->test('account.plan')
            ->assertSee('The Empower team needs more information about your request')
            ->assertSee('Please confirm how many billable providers you expect next year.')
            ->assertSeeHtml('data-request-pending');

        $request->update(['status' => PlanChangeRequest::REJECTED, 'admin_comment' => 'Not possible mid-term.', 'decided_at' => now()]);
        Livewire::actingAs($user)->test('account.plan')
            ->assertSee('Your downgrade request to Essential Compliance was not approved')
            ->assertSee('Not possible mid-term.')
            ->assertSeeHtml('data-request-plan-change');

        Carbon::setTestNow();
    }

    public function test_the_agreement_is_visible_to_the_approvers(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, $order, $essential] = $this->packageClient();
        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $essential->id)->call('sendRequest')->set('agreed', true)->call('confirmRequest');

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $user->account])
            ->assertSeeHtml('data-plan-agreement')
            ->assertSee('Agreed to the downgrade terms (v1)');
    }

    public function test_a_practice_colleague_does_not_get_the_request_button(): void
    {
        [$user] = $this->packageClient();
        $colleague = User::factory()->create(['is_practice_admin' => false]);
        $user->practice->update(['source_system' => 'talkehr', 'external_practice_id' => '555']);
        Practice::factory()->create(['user_id' => $colleague->id, 'source_system' => 'talkehr', 'external_practice_id' => '555']);

        Livewire::actingAs($colleague)->test('account.plan')->assertDontSeeHtml('data-request-plan-change');
    }

    /** @return array{0: User, 1: User, 2: Order, 3: Package, 4: PlanChangeRequest} admin, client, order, essential, the client's request */
    private function submittedRequest(string $package = 'essential'): array
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, $order, $essential, $advanced] = $this->packageClient();
        $to = $package === 'advanced' ? $advanced : $essential;
        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $to->id)->call('sendRequest')->set('agreed', true)->call('confirmRequest');

        return [$admin, $user, $order, $to, PlanChangeRequest::firstOrFail()];
    }

    public function test_the_admin_bell_opens_the_request_page(): void
    {
        [$admin, $user, , , $request] = $this->submittedRequest();

        $notification = $admin->notifications()->latest()->firstOrFail();
        $this->assertSame(route('admin.plan-changes.show', $request), $notification->data['url']);

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $user->account])
            ->assertSeeHtml('id="plan-change"')->assertSeeHtml('data-review-request');
        Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => $request])
            ->assertSeeHtml('data-decide="approve"')->assertSeeHtml('data-decide="more_info"')->assertSeeHtml('data-decide="reject"');
    }

    public function test_approving_schedules_the_change_and_tells_the_client_then_it_starts_on_its_date(): void
    {
        Mail::fake();
        [$admin, $user, $order, $essential, $request] = $this->submittedRequest();

        Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => $request])->call('approve')->assertHasNoErrors();

        $request->refresh();
        $this->assertSame(PlanChangeRequest::APPROVED, $request->status);
        $this->assertNotNull($request->decided_at);
        $this->assertSame($order->id, Order::where('package_id', $order->package_id)->value('id'), 'Nothing changes on the order yet.');
        $this->assertSame(0, Order::where('package_id', $essential->id)->count());
        $this->assertTrue($user->notifications()->where('data->title', 'like', 'Downgrade to Essential Compliance approved')->exists());
        Mail::assertQueued(ClientPlanChangeDecisionMail::class, fn ($m) => $m->hasTo($user->email) && ! $m->applied);

        // A second request cannot be sent while one is scheduled.
        Livewire::actingAs($user)->test('account.plan')->assertSee('Change scheduled')->assertDontSeeHtml('data-request-plan-change');

        // Before its date nothing happens; on the date the new order is created.
        $this->assertSame(0, app(PlanChangeRequests::class)->applyDue(app(PackageChangeOrders::class)));
        Carbon::setTestNow($request->effective_on->copy()->addDay());
        $this->assertSame(1, app(PlanChangeRequests::class)->applyDue(app(PackageChangeOrders::class)));
        $this->assertSame(1, Order::where('package_id', $essential->id)->count());
        $this->assertSame(PlanChangeRequest::DONE, $request->refresh()->status);
        Mail::assertQueued(ClientPlanChangeDecisionMail::class, fn ($m) => $m->applied);
        Carbon::setTestNow();
    }

    public function test_asking_for_information_or_rejecting_needs_a_comment_the_client_then_sees(): void
    {
        Mail::fake();
        [$admin, $user, , , $request] = $this->submittedRequest();
        $page = Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => $request]);

        $page->call('openDialog', 'more_info')->set('comment', '')->call('send')->assertHasErrors('comment')->assertSet('dialog', 'more_info');
        $this->assertSame(PlanChangeRequest::PENDING, $request->refresh()->status);

        $page->set('comment', 'How many providers will you have next year?')->call('send');
        $this->assertSame(PlanChangeRequest::MORE_INFO, $request->refresh()->status);
        Livewire::actingAs($user)->test('account.plan')->assertSee('How many providers will you have next year?');

        // Still open: the admin can go on to reject it.
        $page = Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => $request->refresh()]);
        $page->call('openDialog', 'reject')->set('comment', 'Not possible mid-term.')->call('send');
        $this->assertSame(PlanChangeRequest::REJECTED, $request->refresh()->status);
        $this->assertNotNull($request->resolved_at);
        Livewire::actingAs($user)->test('account.plan')->assertSee('Not possible mid-term.')->assertSeeHtml('data-request-plan-change');
        $this->assertSame(2, $user->notifications()->count());
    }

    public function test_an_approved_request_that_can_no_longer_start_goes_back_to_the_admins(): void
    {
        [$admin, $user, $order, $essential, $request] = $this->submittedRequest();
        app(PlanChangeRequests::class)->decide($request, 'approve', null, $admin);

        $essential->update(['is_active' => false]);
        Carbon::setTestNow($request->effective_on->copy()->addDay());
        $this->assertSame(0, app(PlanChangeRequests::class)->applyDue(app(PackageChangeOrders::class)));
        $this->assertSame(PlanChangeRequest::PENDING, $request->refresh()->status);
        $this->assertTrue($admin->notifications()->where('data->title', 'Approved plan change could not start')->exists());
        Carbon::setTestNow();
    }

    private function approver(string $name): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'name' => $name]);
    }

    public function test_only_approvers_can_decide_and_others_read_the_request(): void
    {
        [$admin, $user, , , $request] = $this->submittedRequest();
        $lorraine = $this->approver('Lorraine Ludwigsen');
        app(PlanChangeApprovers::class)->add($lorraine->id, $admin);

        $this->assertTrue(app(PlanChangeApprovers::class)->canAct($lorraine));
        $this->assertFalse(app(PlanChangeApprovers::class)->canAct($admin));

        Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => $request])
            ->assertSeeHtml('data-read-only')->assertDontSeeHtml('data-decide="approve"')
            ->call('approve')->assertHasErrors('comment');
        $this->assertSame(PlanChangeRequest::PENDING, $request->refresh()->status);

        Livewire::actingAs($lorraine)->test('admin.plan-change-detail', ['planChange' => $request])->assertSeeHtml('data-decide="approve"')->call('approve');
        $this->assertSame(PlanChangeRequest::APPROVED, $request->refresh()->status);

        Livewire::actingAs($admin)->test('admin.plan-changes')->assertSeeHtml('data-read-only');
    }

    public function test_a_new_request_goes_to_the_approvers_only(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $other = $this->approver('Other Admin');
        app(PlanChangeApprovers::class)->add($admin->id, $admin);

        [$user, , $essential] = $this->packageClient();
        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $essential->id)->call('sendRequest')->set('agreed', true)->call('confirmRequest');

        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $other->notifications()->count());
        $this->assertStringContainsString('Notified approvers: '.$admin->name, PlanChangeRequest::firstOrFail()->events->pluck('message')->implode('|'));
    }

    public function test_two_approvers_must_approve_when_the_rule_says_so(): void
    {
        Mail::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $a = $this->approver('Approver A');
        $b = $this->approver('Approver B');
        $service = app(PlanChangeApprovers::class);
        $service->add($a->id, $admin);
        $service->add($b->id, $admin);
        $service->setRule('two', $admin);

        [$user, , $essential] = $this->packageClient();
        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $essential->id)->call('sendRequest')->set('agreed', true)->call('confirmRequest');
        $request = PlanChangeRequest::firstOrFail();
        $this->assertSame(2, $request->approvals_required);

        // The rule changes later; the request keeps what it was made with.
        $service->setRule('any', $admin);

        $page = Livewire::actingAs($a)->test('admin.plan-change-detail', ['planChange' => $request])->call('approve');
        $this->assertSame(PlanChangeRequest::PENDING, $request->refresh()->status);
        $this->assertSame(0, $user->notifications()->count());
        Livewire::actingAs($a)->test('admin.plan-changes')->assertSee('1 of 2');

        // The same person cannot approve twice.
        Livewire::actingAs($a)->test('admin.plan-change-detail', ['planChange' => $request])->call('approve')->assertHasErrors('comment');
        $this->assertSame(1, $request->approvals()->count());

        Livewire::actingAs($b)->test('admin.plan-change-detail', ['planChange' => $request])->call('approve');
        $this->assertSame(PlanChangeRequest::APPROVED, $request->refresh()->status);
        $this->assertSame(1, $user->notifications()->count());
        Mail::assertQueued(ClientPlanChangeDecisionMail::class, 1);
        $this->assertTrue(ActivityLog::where('description', 'like', 'Approver A approved the plan change%1 of 2%')->exists());
    }

    public function test_the_approvers_page_adds_removes_and_sets_the_rule_with_names_in_the_log(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Mitch']);
        $lorraine = $this->approver('Lorraine Ludwigsen');
        $client = User::factory()->create();

        $page = Livewire::actingAs($admin)->test('admin.approvers')
            ->set('newApprover', (string) $client->id)->call('add')->assertHasErrors('newApprover')
            ->set('newApprover', (string) $lorraine->id)->call('add')->assertHasNoErrors();
        $this->assertSame([$lorraine->id], app(PlanChangeApprovers::class)->users()->pluck('id')->all());

        $page->set('rule', 'all')->call('saveRule');
        $this->assertSame('all', app(PlanChangeApprovers::class)->rule());

        $approverId = PlanChangeApprover::firstOrFail()->id;
        $page->call('remove', $approverId);
        $this->assertSame(0, app(PlanChangeApprovers::class)->users()->count());

        foreach (['Mitch added Lorraine Ludwigsen as a plan change approver.', 'Mitch changed the plan change approval rule from "Any one approver" to "All approvers". It applies to new requests.', 'Mitch removed Lorraine Ludwigsen as a plan change approver.'] as $line) {
            $this->assertDatabaseHas('activity_logs', ['description' => $line, 'user_id' => $admin->id]);
        }
    }

    public function test_the_queue_lists_filters_searches_and_exports(): void
    {
        [$admin, $user, , $essential, $request] = $this->submittedRequest();
        $request->update(['status' => PlanChangeRequest::MORE_INFO]);

        $page = Livewire::actingAs($admin)->test('admin.plan-changes')
            ->assertSeeHtml('data-request-row="'.$request->id.'"')->assertSee('Downgrade')->assertSee('0 of 1')->assertSee('Info requested')
            ->assertSeeHtml('data-tile="info"');
        $this->assertSame(1, $page->instance()->tiles['info']);

        $page->set('status', 'pending')->assertSeeHtml('data-empty')
            ->set('status', 'all')->set('type', 'upgrade')->assertSeeHtml('data-empty')
            ->set('type', 'all')->set('domain', LmsPractice::SOURCE_CARECLOUD)->assertSeeHtml('data-empty')
            ->set('domain', 'all')->set('search', $user->name)->assertSeeHtml('data-request-row="'.$request->id.'"')
            ->set('search', 'no such practice')->assertSeeHtml('data-empty')
            ->set('search', '')->call('export')->assertFileDownloaded();
    }

    public function test_the_history_shows_three_entries_and_the_popup_lists_them_all(): void
    {
        [$admin, $user, , , $request] = $this->submittedRequest();
        $service = app(PlanChangeRequests::class);
        foreach (['One', 'Two', 'Three'] as $m) {
            $service->log($request, 'system', "Step {$m}");
        }

        $page = Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => $request]);
        $this->assertSame(3, substr_count($page->html(), 'data-history-item'));
        $page->assertSee('View full history (')->assertDontSeeHtml('data-history-dialog')
            ->call('$set', 'showHistory', true)->assertSeeHtml('data-history-dialog')->assertSee('Viewed the request')->assertSee('Requested downgrade')
            ->call('$set', 'showHistory', false)->assertDontSeeHtml('data-history-dialog');
    }

    public function test_the_detail_shows_prices_the_difference_the_agreement_and_the_note(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, $order, $essential] = $this->packageClient();
        $user->practice->update(['billable_providers_count' => 3]);
        Livewire::actingAs($user)->test('account.plan')->call('startRequest')
            ->set('requestedPackage', (string) $essential->id)->set('note', 'Fewer services needed next year')->call('sendRequest')->set('agreed', true)->call('confirmRequest');

        Livewire::actingAs($admin)->test('admin.plan-change-detail', ['planChange' => PlanChangeRequest::firstOrFail()])
            ->assertSee('3 × $129 = $387 / month')->assertSee('Total annual: $4,644')
            ->assertSee('3 × $99 = $297 / month')->assertSee('Total annual: $3,564')
            ->assertSee('−$90 / month')->assertSee('−$1,080 / year')
            ->assertSee('Client agreed to downgrade terms (v1)')->assertSee('Fewer services needed next year')
            ->assertSee('Open account');
    }

    public function test_an_approver_can_cancel_a_scheduled_change_and_the_practice_is_told(): void
    {
        Mail::fake();
        [$admin, $user, , , $request] = $this->submittedRequest();
        $approver = $this->approver('Lorraine Ludwigsen');
        app(PlanChangeRequests::class)->decide($request, 'approve', null, $admin);

        Livewire::actingAs($approver)->test('admin.plan-change-detail', ['planChange' => $request])->assertSeeHtml('data-cancel-scheduled')->call('cancelScheduled');

        $this->assertSame(PlanChangeRequest::CANCELLED, $request->refresh()->status);
        $this->assertTrue($user->notifications()->where('data->title', 'like', '%cancelled')->exists());
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'plan.change_cancelled', 'user_id' => $approver->id]);
        Livewire::actingAs($user)->test('account.plan')->assertSeeHtml('data-request-plan-change');
    }

    public function test_approvers_are_reminded_of_a_request_waiting_two_days(): void
    {
        [$admin, , , , $request] = $this->submittedRequest();
        $service = app(PlanChangeRequests::class);

        $this->assertSame(0, $service->remindDue());
        Carbon::setTestNow(now()->addDays(3));
        $this->assertSame(1, $service->remindDue());
        $this->assertSame(0, $service->remindDue(), 'Only one reminder every two days.');
        $this->assertStringContainsString('Reminder to approvers: request pending for 3 days', $request->events->pluck('message')->implode('|'));
        $this->assertTrue($admin->notifications()->where('data->title', 'Plan change still waiting')->exists());
        Carbon::setTestNow();
    }

    public function test_the_menu_lists_the_queue_and_the_approvers_settings(): void
    {
        [$admin] = $this->submittedRequest();

        $this->actingAs($admin)->get(route('admin.plan-changes'))->assertOk()->assertSee('Plan Change Requests')->assertSee('data-settings-menu', false)->assertSeeInOrder(['Settings', 'Approvers'], false);
        $this->actingAs($admin)->get(route('admin.settings.approvers'))->assertOk()->assertSee('Approval rule');
        $this->actingAs($admin)->get(route('admin.plan-changes.show', PlanChangeRequest::firstOrFail()))->assertOk()->assertSee('View full history');
    }
}
