<?php

namespace App\Enums;

/** The two kinds of stalled practice intake that get email reminders (stored values match the prototype). */
enum ReminderCategory: string
{
    case Incomplete = 'draft';
    case SentBack = 'reo';

    public function label(): string
    {
        return match ($this) {
            self::Incomplete => 'Incomplete',
            self::SentBack => 'Sent back for resubmission',
        };
    }
}
