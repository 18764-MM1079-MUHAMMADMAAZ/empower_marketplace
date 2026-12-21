<?php

namespace App\Services;

/** Decides whether a partner user may sign up on the Marketplace (rules in config/signup.php). */
class SsoSignupRule
{
    public const BLOCKED_TITLE = 'Administrator rights needed';

    public const BLOCKED_MESSAGE = 'Only users with administrator rights for your practice can sign up for Empower Compliance. Please ask someone with administrator rights at your practice to sign up. Once they do, they can add you and assign your training. If you think you should have access, contact support@empowerhci.com.';

    public const ALREADY_SIGNED_UP_TITLE = 'Your practice has already signed up';

    public const ALREADY_SIGNED_UP_MESSAGE = 'The administrator of your practice has already signed up for Empower Compliance. Please contact the administrator of your practice: they can add you and assign your training. If you think you should have access, contact support@empowerhci.com.';

    /** @param 'talkehr'|'cch' $source */
    public function allows(string $source, ?string $role, ?bool $isAdmin, ?string $practiceId): bool
    {
        $rule = config("signup.{$source}");

        if (! is_array($rule)) {
            return false;
        }

        if (($rule['require_is_admin'] ?? false) && $isAdmin !== true) {
            return false;
        }

        $wide = in_array((string) $practiceId, array_map('strval', $rule['wide_practice_ids'] ?? []), true);
        $allowed = $wide ? ($rule['wide_roles'] ?? $rule['roles']) : $rule['roles'];
        $role = mb_strtolower(trim((string) $role));

        return $role !== '' && in_array($role, array_map(fn ($r) => mb_strtolower(trim($r)), $allowed), true);
    }
}
