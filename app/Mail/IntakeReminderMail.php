<?php

namespace App\Mail;

use App\Enums\ReminderCategory;
use App\Listeners\LogIntakeEmail;
use App\Models\IntakeEmail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** A filled-in intake reminder for one person (see IntakeReminderEmail). Logged to the account's email history. */
class IntakeReminderMail extends Mailable
{
    /**
     * @param  list<array{0: string, 1: string}>  $parts  paragraphs and the intake button
     */
    public function __construct(
        public string $subjectLine,
        public array $parts,
        public ReminderCategory $category,
        public bool $isTest = false,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->isTest ? '[Test] ' : '').$this->subjectLine);
    }

    public function headers(): Headers
    {
        // A test email goes to the admin only and is not part of any account's history.
        return new Headers(text: $this->isTest ? [] : [
            LogIntakeEmail::HEADER => IntakeEmail::REMINDER,
            LogIntakeEmail::CATEGORY_HEADER => $this->category->value,
        ]);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.intake-reminder', with: ['parts' => $this->parts]);
    }
}
