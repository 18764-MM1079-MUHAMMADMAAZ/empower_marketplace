<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * The columns that record a client accepting the Terms & Conditions for an order: when, from where
 * (IP address and device, kept as evidence and not printed) and who, as they were at that moment.
 */
class OrderTermsAcceptance
{
    /** The title a user accepts under: the title on their profile, else practice administrator. */
    public static function titleFor(?User $user): ?string
    {
        return filled($user?->title) ? $user->title : ($user?->is_practice_admin ? 'Practice administrator' : null);
    }

    /** @return array<string, mixed> */
    public static function fields(?User $user): array
    {
        return [
            'terms_accepted_at' => now(),
            'terms_accepted_ip' => request()->ip(),
            'terms_accepted_by_name' => $user?->name,
            'terms_accepted_by_title' => self::titleFor($user),
            'terms_accepted_by_email' => $user?->email,
            'terms_accepted_user_agent' => Str::limit((string) request()->userAgent(), 255, '') ?: null,
        ];
    }
}
