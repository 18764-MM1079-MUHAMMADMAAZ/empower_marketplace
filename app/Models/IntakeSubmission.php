<?php

namespace App\Models;

use App\Enums\IntakeSubmissionStatus;
use Database\Factories\IntakeSubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

#[Fillable([
    'order_id', 'status', 'handbook_answers',
    'reviewer_notes', 'reviewed_by', 'reviewed_at', 'approval_welcome_shown_at', 'submitted_at', 'under_review_started_at',
    'documents_generation_started_at', 'documents_generation_started_by',
    'certified_by_name', 'certified_by_title', 'certified_signature', 'certified_at',
    'wizard_screen', 'wizard_reached_screens', 'wizard_skipped_question_ids', 'wizard_missing_document_categories',
    'wizard_selected_services', 'wizard_section_gates', 'wizard_skipped_section_ids', 'wizard_skipped_screens', 'wizard_unlocked', 'overdue_notified_at',
])]
class IntakeSubmission extends Model
{
    /** @use HasFactory<IntakeSubmissionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => IntakeSubmissionStatus::class,
            'handbook_answers' => 'array',
            'reviewed_at' => 'datetime',
            'approval_welcome_shown_at' => 'datetime',
            'submitted_at' => 'datetime',
            'under_review_started_at' => 'datetime',
            'documents_generation_started_at' => 'datetime',
            'certified_at' => 'datetime',
            'wizard_reached_screens' => 'array',
            'wizard_skipped_question_ids' => 'array',
            'wizard_missing_document_categories' => 'array',
            'wizard_selected_services' => 'array',
            'wizard_section_gates' => 'array',
            'wizard_skipped_section_ids' => 'array',
            'wizard_skipped_screens' => 'array',
            'wizard_unlocked' => 'boolean',
            'overdue_notified_at' => 'datetime',
        ];
    }

    /** The review time promised to the client ("3–5 business days"): the last day of it. */
    public const REVIEW_BUSINESS_DAYS = 5;

    /** The statuses of a submission that has been sent and is waiting for the compliance team. */
    private const WAITING = [IntakeSubmissionStatus::Pending, IntakeSubmissionStatus::Submitted, IntakeSubmissionStatus::UnderReview];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** When the promised review time runs out, counted in weekdays from the day it was submitted. */
    public function reviewDueAt(): ?Carbon
    {
        return $this->submitted_at?->copy()->addWeekdays(self::REVIEW_BUSINESS_DAYS);
    }

    /** Still waiting for the compliance team after the time promised to the client. */
    public function isOverdue(): bool
    {
        return in_array($this->status, self::WAITING, true) && ($this->reviewDueAt()?->isPast() ?? false);
    }

    /** @param Builder<IntakeSubmission> $query */
    public function scopeOverdue($query)
    {
        return $query->whereIn('status', self::WAITING)
            ->whereNotNull('submitted_at')
            ->where('submitted_at', '<=', now()->subWeekdays(self::REVIEW_BUSINESS_DAYS));
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function intakeUploads(): HasMany
    {
        return $this->hasMany(IntakeUpload::class);
    }

    /** Reviewer-to-client questions, oldest first. */
    public function reviewerQuestions(): HasMany
    {
        return $this->hasMany(ReviewerQuestion::class)->oldest('id');
    }

    public function intakeAnswers(): HasMany
    {
        return $this->hasMany(IntakeAnswer::class);
    }

    /** The admin who approved the first document for generation (DocumentGenerationApprover). */
    public function documentsGenerationStartedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'documents_generation_started_by');
    }

    public function allUploadsProcessed(): bool
    {
        return $this->intakeUploads()
            ->whereNotIn('ai_extraction_status', ['completed', 'failed'])
            ->doesntExist();
    }

    /**
     * An upgrade that adds the workflow questions to an intake filled in without them (Essential → Professional
     * and up): what was answered still counts, but the intake is no longer finished. It reopens at the first new
     * section, and every section is open in the section menu. Does nothing once the intake has been submitted.
     */
    public function reopenForNewQuestions(): void
    {
        $this->wizard_unlocked = true;

        if (in_array($this->status, [IntakeSubmissionStatus::Draft, IntakeSubmissionStatus::Pending], true) && $this->wizard_screen === 'done') {
            $this->wizard_screen = 't_practice';
        }

        $this->save();
    }
}
