<?php

namespace App\Services;

use App\Enums\IntakeSubmissionStatus;
use App\Models\ActivityLog;
use App\Models\IntakeSubmission;

class IntakeReviewStarter
{
    /**
     * Moves a Submitted submission to Under Review. AI document generation does NOT start here:
     * the compliance team reviews the client's answers and uploads, then approves each document
     * for generation on the submission page (DocumentGenerationApprover).
     */
    public function start(IntakeSubmission $submission): void
    {
        if ($submission->status !== IntakeSubmissionStatus::Submitted) {
            return;
        }

        $submission->update(['status' => IntakeSubmissionStatus::UnderReview, 'under_review_started_at' => now()]);

        ActivityLog::record(
            'submission.under_review',
            "Submission for order #{$submission->order_id} moved to under review.",
            user: auth()->user(),
            order: $submission->order,
            subject: $submission,
        );
    }
}
