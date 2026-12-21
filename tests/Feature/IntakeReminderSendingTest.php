<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\ReminderCategory;
use App\Enums\UserRole;
use App\Mail\IntakeReminderMail;
use App\Models\Account;
use App\Models\IntakeEmail;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\ReminderSetting;
use App\Models\User;
use App\Services\IntakeReminderEmail;
use App\Services\IntakeReminderSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/** The Intake Reminders page and the emails it sends (guide section 4.3 and 6). */
class IntakeReminderSendingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 09:00:00');
    }

    private function account(IntakeSubmissionStatus $status = IntakeSubmissionStatus::Draft): Account
    {
        $owner = User::factory()->create(['is_practice_admin' => true, 'name' => 'Marcus Carter']);
        $account = Practice::factory()->create(['user_id' => $owner->id, 'name' => 'Northgate Pediatrics'])->account;
        $account->forceFill(['created_at' => now()->subDays(20)])->saveQuietly();
        $package = Package::where('slug', 'essential')->first() ?? Package::factory()->create(['slug' => 'essential']);
        $order = Order::factory()->create(['package_id' => $package->id, 'user_id' => $owner->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);
        IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status]);

        return $account->fresh();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    public function test_a_reminder_is_filled_in_sent_and_logged(): void
    {
        Mail::fake();
        $account = $this->account();

        $sent = app(IntakeReminderSender::class)->send($account);

        $this->assertSame(1, $sent);
        Mail::assertSent(IntakeReminderMail::class, function (IntakeReminderMail $m) {
            return $m->hasTo($m->to[0]['address']) && $m->subjectLine === 'Finish your practice intake for Northgate Pediatrics'
                && collect($m->parts)->contains(fn ($p) => $p[0] === 'p' && str_contains($p[1], 'Hi Marcus,'))
                && collect($m->parts)->contains(fn ($p) => $p[0] === 'button');
        });
    }

    public function test_the_real_mail_is_logged_to_the_account_history_with_its_category(): void
    {
        $account = $this->account();

        app(IntakeReminderSender::class)->send($account);

        $this->assertDatabaseHas('intake_emails', ['account_id' => $account->id, 'kind' => 'Reminder', 'category' => 'draft']);
    }

    public function test_nothing_is_sent_for_approved_suspended_or_unreachable_accounts(): void
    {
        Mail::fake();
        $sender = app(IntakeReminderSender::class);

        $this->assertSame(0, $sender->send($this->account(IntakeSubmissionStatus::Approved)));

        $suspended = $this->account();
        $suspended->update(['status' => AccountStatus::Suspended]);
        $this->assertSame(0, $sender->send($suspended));

        $noOne = $this->account();
        $noOne->users()->update(['users.is_active' => false]);
        $this->assertSame(0, $sender->send($noOne));

        Mail::assertNothingOutgoing();
    }

    public function test_send_due_only_sends_to_accounts_that_are_due_and_in_the_category(): void
    {
        Mail::fake();
        $due = $this->account();
        $recent = $this->account();
        IntakeEmail::create(['user_id' => $recent->users()->first()->id, 'account_id' => $recent->id, 'kind' => 'Reminder', 'category' => 'draft', 'sent_at' => now()->subDay()]);

        $result = app(IntakeReminderSender::class)->sendDue(ReminderCategory::Incomplete);

        $this->assertSame(['accounts' => 1, 'emails' => 1], $result);
        $this->assertNotSame($due->id, $recent->id);
    }

    public function test_a_test_email_goes_only_to_the_admin_and_is_not_logged(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->account();

        app(IntakeReminderSender::class)->sendTest($admin, ReminderCategory::Incomplete, 'Hello {Practice name}', "Hi {Recipient name}\n\n{Intake link}");

        Mail::assertSent(IntakeReminderMail::class, fn ($m) => $m->hasTo($admin->email) && $m->isTest);
        $this->assertDatabaseCount('intake_emails', 0);
    }

    public function test_the_command_respects_the_global_switch(): void
    {
        Mail::fake();
        $this->account();

        config(['intake.reminders_enabled' => false]);
        $this->artisan('intake:send-reminders')->assertSuccessful();
        Mail::assertNothingOutgoing();

        config(['intake.reminders_enabled' => true]);
        $this->artisan('intake:send-reminders')->assertSuccessful();
        Mail::assertSent(IntakeReminderMail::class, 1);
    }

    public function test_draft_checks(): void
    {
        $email = app(IntakeReminderEmail::class);

        $this->assertSame([], $email->problems(ReminderCategory::Incomplete, 'Hi {Practice name}', 'Open {Intake link} {Current screen}'));
        $this->assertArrayHasKey('subject', $email->problems(ReminderCategory::Incomplete, '', 'x {Intake link}'));
        $this->assertArrayHasKey('body', $email->problems(ReminderCategory::Incomplete, 's', 'no link here'));
        $this->assertStringContainsString('not a placeholder', $email->problems(ReminderCategory::Incomplete, 's', '{Nope} {Intake link}')['body']);
        $this->assertStringContainsString('for this category', $email->problems(ReminderCategory::SentBack, 's', '{Current screen} {Intake link}')['body']);
    }

    public function test_the_page_saves_valid_changes_and_rejects_invalid_ones(): void
    {
        $page = Livewire::actingAs($this->admin())->test('admin.intake-reminders')
            ->assertSee('Incomplete reminders')
            ->set('drafts.draft.win', 90)
            ->call('save')->assertHasNoErrors();

        $this->assertSame(90, ReminderSetting::for(ReminderCategory::Incomplete)->window_days);

        $page->set('drafts.draft.e1', 500)->call('save')->assertHasErrors(['drafts.draft.e1'])
            ->set('drafts.draft.e1', 7)->set('drafts.draft.body', 'No link')->call('save')->assertHasErrors(['drafts.draft.body'])
            ->call('useOriginal')->call('save')->assertHasNoErrors();

        $this->assertSame(7, ReminderSetting::for(ReminderCategory::Incomplete)->every_days);
    }

    public function test_the_page_lists_due_accounts_and_remind_sends(): void
    {
        Mail::fake();
        $account = $this->account();

        Livewire::actingAs($this->admin())->test('admin.intake-reminders')
            ->assertSee('Northgate Pediatrics')->assertSee('Due today')
            ->call('remind', $account->id);

        Mail::assertSent(IntakeReminderMail::class, 1);
    }
}
