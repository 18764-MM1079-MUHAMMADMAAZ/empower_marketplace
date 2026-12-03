<?php

namespace App\Http\Controllers;

use App\Models\LmsPractice;
use App\Services\LmsApprovals;
use App\Services\LmsOnboarding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The link in the admin invite (v6 C4 → C2): signed in through Marketplace, the admin on record
 * becomes practice admin with no approval and lands on the practice team page (C1).
 */
class LmsAdminInviteController extends Controller
{
    /** The invite link, resumed by the login form once they've signed in. */
    public const SESSION_KEY = 'lms_invite_url';

    public function __invoke(Request $request, LmsPractice $lmsPractice, LmsOnboarding $onboarding, LmsApprovals $approvals): RedirectResponse
    {
        $user = $request->user();

        if ($user === null) {
            session([self::SESSION_KEY => $request->fullUrl(), self::SESSION_KEY.'_at' => now()->timestamp]);

            // Partner practices sign in with their talkEHR / CareCloud login.
            return redirect()->route('login', array_filter(['sso' => match ($lmsPractice->source) {
                LmsPractice::SOURCE_TALKEHR => 'talkehr',
                LmsPractice::SOURCE_CARECLOUD => 'carecloud',
                default => null,
            }]));
        }

        if (! $user->hasLmsAccess() || ! $onboarding->practiceFor($user)?->is($lmsPractice)) {
            // Signed in to a different practice, or one without the LMS: the normal way in.
            return redirect()->route('lms.launch');
        }

        $membership = $onboarding->membershipFor($user, $lmsPractice);

        if ($membership?->joined_at === null) {
            // The role screen pre-selects Admin for them, with no approval (BR-16).
            session(['lms_setup_return_url' => route('lms.team')]);

            return redirect()->route('lms.setup');
        }

        if ($membership->isPracticeAdmin()) {
            return redirect()->route('lms.team');
        }

        try {
            if ($approvals->claimAdmin($user, $membership)) {
                return redirect()->route('lms.team')->with('status', "You're now the practice admin of {$lmsPractice->name}.");
            }
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('lms.team')->with('error', 'The Empower LMS didn\'t answer just now. Please open the link in your invite again in a few minutes.');
        }

        return redirect()->route('lms.launch');
    }
}
