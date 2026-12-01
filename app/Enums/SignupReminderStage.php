<?php

namespace App\Enums;

/** Where a client stalled while signing up, for the "finish signing up" reminder emails. */
enum SignupReminderStage: string
{
    /** Has an account (or signed in with talkEHR / CareCloud) but never bought a package. */
    case Checkout = 'checkout';

    /** Bought a package but hasn't submitted their practice intake yet. */
    case Intake = 'intake';

    public function label(): string
    {
        return match ($this) {
            self::Checkout => 'Finish checkout',
            self::Intake => 'Finish practice intake',
        };
    }
}
