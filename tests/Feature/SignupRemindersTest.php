<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SignupReminderStage;
use App\Enums\UserRole;
use App\Mail\SignupReminderMail;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\Setting;
use App\Models\SignupReminder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class SignupRemindersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['app.public_launch_at' => null]);
    }

    private function clientCreated(int $daysAgo, array $attributes = []): User
    {
        $user = User::factory()->create(['created_at' => now()->subDays($daysAgo), ...$attributes]);
        Practice::factory()->create(['user_id' => $user->id]);

        return $user;
    }

    private function paidOrder(User $user, int $paidDaysAgo, ?IntakeSubmissionStatus $intake = null): Order
    {
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => Package::factory()->create(['name' => 'Professional'])->id,
            'payment_status' => PaymentStatus::Paid,
            'status' => OrderStatus::Paid,
            'paid_at' => now()->subDays($paidDaysAgo),
        ]);

        if ($intake) {
            IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $intake]);
        }

        return $order;
    }

    private function runReminders(): void
    {
        $this->artisan('reminders:send-signup')->assertSuccessful();
    }

    public function test_a_client_who_never_bought_gets_the_checkout_reminders_on_schedule(): void
    {
        $user = $this->clientCreated(1);

        $this->runReminders();
        Mail::assertNothingQueued();

        $this->travel(1)->days();
        $this->runReminders();
        Mail::assertQueued(SignupReminderMail::class, fn ($mail) => $mail->hasTo($user->email)
            && $mail->stage === SignupReminderStage::Checkout && $mail->reminderNumber === 1);

        // Same day again: nothing new.
        $this->runReminders();
        Mail::assertQueuedCount(1);

        $this->travel(5)->days();
        $this->runReminders();
        Mail::assertQueued(SignupReminderMail::class, fn ($mail) => $mail->reminderNumber === 2);

        $this->travel(7)->days();
        $this->runReminders();
        Mail::assertQueued(SignupReminderMail::class, fn ($mail) => $mail->reminderNumber === 3);

        // Three is the limit.
        $this->travel(30)->days();
        $this->runReminders();
        Mail::assertQueuedCount(3);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'reminder.signup_sent', 'user_id' => $user->id]);
    }

    public function test_a_paid_client_with_an_unfinished_intake_gets_the_intake_reminder(): void
    {
        $user = $this->clientCreated(30);
        $order = $this->paidOrder($user, 3, IntakeSubmissionStatus::Draft);

        $this->runReminders();

        Mail::assertQueued(SignupReminderMail::class, fn ($mail) => $mail->hasTo($user->email)
            && $mail->stage === SignupReminderStage::Intake && $mail->order->is($order));
        $this->assertDatabaseHas('signup_reminders', ['user_id' => $user->id, 'order_id' => $order->id, 'stage' => 'intake', 'reminder_number' => 1]);
    }

    public function test_a_paid_client_who_never_opened_the_intake_is_reminded_too(): void
    {
        $user = $this->clientCreated(30);
        $this->paidOrder($user, 3);

        $this->runReminders();

        Mail::assertQueued(SignupReminderMail::class, fn ($mail) => $mail->stage === SignupReminderStage::Intake);
    }

    public function test_finished_clients_admins_inactive_dummy_and_unsubscribed_accounts_are_skipped(): void
    {
        $this->paidOrder($this->clientCreated(30), 3, IntakeSubmissionStatus::Submitted);
        $this->clientCreated(3, ['role' => UserRole::Admin]);
        $this->clientCreated(3, ['is_active' => false]);
        $this->clientCreated(3, ['user_type' => 'dummy']);
        $this->clientCreated(3, ['notification_preferences' => [User::SIGNUP_REMINDERS_PREFERENCE => false]]);

        $this->runReminders();

        Mail::assertNothingQueued();
    }

    public function test_long_abandoned_accounts_are_not_emailed_when_reminders_start(): void
    {
        $this->clientCreated(120);

        $this->runReminders();

        Mail::assertNothingQueued();
    }

    public function test_reminders_keep_their_spacing_even_when_the_account_is_older(): void
    {
        // Created 20 days ago: every reminder is "due" by age, but they still go out a run apart.
        $user = $this->clientCreated(20);

        $this->runReminders();
        $this->runReminders();

        Mail::assertQueuedCount(1);
        $this->assertSame(1, SignupReminder::where('user_id', $user->id)->count());
    }

    public function test_no_checkout_reminders_while_purchases_are_gated_except_for_partner_clients(): void
    {
        Setting::write('public_launch_at', now()->addMonth()->toDateTimeString());
        $direct = $this->clientCreated(3);
        $partner = User::factory()->create(['created_at' => now()->subDays(3)]);
        Practice::factory()->create(['user_id' => $partner->id, 'source_system' => 'talkehr']);

        $this->runReminders();

        Mail::assertNotQueued(SignupReminderMail::class, fn ($mail) => $mail->hasTo($direct->email));
        Mail::assertQueued(SignupReminderMail::class, fn ($mail) => $mail->hasTo($partner->email));
    }

    public function test_the_dry_run_sends_nothing(): void
    {
        $this->clientCreated(3);

        $this->artisan('reminders:send-signup', ['--dry-run' => true])->assertSuccessful();

        Mail::assertNothingQueued();
        $this->assertDatabaseCount('signup_reminders', 0);
    }

    public function test_the_unsubscribe_link_stops_future_reminders(): void
    {
        $user = $this->clientCreated(3);

        $this->get(URL::signedRoute('reminders.unsubscribe', ['user' => $user->id]))
            ->assertRedirect(route('home'))
            ->assertSessionHas('toast');

        $this->assertFalse($user->fresh()->wantsSignupReminders());

        $this->runReminders();
        Mail::assertNothingQueued();
    }

    public function test_a_tampered_unsubscribe_link_is_rejected(): void
    {
        $user = $this->clientCreated(3);

        $this->get(route('reminders.unsubscribe', ['user' => $user->id]))->assertForbidden();

        $this->assertTrue($user->fresh()->wantsSignupReminders());
    }

    public function test_the_email_renders_for_both_stages_with_an_unsubscribe_link(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        $order = $this->paidOrder($user, 3);

        $checkout = (new SignupReminderMail($user, SignupReminderStage::Checkout, 1))->render();
        $this->assertStringContainsString('Jane', $checkout);
        $this->assertStringContainsString('Choose My Package', $checkout);
        $this->assertStringContainsString('reminders/unsubscribe', $checkout);

        $intake = (new SignupReminderMail($user, SignupReminderStage::Intake, 3, $order))->render();
        $this->assertStringContainsString('Continue My Intake', $intake);
        $this->assertStringContainsString('Professional', $intake);
        $this->assertStringContainsString('last reminder', $intake);
    }
}
