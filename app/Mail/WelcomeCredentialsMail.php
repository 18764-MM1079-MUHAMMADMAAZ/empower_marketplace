<?php

namespace App\Mail;

use App\Listeners\LogIntakeEmail;
use App\Mail\Concerns\RetriesWhenQueued;
use App\Models\IntakeEmail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/** Carries a temporary password, so its queued copy is encrypted in the jobs and failed_jobs tables. */
class WelcomeCredentialsMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable, RetriesWhenQueued, SerializesModels;

    /** @param  bool  $includesLms  the sign-up bought an LMS package: the email also explains how to
     *  start training ("Go to LMS", pick a role), so they get one welcome email (gap 2, spec §4). */
    public function __construct(public User $user, public string $password, public bool $includesLms = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Welcome to '.config('app.name').' — Your Login Details',
        );
    }

    /** Marks this as an intake invitation so it shows in the account's email history. */
    public function headers(): Headers
    {
        return new Headers(text: [LogIntakeEmail::HEADER => IntakeEmail::INVITATION]);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.auth.welcome-credentials',
            with: [
                'user' => $this->user,
                'password' => $this->password,
                'loginUrl' => route('login'),
                'includesLms' => $this->includesLms,
                // Goes through Marketplace sign-in, then single sign-on into Moodle.
                'lmsUrl' => route('lms.launch'),
            ],
        );
    }
}
