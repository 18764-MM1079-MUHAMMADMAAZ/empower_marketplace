<?php

namespace App\Mail;

use App\Models\LmsPractice;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * v6 C4: invites the practice's admin on record once the first colleague joined the Empower LMS
 * (BR-15), and again on day 7 (BR-17). The link signs them in through Empower Marketplace and
 * makes them practice admin with no approval (BR-16, screen C2).
 */
class LmsAdminInviteMail extends Mailable
{
    use SerializesModels;

    public function __construct(public LmsPractice $practice, public ?string $recipientName = null, public bool $reminder = false) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->reminder
            ? "Reminder: {$this->practice->name} is waiting for its Empower LMS admin"
            : "Your team has joined Empower LMS: set up {$this->practice->name} as practice admin");
    }

    public function content(): Content
    {
        $members = $this->practice->memberships()->whereNotNull('joined_at')->whereNull('suspended_at')->count();
        $waiting = $this->practice->memberships()
            ->whereHas('accessRequests', fn ($q) => $q->where('status', 'pending'))
            ->count();

        return new Content(
            markdown: 'emails.lms.admin-invite',
            with: [
                'practice' => $this->practice,
                'name' => $this->recipientName,
                'reminder' => $this->reminder,
                'members' => $members,
                'waiting' => $waiting,
                'url' => route('lms.invite', $this->practice),
            ],
        );
    }
}
