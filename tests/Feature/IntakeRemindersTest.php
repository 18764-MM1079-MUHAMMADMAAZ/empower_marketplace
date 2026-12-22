<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\IntakeEmail;
use App\Models\IntakeSubmission;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\ReminderSetting;
use App\Models\User;
use App\Services\AccountRecipients;
use App\Services\IntakeReminders;
use App\Services\IntakeReminderSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Accounts & Users admin: which stalled intakes are due a reminder, and who gets it (guide section 4.3). */
class IntakeRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
    }

    private function account(IntakeSubmissionStatus $status = IntakeSubmissionStatus::Draft, array $user = []): Account
    {
        $owner = User::factory()->create(['is_practice_admin' => true, ...$user]);
        $account = Practice::factory()->create(['user_id' => $owner->id])->account;
        $account->forceFill(['created_at' => now()->subDays(20)])->saveQuietly();
        $package = Package::where('slug', 'essential')->first() ?? Package::factory()->create(['slug' => 'essential']);
        $order = Order::factory()->create(['package_id' => $package->id, 'user_id' => $owner->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);
        IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status]);

        return $account->fresh();
    }

    private function email(Account $account, string $kind, int $daysAgo, ?User $to = null): IntakeEmail
    {
        return IntakeEmail::create([
            'user_id' => ($to ?? $account->users()->first())->id,
            'account_id' => $account->id,
            'kind' => $kind,
            'category' => $kind === IntakeEmail::REMINDER ? 'draft' : null,
            'sent_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_the_default_settings_are_the_prototypes(): void
    {
        $draft = ReminderSetting::where('category', 'draft')->first();
        $sentBack = ReminderSetting::where('category', 'reo')->first();

        $this->assertSame([60, 7, 30], [$draft->window_days, $draft->every_days, $draft->after_every_days]);
        $this->assertSame([60, 7, 15], [$sentBack->window_days, $sentBack->every_days, $sentBack->after_every_days]);
        $this->assertStringContainsString('{Intake link}', $draft->body);
        $this->assertTrue($draft->enabled);
    }

    public function test_the_schedule_steps_every_week_then_every_month(): void
    {
        $schedule = new IntakeReminderSchedule(60, 7, 30);

        $this->assertSame(7, $schedule->everyAt(0));
        $this->assertSame(7, $schedule->everyAt(59));
        $this->assertSame(30, $schedule->everyAt(60));
        $this->assertSame([7, 14, 21, 28, 35, 42, 49, 56, 63, 93, 123], $schedule->days(125));
        // 0 stops the reminders after the first period.
        $this->assertSame([7, 14, 21, 28, 35, 42, 49, 56, 63], (new IntakeReminderSchedule(60, 7, 0))->days(400));
    }

    public function test_a_new_incomplete_account_with_no_email_yet_is_due(): void
    {
        $account = $this->account();
        $state = app(IntakeReminders::class)->state($account);

        $this->assertSame('draft', $state->category);
        $this->assertTrue($state->due);
        $this->assertSame(0, $state->nextInDays);
        $this->assertSame(20, $state->ageDays);
        $this->assertNull($state->lastEmailAt);
    }

    public function test_it_is_not_due_until_the_interval_has_passed_since_the_last_email(): void
    {
        $account = $this->account();
        $this->email($account, IntakeEmail::INVITATION, 20);
        $reminder = $this->email($account, IntakeEmail::REMINDER, 3);

        $state = app(IntakeReminders::class)->state($account);

        $this->assertFalse($state->due);
        $this->assertSame(4, $state->nextInDays);
        $this->assertSame(3, $state->daysSinceLastEmail);
        $this->assertSame(7, $state->everyDays);

        $reminder->update(['sent_at' => now()->subDays(7)]);
        $this->assertTrue(app(IntakeReminders::class)->state($account)->due);
    }

    public function test_after_the_first_period_the_slower_interval_applies(): void
    {
        $account = $this->account();
        $this->email($account, IntakeEmail::INVITATION, 80);
        $this->email($account, IntakeEmail::REMINDER, 10);

        $state = app(IntakeReminders::class)->state($account);

        $this->assertSame(30, $state->everyDays);
        $this->assertFalse($state->due);
        $this->assertSame(20, $state->nextInDays);
    }

    public function test_an_accounts_own_schedule_replaces_the_days_but_not_the_switch(): void
    {
        $account = $this->account();
        $this->email($account, IntakeEmail::INVITATION, 20);
        $this->email($account, IntakeEmail::REMINDER, 3);
        $account->update(['reminder_window_days' => 90, 'reminder_every_days' => 3, 'reminder_after_every_days' => 0]);

        $this->assertTrue(app(IntakeReminders::class)->state($account->fresh())->due);

        ReminderSetting::where('category', 'draft')->update(['enabled' => false]);
        $state = app(IntakeReminders::class)->state($account->fresh());
        $this->assertFalse($state->scheduled);
        $this->assertFalse($state->due);
        $this->assertNull($state->nextInDays);
    }

    public function test_a_schedule_that_has_ended_sends_nothing(): void
    {
        $account = $this->account();
        $this->email($account, IntakeEmail::INVITATION, 100);
        ReminderSetting::where('category', 'draft')->update(['after_every_days' => 0]);

        $state = app(IntakeReminders::class)->state($account);

        $this->assertTrue($state->canRemind);
        $this->assertFalse($state->scheduled);
        $this->assertFalse($state->due);
    }

    public function test_a_sent_back_intake_counts_from_the_day_it_was_sent_back(): void
    {
        $account = $this->account(IntakeSubmissionStatus::Rejected);
        $this->email($account, IntakeEmail::INVITATION, 50);
        $this->email($account, IntakeEmail::SENT_BACK, 10);

        $state = app(IntakeReminders::class)->state($account);

        $this->assertSame('reo', $state->category);
        $this->assertSame(10, $state->ageDays);
        $this->assertSame(7, $state->everyDays);
        $this->assertTrue($state->due);
    }

    public function test_an_intake_nobody_has_opened_is_chased_as_incomplete(): void
    {
        $state = app(IntakeReminders::class)->state($this->account(IntakeSubmissionStatus::Pending));

        $this->assertSame('draft', $state->category);
        $this->assertTrue($state->canRemind);
        $this->assertTrue($state->due);
    }

    public function test_done_intakes_get_no_reminders(): void
    {
        foreach ([IntakeSubmissionStatus::Submitted, IntakeSubmissionStatus::Approved] as $status) {
            $state = app(IntakeReminders::class)->state($this->account($status));

            $this->assertNull($state->category);
            $this->assertFalse($state->canRemind);
            $this->assertFalse($state->due);
        }
    }

    public function test_a_suspended_account_or_one_with_nobody_to_email_is_paused(): void
    {
        $suspended = $this->account();
        $suspended->update(['status' => 'suspended']);
        $this->assertFalse(app(IntakeReminders::class)->state($suspended->fresh())->canRemind);

        $nobody = $this->account(IntakeSubmissionStatus::Draft, ['is_active' => false]);
        $this->assertFalse(app(IntakeReminders::class)->state($nobody)->canRemind);
    }

    public function test_emails_go_to_admins_and_the_office_manager_else_to_everyone(): void
    {
        $account = $this->account();
        $admin = $account->users()->first();
        $clerk = User::factory()->create();
        $manager = User::factory()->create();
        $inactiveAdmin = User::factory()->create(['is_practice_admin' => true, 'is_active' => false]);
        foreach ([$clerk, $manager, $inactiveAdmin] as $u) {
            Practice::factory()->create(['user_id' => $u->id, 'source_system' => null])->update(['account_id' => $account->id]);
        }
        $lms = LmsPractice::create(['source' => 'marketplace', 'external_practice_id' => (string) $account->external_practice_id, 'company_code' => 'MP-1', 'name' => 'P']);
        LmsMembership::create(['user_id' => $manager->id, 'lms_practice_id' => $lms->id, 'role' => LmsRole::OfficeManager, 'joined_at' => now()]);

        $recipients = app(AccountRecipients::class);

        $this->assertEqualsCanonicalizing([$admin->id, $manager->id, $inactiveAdmin->id], $recipients->contacts($account)->modelKeys());
        $this->assertEqualsCanonicalizing([$admin->id, $manager->id], $recipients->targets($account)->modelKeys());
        $this->assertSame('Admin', $recipients->roleLabel($account, $admin));
        $this->assertSame('Office manager', $recipients->roleLabel($account, $manager));
        $this->assertSame('Client', $recipients->roleLabel($account, $clerk));

        // With no admin and no office manager everyone is a contact.
        $plain = $this->account(IntakeSubmissionStatus::Draft, ['is_practice_admin' => false]);
        $this->assertCount(1, $recipients->targets($plain));
    }
}
