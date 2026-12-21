<?php

namespace App\Mail;

use App\Enums\IntakeSubmissionStatus;
use App\Listeners\LogIntakeEmail;
use App\Mail\Concerns\RetriesWhenQueued;
use App\Models\IntakeEmail;
use App\Models\IntakeSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

class ClientSubmissionStatusMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesWhenQueued, SerializesModels;

    public function __construct(public IntakeSubmission $submission) {}

    public function envelope(): Envelope
    {
        $subject = match ($this->submission->status) {
            IntakeSubmissionStatus::Approved => 'Your Intake Documents Have Been Approved',
            // Sent back for resubmission by an admin (no reviewer notes, nothing to correct).
            IntakeSubmissionStatus::Draft => 'Please Resubmit Your Intake',
            default => 'Action Needed on Your Intake Documents',
        };

        return new Envelope(subject: $subject);
    }

    /** A sent-back result is part of the account's intake email history (approvals are not chased). */
    public function headers(): Headers
    {
        return new Headers(text: $this->submission->status === IntakeSubmissionStatus::Approved
            ? []
            : [LogIntakeEmail::HEADER => IntakeEmail::SENT_BACK]);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.submissions.status-changed',
            with: ['submission' => $this->submission],
        );
    }
}
