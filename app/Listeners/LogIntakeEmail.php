<?php

namespace App\Listeners;

use App\Models\IntakeEmail;
use App\Models\User;
use Illuminate\Mail\Events\MessageSent;

/**
 * Keeps the Accounts & Users "emails sent" history: any mail carrying the intake header (see
 * WelcomeCredentialsMail, ClientSubmissionStatusMail) is logged once per recipient who is a user.
 * Laravel finds this listener on its own from the type-hint on handle().
 */
class LogIntakeEmail
{
    public const HEADER = 'X-Empower-Intake-Kind';

    /** Set on reminders: the category (draft or reo) they were sent for. */
    public const CATEGORY_HEADER = 'X-Empower-Intake-Category';

    public function handle(MessageSent $event): void
    {
        $headers = $event->message->getHeaders();

        if (! $headers->has(self::HEADER)) {
            return;
        }

        $kind = $headers->get(self::HEADER)->getBodyAsString();
        $subject = $event->message->getSubject() ?? '';
        $category = $headers->has(self::CATEGORY_HEADER) ? $headers->get(self::CATEGORY_HEADER)->getBodyAsString() : null;

        foreach ($event->message->getTo() as $address) {
            $user = User::where('email', $address->getAddress())->first();

            if (! $user) {
                continue;
            }

            IntakeEmail::create([
                'user_id' => $user->id,
                'account_id' => $user->account?->id,
                'kind' => $kind,
                'category' => $category,
                'subject' => $subject,
                'sent_at' => now(),
            ]);
        }
    }
}
