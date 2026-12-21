<?php

namespace App\Models;

use App\Enums\IntakeSubmissionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['intake_submission_id', 'intake_question_id', 'response', 'has_documented_process', 'skipped', 'answered_at'])]
class IntakeAnswer extends Model
{
    public const CHANGED_AFTER_CERTIFICATION = 'intake.answer_changed_after_certification';

    /**
     * A client may still correct an answer while a certified intake waits for review. The certification
     * covered the answers as they stood, so every later change is written to the activity log: who, when
     * and which question. The answer text itself is not copied into the log.
     */
    protected static function booted(): void
    {
        static::saved(function (IntakeAnswer $answer): void {
            if (! $answer->wasRecentlyCreated && ! $answer->wasChanged(['response', 'has_documented_process', 'skipped'])) {
                return;
            }

            $submission = $answer->submission;

            if (! $submission || ! in_array($submission->status, [IntakeSubmissionStatus::Submitted, IntakeSubmissionStatus::UnderReview], true)) {
                return;
            }

            ActivityLog::record(
                self::CHANGED_AFTER_CERTIFICATION,
                'An intake answer was '.($answer->wasRecentlyCreated ? 'added' : 'changed').' after the intake was certified.',
                auth()->user(),
                $submission->order,
                $answer,
                ['intake_submission_id' => $submission->id, 'intake_question_id' => $answer->intake_question_id],
            );
        });
    }

    protected function casts(): array
    {
        return [
            'has_documented_process' => 'boolean',
            'skipped' => 'boolean',
            'answered_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'intake_submission_id');
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(IntakeQuestion::class, 'intake_question_id');
    }
}
