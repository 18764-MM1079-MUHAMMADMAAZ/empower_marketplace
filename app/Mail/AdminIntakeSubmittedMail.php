<?php

namespace App\Mail;

use App\Mail\Concerns\RetriesWhenQueued;
use App\Models\IntakeSubmission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class AdminIntakeSubmittedMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesWhenQueued, SerializesModels;

    public function __construct(public IntakeSubmission $submission) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Intake Documents Submitted — Order #'.$this->submission->order_id,
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.intake-submitted',
            with: ['submission' => $this->submission],
        );
    }
}
