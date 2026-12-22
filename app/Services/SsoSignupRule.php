<?php

namespace App\Services;

/** Decides whether a partner user may sign up on the Marketplace (rules in config/signup.php). */
class SsoSignupRule
{
    public const BLOCKED_TITLE = 'Administrator rights needed';

    public const BLOCKED_MESSAGE = 'Only users with administrator rights for your practice can sign up for Empower Compliance. Please ask someone with administrator rights at your practice to sign up. Once they do, they can add you and assign your training. If you think you should have access, contact support@empowerhci.com.';

    public const ALREADY_SIGNED_UP_TITLE = 'Your practice has already signed up';

    public const ALREADY_SIGNED_UP_MESSAGE = 'The administrator of your practice has already signed up for Empower Compliance. Please contact the administrator of your practice: they can add you and assign your training. If you think you should have access, contact support@empowerhci.com.';

    /**
     * The one role that qualified a user, spelled as in config/signup.php (CareCloud may send several,
     * e.g. "OFFICE MANAGER, CASE MANAGER"; only the qualifying one is kept). Null when none qualifies.
     */
    public function matchedRole(string $source, ?string $role): ?string
    {
        $rule = config("signup.{$source}");

        if (! is_array($rule)) {
            return null;
        }

        $configured = array_merge($rule['roles'] ?? [], $rule['wide_roles'] ?? []);

        foreach ($source === 'cch' ? explode(',', (string) $role) : [(string) $role] as $one) {
            foreach ($configured as $name) {
                if ($one !== '' && mb_strtolower(trim($one)) === mb_strtolower(trim($name))) {
                    return $name;
                }
            }
        }

        return null;
    }

    /** CareCloud: one sign-up per practice, and everyone turned away gets the "already signed up" notice. */
    public function onlyOnePerPractice(string $source): bool
    {
        return (bool) config("signup.{$source}.one_per_practice", false);
    }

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
        $allowed = array_map(fn ($r) => mb_strtolower(trim($r)), $allowed);

        // CareCloud can send several roles at once (joined with commas): any one of them may qualify.
        $roles = $source === 'cch' ? explode(',', (string) $role) : [(string) $role];

        foreach ($roles as $one) {
            $one = mb_strtolower(trim($one));

            if ($one !== '' && in_array($one, $allowed, true)) {
                return true;
            }
        }

        return false;
    }
}
