<?php

namespace App\Enums;

/**
 * The practice intake status an account shows in the Accounts & Users admin. It is worked out from
 * the account's intake submission (see AccountIntake), not stored.
 */
enum AccountIntakeStatus: string
{
    case NotStarted = 'not_started';
    case Incomplete = 'incomplete';
    case ReviewPending = 'review_pending';
    case SentBack = 'sent_back';
    case Approved = 'approved';
    /** Closed by Empower as not genuine (fake or bogus details). No reminders. */
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not started',
            self::Incomplete => 'Incomplete',
            self::ReviewPending => 'Review pending',
            self::SentBack => 'Sent back',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }

    /** The practice has done its part (submitted, approved or closed), so nothing is chased. */
    public function isDone(): bool
    {
        return in_array($this, [self::ReviewPending, self::Approved, self::Rejected], true);
    }

    /** The reminder category for this status: only Incomplete and Sent back get reminders. */
    public function reminderCategory(): ?string
    {
        return match ($this) {
            self::Incomplete => ReminderCategory::Incomplete->value,
            self::SentBack => ReminderCategory::SentBack->value,
            default => null,
        };
    }
}
