<?php

// Emails nudging clients who stalled part-way through signing up (reminders:send-signup, daily).
return [
    'signup' => [
        'enabled' => env('SIGNUP_REMINDERS_ENABLED', true),

        // Days after the client stalled for the 1st, 2nd and 3rd reminder. Each one also waits
        // at least the gap since the previous send, so nobody gets two on consecutive days.
        'days' => [2, 7, 14],

        // Clients who stalled longer ago than this are left alone, so switching reminders on
        // doesn't email every long-abandoned account at once.
        'max_age_days' => 45,
    ],
];
