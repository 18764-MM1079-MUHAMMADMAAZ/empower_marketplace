<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\IntakeAnswer;
use App\Models\IntakeQuestion;
use App\Models\IntakeSection;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\Practice;
use App\Models\User;
use App\Services\PlanChangeRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PackageChangeApprovalTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAccount(PaymentStatus $payment = PaymentStatus::Paid): array
    {
        $owner = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $owner->id, 'billable_providers_count' => 3, 'source_system' => $payment === PaymentStatus::ExternallyBilled ? 'talkehr' : null]);
        $essential = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance', 'annual_price' => 500, 'is_active' => true]);
        $advanced = Package::factory()->create(['slug' => 'advanced', 'name' => 'Advanced Compliance', 'annual_price' => 1000, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $owner->id, 'package_id' => $essential->id, 'payment_status' => $payment, 'status' => OrderStatus::Approved,
            'billing_cycle' => 'annual', 'next_bill_date' => now()->addMonths(4), 'card_last_four' => '4242', 'clover_customer_id' => 'cus_1',
        ]);

        $section = IntakeSection::create(['key' => 's', 'label' => 'Section', 'sort_order' => 1]);
        $question = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 1, 'title' => 'Q1']);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Approved, 'submitted_at' => now()->subWeek(), 'wizard_screen' => 'done']);
        IntakeAnswer::create(['intake_submission_id' => $submission->id, 'intake_question_id' => $question->id, 'response' => 'We review quarterly.', 'has_documented_process' => true, 'answered_at' => now()]);
        IntakeUpload::factory()->create(['intake_submission_id' => $submission->id]);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        Notification::fake();
        Mail::fake();
        $request = app(PlanChangeRequests::class)->request($practice->account, $essential, $advanced->id, 'annual', 'next', 'Practice request', null, $owner);

        return [$admin, $practice->account, $order, $advanced, $request, $owner];
    }

    public function test_approving_adds_the_package_as_a_new_order_and_carries_the_data_over(): void
    {
        [$admin, $account, $old, $advanced, $request] = $this->setUpAccount();

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account])
            ->assertSeeHtml('data-approve-package-change')
            ->call('approvePackageChange')
            ->assertSet('modal', '');

        $new = Order::where('package_id', $advanced->id)->firstOrFail();
        $this->assertSame($old->user_id, $new->user_id);
        $this->assertSame(OrderStatus::UnderReview, $new->status);
        $this->assertSame(PaymentStatus::Paid, $new->payment_status);
        $this->assertEquals(3000, $new->original_price);
        $this->assertEquals(0, $new->amount_paid);
        // The subscription carries on under the new order: same card and renewal date, so nothing is charged now.
        $this->assertSame('4242', $new->card_last_four);
        $this->assertSame('cus_1', $new->clover_customer_id);
        $this->assertTrue($new->next_bill_date->isSameDay($old->next_bill_date));

        // The order it replaces is closed.
        $this->assertSame(OrderStatus::Cancelled, $old->fresh()->status);
        $this->assertNotNull($old->fresh()->cancelled_at);

        // The client's intake carried over: nothing to fill in again.
        $copy = $new->intakeSubmission;
        $this->assertSame(IntakeSubmissionStatus::UnderReview, $copy->status);
        $this->assertSame('done', $copy->wizard_screen);
        $this->assertSame('We review quarterly.', $copy->intakeAnswers->first()->response);
        $this->assertCount(1, $copy->intakeUploads);

        $this->assertSame(PlanChangeRequest::DONE, $request->fresh()->status);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'account.package_change_approved']);
    }

    public function test_the_plan_card_stops_saying_a_change_is_pending_once_it_is_approved(): void
    {
        [$admin, $account, , $advanced, $request, $owner] = $this->setUpAccount();
        // What the client's own "Send request" records.
        ActivityLog::record('plan.change_requested', 'Requested a plan change: Essential → Advanced', user: $owner);

        Livewire::actingAs($owner)->test('account.plan')
            ->assertSeeHtml('data-plan-change-pending')->assertDontSeeHtml('data-plan-change-done');

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account])->call('approvePackageChange');

        Livewire::actingAs($owner)->test('account.plan')
            ->assertDontSeeHtml('data-plan-change-pending')
            ->assertSeeHtml('data-plan-change-done')
            ->assertSee('Your plan was changed to Advanced Compliance on '.now()->format('M j, Y').'.');
    }

    public function test_a_cancelled_request_shows_no_pending_note_either(): void
    {
        [$admin, , , , $request, $owner] = $this->setUpAccount();
        ActivityLog::record('plan.change_requested', 'Requested a plan change', user: $owner);

        app(PlanChangeRequests::class)->resolve($request->fresh(), PlanChangeRequest::CANCELLED, $admin);

        Livewire::actingAs($owner)->test('account.plan')
            ->assertDontSeeHtml('data-plan-change-pending')->assertDontSeeHtml('data-plan-change-done');
    }

    /** QA: Essential → Professional with an Essential intake that was "done" but never submitted. */
    public function test_an_upgrade_that_adds_the_workflow_questions_reopens_the_intake_with_every_section_open(): void
    {
        [$admin, $account, $old, $advanced, $request, $owner] = $this->setUpAccount();
        $old->intakeSubmission->update(['status' => IntakeSubmissionStatus::Draft, 'submitted_at' => null, 'wizard_screen' => 'done', 'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo']]);
        // The package being asked for adds the questionnaire (Advanced does; so does Professional).
        $this->assertTrue($advanced->includesWorkflowQuestionnaire());

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account])->call('approvePackageChange');

        $copy = Order::where('package_id', $advanced->id)->firstOrFail()->intakeSubmission;
        $this->assertSame('t_practice', $copy->wizard_screen, 'The intake is no longer finished: it reopens at the first new section.');
        $this->assertTrue($copy->wizard_unlocked);
        $this->assertSame(IntakeSubmissionStatus::Draft, $copy->status);
        // What was answered is still there.
        $this->assertSame(['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo'], $copy->wizard_reached_screens);
        $this->assertLessThan(100, $copy->order->intakeProgressPercent);
    }

    public function test_a_partner_clients_new_order_stays_partner_billed(): void
    {
        [$admin, $account, , $advanced] = $this->setUpAccount(PaymentStatus::ExternallyBilled);

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account])->call('approvePackageChange');

        $new = Order::where('package_id', $advanced->id)->firstOrFail();
        $this->assertSame(PaymentStatus::ExternallyBilled, $new->payment_status);
        $this->assertStringContainsString('talkEHR', $new->notes);
    }

    public function test_a_request_that_was_already_handled_cannot_be_approved_twice(): void
    {
        [$admin, $account, , $advanced, $request] = $this->setUpAccount();
        $page = Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account]);

        $page->call('approvePackageChange');
        $this->assertSame(1, Order::where('package_id', $advanced->id)->count());

        // The request is done, so there is nothing left to approve and no second order is created.
        $page->call('approvePackageChange')->assertNotFound();
        $this->assertSame(1, Order::where('package_id', $advanced->id)->count());
    }

    public function test_approving_replaces_every_live_package_not_just_one(): void
    {
        [$admin, $account, $old, $advanced, $request, $owner] = $this->setUpAccount();
        // The account also holds a second live package: both are replaced, only the new one stays live.
        $professional = Package::factory()->create(['slug' => 'professional', 'annual_price' => 700, 'is_active' => true]);
        $second = Order::factory()->create(['user_id' => $owner->id, 'package_id' => $professional->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Approved]);

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account])->call('approvePackageChange');

        $this->assertSame(OrderStatus::Cancelled, $old->fresh()->status);
        $this->assertSame(OrderStatus::Cancelled, $second->fresh()->status);
        $this->assertNotNull($second->fresh()->cancelled_at);
        $this->assertSame(1, Order::where('user_id', $owner->id)->where('status', '!=', OrderStatus::Cancelled)->whereNull('cancelled_at')->count());
    }

    public function test_a_subscribed_client_cannot_buy_a_second_package_directly(): void
    {
        [, , , $advanced, , $owner] = $this->setUpAccount();
        $essentialOrders = Order::where('user_id', $owner->id)->count();

        Livewire::actingAs($owner)->test('portal')
            ->set('selectedPackageId', $advanced->id)
            ->call('pay', 'Jane Doe', '4242424242424242', '12/34', '123', true)
            ->assertRedirect()
            ->call('payFreeTrial', 'Jane Doe', '4242424242424242', '12/34', '123', true)
            ->assertRedirect();

        $this->assertSame($essentialOrders, Order::where('user_id', $owner->id)->count());
    }

    /** The reported talkEHR flow: Essential enrolled, intake not submitted, then "Select Package" for a higher plan. */
    public function test_a_talkehr_admin_with_essential_and_an_unsubmitted_intake_is_sent_to_a_change_request_not_a_second_plan(): void
    {
        [, , $essential, $advanced, , $owner] = $this->setUpAccount(PaymentStatus::ExternallyBilled);
        $owner->update(['is_practice_admin' => true]);
        $essential->intakeSubmission->update(['status' => IntakeSubmissionStatus::Draft, 'submitted_at' => null, 'wizard_screen' => 'b_profile']);
        $orders = Order::where('user_id', $owner->id)->count();

        // The partner checkout itself refuses to add the plan beside the existing one.
        Livewire::actingAs($owner)->test('portal')
            ->set('selectedPackageId', $advanced->id)
            ->call('continuePartnerCheckout')
            ->assertRedirect();

        $this->assertSame($orders, Order::where('user_id', $owner->id)->count());
        $this->assertSame(['essential'], $owner->fresh()->livePackageSlugs());

        // Arriving from the pricing page's Select Package: straight to the request form, preselected.
        // (Last, because the query string sticks to every component mounted after it in this test.)
        Livewire::actingAs($owner)->withQueryParams(['package' => 'advanced'])->test('portal')
            ->assertRedirect(route('account', ['change' => 1, 'package' => 'advanced']).'#plan');
    }
}
