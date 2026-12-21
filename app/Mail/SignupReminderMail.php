<?php

namespace App\Mail;

use App\Enums\SignupReminderStage;
use App\Mail\Concerns\RetriesWhenQueued;
use App\Models\Order;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\URL;

/** "Finish signing up" reminder (reminders:send-signup): the 1st, 2nd or 3rd nudge for a stage. */
class SignupReminderMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesWhenQueued, SerializesModels;

    public function __construct(
        public User $user,
        public SignupReminderStage $stage,
        public int $reminderNumber,
        public ?Order $order = null,
    ) {}

    public function envelope(): Envelope
    {
        $final = $this->reminderNumber >= count(config('reminders.signup.days'));

        return new Envelope(subject: match ($this->stage) {
            SignupReminderStage::Checkout => $final
                ? 'Last reminder: your Empower compliance account is waiting'
                : 'Finish setting up your Empower compliance account',
            SignupReminderStage::Intake => $final
                ? 'Last reminder: we need your practice details to build your manuals'
                : 'Finish your practice intake so we can build your compliance manuals',
        });
    }

    public function headers(): Headers
    {
        // Lets mail apps show their own "Unsubscribe" button.
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->unsubscribeUrl().'>']);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.client.signup-reminder',
            with: [
                'firstName' => strtok(trim($this->user->name), ' ') ?: 'there',
                'stage' => $this->stage,
                'packageName' => $this->order?->package?->name,
                'isFinal' => $this->reminderNumber >= count(config('reminders.signup.days')),
                'continueUrl' => $this->stage === SignupReminderStage::Checkout ? route('home').'#pricing' : route('portal'),
                'unsubscribeUrl' => $this->unsubscribeUrl(),
            ],
        );
    }

    private function unsubscribeUrl(): string
    {
        return URL::signedRoute('reminders.unsubscribe', ['user' => $this->user->id]);
    }
}
