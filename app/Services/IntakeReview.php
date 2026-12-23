<?php

namespace App\Services;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Mail\ClientDocumentsApprovedMail;
use App\Mail\ClientSubmissionStatusMail;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\IntakeSubmission;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The reviewer's decisions on a practice's intake: approve it, send it back with notes, send it back
 * to be filled in again, or close it as not genuine. Used by the submission review page and by the
 * Account page, so both do exactly the same thing. Each method returns a notice when the client's
 * email could not be sent (null when everything went through).
 */
class IntakeReview
{
    public function approve(IntakeSubmission $submission, User $by): ?string
    {
        $notice = null;

        // The submission and its order change together or not at all.
        DB::transaction(function () use ($submission, $by) {
            $submission->update(['status' => IntakeSubmissionStatus::Approved, 'reviewer_notes' => null, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);
            $submission->order->update(['status' => OrderStatus::Approved]);
        });

        // A question the client never answered no longer holds anything up: close it, and clear its bell notification.
        $submission->reviewerQuestions()->whereNull('reply')->whereNull('closed_at')->update(['closed_at' => now()]);
        $submission->order->user->unreadNotifications()->where('data->title', 'Your reviewer has a question')->update(['read_at' => now()]);

        ActivityLog::record('submission.approved', "Submission for order #{$submission->order_id} approved.", user: $by, order: $submission->order, subject: $submission);

        // Approving is the only approval action: every document with a file ready is finalised in the
        // same step. The client hears about it once, below, for the submission as a whole.
        $ready = GeneratedDocument::where('order_id', $submission->order_id)->get()->filter(fn (GeneratedDocument $d) => $d->canBeApproved());

        if ($ready->isNotEmpty()) {
            foreach ($ready as $document) {
                $document->update(['reviewed_at' => now(), 'reviewed_by' => $by->id, 'revoked_at' => null]);
            }

            ActivityLog::record('documents.approved', "{$ready->count()} document(s) approved for order #{$submission->order_id}.", user: $by, order: $submission->order, metadata: ['document_types' => $ready->map(fn ($d) => $d->document_type->value)->all()]);
        }

        $client = $submission->order->user;
        $client->notify(new ClientNotification('Your submission was approved', 'Your intake has been reviewed and approved.', route('portal')));

        try {
            Mail::to($client->email)->send(new ClientSubmissionStatusMail($submission));
        } catch (Throwable $e) {
            report($e);
            $notice = 'Submission approved, but the client notification email failed to send.';
        }

        // One consolidated "your documents are ready" email, in case some were approved earlier.
        $allReady = GeneratedDocument::where('order_id', $submission->order_id)->get()->filter(fn (GeneratedDocument $d) => $d->isReady());

        if ($allReady->isNotEmpty()) {
            try {
                Mail::to($client->email)->send(new ClientDocumentsApprovedMail($submission->order, $allReady));
            } catch (Throwable $e) {
                report($e);
                $notice = trim(($notice ? $notice.' ' : '').'Submission approved, but the documents-ready email failed to send.');
            }
        }

        return $notice;
    }

    /** Sends the intake back with the reviewer's notes (it shows as "Sent back for resubmission"). */
    public function sendBack(IntakeSubmission $submission, string $notes, User $by): ?string
    {
        $submission->update(['status' => IntakeSubmissionStatus::Rejected, 'reviewer_notes' => $notes, 'reviewed_by' => $by->id, 'reviewed_at' => now()]);

        ActivityLog::record('submission.rejected', "Submission for order #{$submission->order_id} rejected.", user: $by, order: $submission->order, subject: $submission, metadata: ['reviewer_notes' => $notes]);

        $submission->order->user->notify(new ClientNotification('Changes requested on your submission', 'Your reviewer sent your intake back with notes. Please review and resubmit.', route('portal')));

        try {
            Mail::to($submission->order->user->email)->send(new ClientSubmissionStatusMail($submission));
        } catch (Throwable $e) {
            report($e);

            return 'Submission rejected, but the client notification email failed to send.';
        }

        return null;
    }

    /** Puts the intake back to a draft the practice fills in and certifies again (answers and uploads are kept). */
    public function sendBackToDraft(IntakeSubmission $submission, User $by): ?string
    {
        $submission->update([
            'status' => IntakeSubmissionStatus::Draft, 'reviewer_notes' => null, 'reviewed_by' => null, 'reviewed_at' => null, 'submitted_at' => null,
            'certified_by_name' => null, 'certified_by_title' => null, 'certified_signature' => null, 'certified_at' => null,
        ]);

        ActivityLog::record('submission.sent_back_for_resubmission', "Submission for order #{$submission->order_id} sent back to the client for resubmission.", user: $by, order: $submission->order, subject: $submission);

        $client = $submission->order->user;
        $client->notify(new ClientNotification('Please resubmit your intake', 'Your intake was sent back to you. Your answers and uploads are saved; please review, certify and submit it again.', route('portal')));

        try {
            Mail::to($client->email)->send(new ClientSubmissionStatusMail($submission->fresh(['order.package'])));
        } catch (Throwable $e) {
            report($e);

            return 'Sent back for resubmission, but the email to the client failed to send.';
        }

        return null;
    }

    /** Closes the account's intake as not genuine: no more reminders, shown as Rejected. */
    public function close(Account $account, string $reason, User $by): void
    {
        $account->update(['intake_closed_at' => now(), 'intake_closed_by' => $by->id]);

        ActivityLog::record('account.intake_rejected', "Practice intake rejected as not genuine: {$reason}", user: $by, subject: $account, metadata: ['account_id' => $account->id, 'reason' => $reason]);
    }

    /** Takes a closed intake back to where the submission itself says it is. */
    public function reopen(Account $account, User $by): void
    {
        $account->update(['intake_closed_at' => null, 'intake_closed_by' => null]);

        ActivityLog::record('account.intake_reopened', 'Practice intake reopened after being rejected.', user: $by, subject: $account, metadata: ['account_id' => $account->id]);
    }
}
