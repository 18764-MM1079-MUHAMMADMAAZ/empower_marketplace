<?php

namespace App\Services;

use App\Enums\AiExtractionStatus;
use App\Enums\DocumentStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Jobs\GenerateComplianceDocument;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\IntakeUpload;
use App\Models\User;

/**
 * Per-document AI generation. Nothing is generated when an intake is submitted or an upload is
 * read: an admin reviews the client's answers and uploads, then picks "Approve for generation"
 * (first time) or "Regenerate" (again) on each document in Document Review. Clients can only ask
 * for an update (GeneratedDocument::update_requested_at); it doesn't run the AI.
 */
class DocumentGenerationApprover
{
    /** Why this document can't be generated right now, or null when it can. */
    public function blockedReason(GeneratedDocument $document): ?string
    {
        $document->loadMissing('order.intakeSubmission.intakeUploads', 'intakeUpload');

        if ($document->document_type->isManualUploadOnly()) {
            return 'This report is uploaded by an admin, not generated.';
        }

        $submission = $document->order->intakeSubmission;

        if (! $submission || in_array($submission->status, [IntakeSubmissionStatus::Draft, IntakeSubmissionStatus::Pending], true)) {
            return 'The client hasn\'t submitted their intake yet.';
        }

        if ($document->status === DocumentStatus::Generating) {
            return 'This document is being generated right now.';
        }

        if ($document->order->blockedFromAiGeneration()) {
            return 'The client\'s free trial has ended, so AI generation is paused for this order.';
        }

        $source = $this->sourceUpload($document);

        if ($source !== null && in_array($source->ai_extraction_status, [AiExtractionStatus::Pending, AiExtractionStatus::Processing], true)) {
            return 'The client\'s uploaded file is still being read. Try again in a minute.';
        }

        if ($source !== null && $source->ai_extraction_status === AiExtractionStatus::Failed) {
            return 'The client\'s uploaded file couldn\'t be read. Choose "Retry reading the upload" first, or upload a custom file.';
        }

        return null;
    }

    /**
     * Starts AI generation of this one document. Also moves a Submitted intake to Under Review,
     * since an admin is now working on it, and clears a client's update request.
     */
    public function approve(GeneratedDocument $document, User $admin, bool $regenerate = false): void
    {
        $submission = $document->order->intakeSubmission;

        if ($submission?->status === IntakeSubmissionStatus::Submitted) {
            app(IntakeReviewStarter::class)->start($submission);
        }

        // Kept for the submission list ("generation started") and older reports.
        if ($submission && $submission->documents_generation_started_at === null) {
            $submission->update(['documents_generation_started_at' => now(), 'documents_generation_started_by' => $admin->id]);
        }

        $document->update([
            'generation_approved_at' => now(),
            'generation_approved_by' => $admin->id,
            'update_requested_at' => null,
            'update_requested_by' => null,
            // A failed attempt goes back to waiting, so the page shows it as in progress again.
            ...($document->status === DocumentStatus::Failed ? ['status' => DocumentStatus::Pending] : []),
        ]);

        GenerateComplianceDocument::dispatch($document->order, $document->document_type, $document->oshaLocation, $document->intakeUpload);

        $label = $document->document_type->label();
        ActivityLog::record(
            $regenerate ? 'document.regenerate_approved' : 'document.generation_approved',
            ($regenerate ? "Regeneration of {$label}" : "AI generation of {$label}")." approved for order #{$document->order_id}.",
            user: $admin,
            order: $document->order,
            subject: $document,
        );
    }

    /** The client upload this document is built from: its own upload, or its linked questionnaire. */
    private function sourceUpload(GeneratedDocument $document): ?IntakeUpload
    {
        if ($document->intakeUpload) {
            return $document->intakeUpload;
        }

        $linkedType = $document->document_type->linkedQuestionnaireType();

        return $linkedType
            ? $document->order->intakeSubmission?->intakeUploads->first(fn (IntakeUpload $upload) => $upload->upload_type === $linkedType)
            : null;
    }
}
