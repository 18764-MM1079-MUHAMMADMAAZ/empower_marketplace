<?php

namespace Tests\Feature;

use App\Enums\AccountIntakeStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\AccountIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Accounts & Users admin: the practice intake status of an account, worked out from its submission. */
class AccountIntakeTest extends TestCase
{
    use RefreshDatabase;

    private function account(): Account
    {
        $user = User::factory()->create();

        return Practice::factory()->create(['user_id' => $user->id])->account;
    }

    private function submissionFor(Account $account, IntakeSubmissionStatus $status, array $order = [], array $submission = []): IntakeSubmission
    {
        $package = Package::where('slug', 'essential')->first() ?? Package::factory()->create(['slug' => 'essential']);
        $order = Order::factory()->create([
            'package_id' => $package->id,
            'user_id' => $account->practices()->first()->user_id,
            'payment_status' => PaymentStatus::Paid,
            'status' => OrderStatus::Paid,
            ...$order,
        ]);

        return IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status, ...$submission]);
    }

    public function test_an_account_with_no_order_is_not_started(): void
    {
        $this->assertSame(AccountIntakeStatus::NotStarted, app(AccountIntake::class)->status($this->account()));
    }

    #[DataProvider('mappings')]
    public function test_the_live_submission_status_maps_to_the_admin_status(IntakeSubmissionStatus $live, AccountIntakeStatus $expected): void
    {
        $account = $this->account();
        $this->submissionFor($account, $live);

        $this->assertSame($expected, app(AccountIntake::class)->status($account));
    }

    public static function mappings(): array
    {
        return [
            'pending (paid, not opened)' => [IntakeSubmissionStatus::Pending, AccountIntakeStatus::NotStarted],
            'draft' => [IntakeSubmissionStatus::Draft, AccountIntakeStatus::Incomplete],
            'submitted' => [IntakeSubmissionStatus::Submitted, AccountIntakeStatus::ReviewPending],
            'under review' => [IntakeSubmissionStatus::UnderReview, AccountIntakeStatus::ReviewPending],
            'approved' => [IntakeSubmissionStatus::Approved, AccountIntakeStatus::Approved],
            'rejected is sent back' => [IntakeSubmissionStatus::Rejected, AccountIntakeStatus::SentBack],
        ];
    }

    public function test_an_account_closed_as_not_genuine_is_rejected_whatever_its_submission_says(): void
    {
        $account = $this->account();
        $this->submissionFor($account, IntakeSubmissionStatus::Submitted);
        $account->update(['intake_closed_at' => now()]);

        $status = app(AccountIntake::class)->status($account->fresh());

        $this->assertSame(AccountIntakeStatus::Rejected, $status);
        $this->assertTrue($status->isDone());
        $this->assertNull($status->reminderCategory());
    }

    public function test_cancelled_and_unpaid_orders_do_not_count(): void
    {
        $account = $this->account();
        $this->submissionFor($account, IntakeSubmissionStatus::Approved, ['status' => OrderStatus::Cancelled]);
        $this->submissionFor($account, IntakeSubmissionStatus::Approved, ['payment_status' => PaymentStatus::Pending]);

        $this->assertSame(AccountIntakeStatus::NotStarted, app(AccountIntake::class)->status($account));
    }

    public function test_the_newest_live_order_stands_for_the_account(): void
    {
        $account = $this->account();
        $this->submissionFor($account, IntakeSubmissionStatus::Approved);
        $this->submissionFor($account, IntakeSubmissionStatus::Draft);

        $this->assertSame(AccountIntakeStatus::Incomplete, app(AccountIntake::class)->status($account));
    }

    public function test_only_incomplete_and_sent_back_are_chased(): void
    {
        $this->assertSame('draft', AccountIntakeStatus::Incomplete->reminderCategory());
        $this->assertSame('reo', AccountIntakeStatus::SentBack->reminderCategory());
        $this->assertNull(AccountIntakeStatus::NotStarted->reminderCategory());
        $this->assertNull(AccountIntakeStatus::ReviewPending->reminderCategory());
        $this->assertNull(AccountIntakeStatus::Approved->reminderCategory());
    }

    public function test_the_screen_an_unfinished_intake_stopped_at_maps_to_the_four_steps(): void
    {
        $intake = app(AccountIntake::class);
        $screen = fn (?string $s) => $intake->step(new IntakeSubmission(['wizard_screen' => $s]));

        $this->assertSame(0, $screen('documents'));
        $this->assertSame(0, $screen('b_address'));
        $this->assertSame(1, $screen('t_officers'));
        $this->assertSame(2, $screen('question'));
        $this->assertSame(3, $screen('done'));
        $this->assertSame('Team', AccountIntake::STEPS[$screen('t_it')]);
    }
}
