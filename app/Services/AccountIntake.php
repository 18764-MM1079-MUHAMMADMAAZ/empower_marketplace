<?php

namespace App\Services;

use App\Enums\AccountIntakeStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Models\Account;
use App\Models\IntakeSubmission;
use App\Models\Order;

/**
 * An account's practice intake as the Accounts & Users admin shows it. The status is worked out from
 * the account's current intake submission rather than stored, so it can't drift from the real one.
 *
 *   no paid order, or the intake not opened yet ... Not started
 *   draft ........................................... Incomplete (and the screen it stopped at)
 *   submitted / under review ........................ Review pending
 *   rejected (the admin sent it back for changes) ... Sent back
 *   approved ........................................ Approved
 *   closed on the account as not genuine ............ Rejected
 */
class AccountIntake
{
    /** The four screens the admin shows progress on, in order. */
    public const STEPS = ['Practice', 'Team', 'Documents', 'Review'];

    /** The intake submission that stands for the account: that of its newest live order. */
    public function submission(Account $account): ?IntakeSubmission
    {
        return IntakeSubmission::query()
            ->whereIn('order_id', $account->orders()
                ->whereIn('payment_status', Order::PAID_STATUSES)
                ->where('status', '!=', OrderStatus::Cancelled)
                ->whereNull('cancelled_at')
                ->select('orders.id'))
            ->latest('id')
            ->first();
    }

    public function status(Account $account, ?IntakeSubmission $submission = null): AccountIntakeStatus
    {
        if ($account->intake_closed_at !== null) {
            return AccountIntakeStatus::Rejected;
        }

        $submission ??= $this->submission($account);

        return match ($submission?->status) {
            IntakeSubmissionStatus::Draft => AccountIntakeStatus::Incomplete,
            IntakeSubmissionStatus::Submitted, IntakeSubmissionStatus::UnderReview => AccountIntakeStatus::ReviewPending,
            IntakeSubmissionStatus::Rejected => AccountIntakeStatus::SentBack,
            IntakeSubmissionStatus::Approved => AccountIntakeStatus::Approved,
            default => AccountIntakeStatus::NotStarted,
        };
    }

    /**
     * Which of the four screens an unfinished intake stopped at, as an index into STEPS. The live
     * wizard starts with the documents upload, then practice basics, then the team, then the
     * workflow questions; those map onto Practice, Team and Documents, and Review is the last.
     */
    public function step(IntakeSubmission $submission): int
    {
        $screen = (string) $submission->wizard_screen;

        return match (true) {
            $screen === '', $screen === 'documents', str_starts_with($screen, 'b_') => 0,
            str_starts_with($screen, 't_') => 1,
            in_array($screen, ['services', 'gate', 'question'], true) => 2,
            default => 3,
        };
    }
}
