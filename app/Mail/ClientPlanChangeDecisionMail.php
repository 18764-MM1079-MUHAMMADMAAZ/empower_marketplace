<?php

namespace App\Mail;

use App\Mail\Concerns\RetriesWhenQueued;
use App\Models\PlanChangeRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Tells the client what the Empower team decided about their plan change request (or that it is now in effect). */
class ClientPlanChangeDecisionMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesWhenQueued, SerializesModels;

    public function __construct(public PlanChangeRequest $request, public bool $applied = false) {}

    public function envelope(): Envelope
    {
        $subject = match (true) {
            $this->applied => 'Your Plan Change Is Now in Effect',
            $this->request->status === PlanChangeRequest::APPROVED => 'Your Plan Change Request Was Approved',
            $this->request->status === PlanChangeRequest::REJECTED => 'Your Plan Change Request Was Not Approved',
            default => 'We Need More Information About Your Plan Change',
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.client.plan-change-decision',
            with: ['request' => $this->request, 'applied' => $this->applied, 'planUrl' => route('account').'#plan'],
        );
    }
}
