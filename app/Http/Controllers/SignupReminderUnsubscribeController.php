<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

/**
 * The "Unsubscribe" link in the "finish signing up" reminder emails. A signed URL, so it works
 * without logging in and can't be forged for someone else's account. Only stops these reminders,
 * never order or document emails.
 */
class SignupReminderUnsubscribeController extends Controller
{
    public function __invoke(User $user): RedirectResponse
    {
        if ($user->wantsSignupReminders()) {
            $user->notification_preferences = [...($user->notification_preferences ?? []), User::SIGNUP_REMINDERS_PREFERENCE => false];
            $user->save();

            ActivityLog::record('reminder.signup_unsubscribed', 'Unsubscribed from "finish signing up" reminder emails.', user: $user);
        }

        return redirect()->route('home')
            ->with('toast', "You won't get any more sign-up reminder emails.")
            ->with('toast_type', 'success');
    }
}
