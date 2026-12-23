<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\PlanChangeRequest;
use App\Models\Practice;
use App\Models\User;
use App\Services\PlanChangeRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AccountPlanChangeTest extends TestCase
{
    use RefreshDatabase;

    private function setUpPage(array $order = []): array
    {
        $owner = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $owner->id, 'billable_providers_count' => 2]);
        $account = $practice->account;
        $essential = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance', 'annual_price' => 490, 'monthly_price' => 49, 'is_active' => true]);
        $pro = Package::factory()->create(['slug' => 'professional', 'name' => 'Professional Compliance', 'annual_price' => 990, 'monthly_price' => 99, 'is_active' => true]);
        $o = Order::factory()->create($order + ['package_id' => $essential->id, 'user_id' => $owner->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid, 'billing_cycle' => BillingCycle::Annual, 'next_bill_date' => now()->addMonths(3)]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        return [Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account]), $account, $o, $essential, $pro, $practice];
    }

    public function test_changing_now_updates_the_order_and_providers_without_charging(): void
    {
        [$page, $account, $order, , $pro, $practice] = $this->setUpPage();

        $page->call('openPlan')->assertSet('pkgProviders', 2)->set('pkgTo', (string) $pro->id)->set('pkgCycle', 'monthly')->set('pkgProviders', 5)
            ->set('reason', 'More providers joined')->call('savePlan')->assertHasNoErrors();

        $order->refresh();
        $this->assertSame($pro->id, $order->package_id);
        $this->assertSame(BillingCycle::Monthly, $order->billing_cycle);
        $this->assertSame(5, $practice->fresh()->billable_providers_count);
        $this->assertSame(0, PaymentLog::count());
        $this->assertTrue(ActivityLog::where('event_type', 'account.plan_changed')->where('description', 'like', '%Essential Compliance, Annual, 2 providers → Professional Compliance, Monthly, 5 providers%')->exists());
    }

    public function test_a_partner_order_invoice_amount_follows_the_new_package_and_providers(): void
    {
        [$page, , $order, , $pro] = $this->setUpPage([
            'payment_status' => PaymentStatus::ExternallyBilled, 'billing_cycle' => BillingCycle::Monthly, 'original_price' => 98,
        ]);

        $page->call('openPlan')->set('pkgTo', (string) $pro->id)->set('pkgCycle', 'monthly')->set('pkgProviders', 3)
            ->set('reason', 'More providers joined')->call('savePlan')->assertHasNoErrors();

        // Professional $99 x 3 providers: the invoice amount is no longer the Essential one.
        $this->assertEquals(297, $order->fresh()->original_price);

        // The evidence trail says what the invoice went from and to, and who did it.
        $log = ActivityLog::where('event_type', 'account.plan_changed')->sole();
        $this->assertStringContainsString('The invoice amount changed from $98.00 to $297.00.', $log->description);
        $this->assertEquals([98, 297], [$log->metadata['invoice_from'], $log->metadata['invoice_to']]);
        $this->assertNotNull($log->user_id);
    }

    /** QA: Essential → Professional applied from the account page reopens the finished intake at the new sections. */
    public function test_an_upgrade_that_adds_the_questions_reopens_the_finished_intake(): void
    {
        [$page, , $order, $essential, $pro] = $this->setUpPage();
        $essential->update(['slug' => 'essential']);
        $pro->update(['slug' => 'professional']);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done',
            'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo'],
        ]);

        $page->call('openPlan')->set('pkgTo', (string) $pro->id)->set('reason', 'More providers joined')->call('savePlan')->assertHasNoErrors();

        $submission->refresh();
        $this->assertSame('t_practice', $submission->wizard_screen);
        $this->assertTrue($submission->wizard_unlocked);
    }

    public function test_a_downgrade_or_same_level_change_leaves_the_intake_alone(): void
    {
        [$page, , $order, $essential, $pro] = $this->setUpPage();
        $essential->update(['slug' => 'essential']);
        $pro->update(['slug' => 'professional']);
        $order->update(['package_id' => $pro->id]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done']);

        $page->call('openPlan')->set('pkgTo', (string) $essential->id)->set('reason', 'Cost')->call('savePlan')->assertHasNoErrors();

        $this->assertSame('done', $submission->fresh()->wizard_screen);
        $this->assertFalse($submission->fresh()->wizard_unlocked);
    }

    public function test_a_scheduled_upgrade_reopens_the_intake_when_it_takes_effect(): void
    {
        [$page, , $order, $essential, $pro] = $this->setUpPage(['next_bill_date' => now()->addDays(10)]);
        $essential->update(['slug' => 'essential']);
        $pro->update(['slug' => 'professional']);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done']);

        $page->call('openPlan')->set('pkgTo', (string) $pro->id)->set('pkgWhen', 'next')->set('reason', 'Cost')->call('savePlan')->assertHasNoErrors();
        $this->assertSame('done', $submission->fresh()->wizard_screen);

        $order->update(['next_bill_date' => now()->subHour()]);
        $this->artisan('plans:apply-scheduled')->assertSuccessful();

        $this->assertSame('t_practice', $submission->fresh()->wizard_screen);
        $this->assertTrue($submission->fresh()->wizard_unlocked);
    }

    public function test_a_card_order_keeps_its_own_amount_when_the_plan_changes(): void
    {
        [$page, , $order, , $pro] = $this->setUpPage(['original_price' => 98]);

        $page->call('openPlan')->set('pkgTo', (string) $pro->id)->set('pkgProviders', 3)->set('reason', 'More providers joined')->call('savePlan')->assertHasNoErrors();

        $this->assertEquals(98, $order->fresh()->original_price);
    }

    public function test_changing_on_the_next_billed_date_only_schedules_it_and_the_daily_job_applies_it(): void
    {
        [$page, , $order, , $pro, $practice] = $this->setUpPage(['next_bill_date' => now()->addDays(10)]);

        $page->call('openPlan')->set('pkgTo', (string) $pro->id)->set('pkgProviders', 4)->set('pkgWhen', 'next')->set('reason', 'Cost')->call('savePlan')->assertHasNoErrors()
            ->assertSee('Scheduled for');

        $order->refresh();
        $this->assertNotSame($pro->id, $order->package_id);
        $this->assertSame($pro->id, $order->scheduled_package_id);
        $this->assertSame(4, $practice->fresh()->scheduled_billable_providers);
        $this->assertSame(2, $practice->fresh()->billable_providers_count);

        $this->artisan('plans:apply-scheduled')->assertSuccessful();
        $this->assertSame($order->package_id, $order->fresh()->package_id, 'not due yet');

        $order->update(['next_bill_date' => now()->subHour()]);
        $this->artisan('plans:apply-scheduled')->assertSuccessful();

        $order->refresh();
        $this->assertSame($pro->id, $order->package_id);
        $this->assertNull($order->scheduled_package_id);
        $this->assertSame(4, $practice->fresh()->billable_providers_count);
        $this->assertNull($practice->fresh()->scheduled_billable_providers);
        $this->assertTrue(ActivityLog::where('event_type', 'plan.package_changed')->exists());
    }

    public function test_a_scheduled_change_can_be_cancelled(): void
    {
        [$page, , $order, , $pro, $practice] = $this->setUpPage();

        $page->call('openPlan')->set('pkgTo', (string) $pro->id)->set('pkgWhen', 'next')->set('reason', 'Cost')->call('savePlan');
        $this->assertNotNull($order->fresh()->scheduled_package_id);

        $page->call('cancelScheduledPlan');
        $this->assertNull($order->fresh()->scheduled_package_id);
        $this->assertNull($practice->fresh()->scheduled_billable_providers);
        $this->assertTrue(ActivityLog::where('event_type', 'account.plan_schedule_cancelled')->exists());
    }

    public function test_it_validates_the_change(): void
    {
        [$page, , $order, $essential, $pro] = $this->setUpPage(['next_bill_date' => null]);

        $page->call('openPlan')->set('reason', 'Cost')->call('savePlan')->assertHasErrors('pkg');             // nothing changed
        $page->set('pkgTo', (string) $pro->id)->set('reason', '')->call('savePlan')->assertHasErrors('reason');
        $page->set('reason', 'Other')->call('savePlan')->assertHasErrors('note');
        $page->set('reason', 'Cost')->set('pkgWhen', 'next')->call('savePlan')->assertHasErrors('when');      // no next billed date
        $page->set('pkgWhen', 'now')->set('pkgProviders', 0)->call('savePlan')->assertHasErrors('providers');
        $page->call('stepProviders', -5)->assertSet('pkgProviders', 1);
        $this->assertSame($essential->id, $order->fresh()->package_id);
    }

    public function test_applying_a_package_request_marks_it_done(): void
    {
        Notification::fake();
        [$page, $account, $order, $essential, $pro] = $this->setUpPage();
        app(PlanChangeRequests::class)->request($account, $essential, $pro->id, 'annual', 'now', 'Practice request', null, User::factory()->create(['role' => UserRole::Admin]));

        $page->call('$refresh')->assertSee('Apply to current order')->call('openPlan', true)->assertSet('pkgTo', (string) $pro->id)->assertSet('reason', 'Practice request')->call('savePlan')->assertHasNoErrors();

        $this->assertSame($pro->id, $order->fresh()->package_id);
        $this->assertSame(PlanChangeRequest::DONE, PlanChangeRequest::firstOrFail()->status);
    }

    #[TestWith(['talkehr'])]
    #[TestWith(['cch'])]
    #[TestWith([null])]
    public function test_change_plan_is_locked_while_a_package_request_is_open(?string $source): void
    {
        Notification::fake();
        $locked = 'title="Finish or cancel the open package change request first"';
        [$page, $account, $order, $essential, $pro, $practice] = $this->setUpPage();
        $practice->update(['source_system' => $source]);

        $page->call('$refresh')->assertDontSeeHtml($locked);

        // The form was already open when the request came in: saving is refused too.
        $page->call('openPlan')->assertSet('modal', 'plan')->set('pkgTo', (string) $pro->id)->set('reason', 'Cost');
        app(PlanChangeRequests::class)->request($account, $essential, $pro->id, 'annual', 'now', 'Practice request', null, User::factory()->create(['role' => UserRole::Admin]));
        $page->call('savePlan')->assertHasErrors('pkg');
        $this->assertSame($essential->id, $order->fresh()->package_id);

        $page->call('closeModal')->assertSeeHtml($locked)->call('openPlan')->assertSet('modal', '')->assertDispatched('toast');

        // Cancelling the request unlocks it.
        $page->call('resolveRequest', 'cancelled')->assertDontSeeHtml($locked)->call('openPlan')->assertSet('modal', 'plan');
    }

    public function test_it_is_admin_only(): void
    {
        [, $account] = $this->setUpPage();

        Livewire::actingAs(User::factory()->create())->test('admin.account-detail', ['account' => $account])->assertForbidden();
    }
}
