<?php

namespace App\Mail;

use App\Models\PlanChangeRequest;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** To admins: someone asked, on an account page, to move the account to another package. */
class PackageChangeRequestMail extends Mailable
{
    use SerializesModels;

    public function __construct(public PlanChangeRequest $request) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Package change requested: '.$this->request->account->displayName());
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.admin.package-change-request', with: ['request' => $this->request->loadMissing(['account', 'from', 'to', 'requestedBy'])]);
    }
}
