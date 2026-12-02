<?php

namespace App\Mail;

use App\Enums\IntakeSubmissionStatus;
use App\Models\IntakeSubmission;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ClientSubmissionStatusMail extends Mailable
{
    use SerializesModels;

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

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.submissions.status-changed',
            with: ['submission' => $this->submission],
        );
    }
}
