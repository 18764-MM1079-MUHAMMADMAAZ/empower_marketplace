<?php

// withoutOverlapping(120): a run that is killed frees its lock after 2 hours, not the default 24,
// so the next day's run is never skipped.

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Overlap locks live in the durable cache store, so a deploy that clears the cache does not free them.
Schedule::useCache(config('cache.durable'));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('plans:apply-scheduled')
    ->dailyAt('05:30')
    ->withoutOverlapping(120)
    ->onOneServer();

Schedule::command('subscriptions:process-billing')
    ->dailyAt('06:00')
    ->withoutOverlapping(120)
    ->onOneServer();

Schedule::command('reports:finance-daily')
    ->dailyAt('07:00')
    ->withoutOverlapping(120)
    ->onOneServer();

Schedule::command('reminders:send-signup')
    ->dailyAt('10:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// LMS practice onboarding (v6 BR-17): admin invite day 7 reminder and day 14 escalation.
Schedule::command('lms:follow-up-admin-invites')
    ->dailyAt('09:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// LMS practice onboarding (v6 BR-12): suspend or reactivate anything an event missed.
Schedule::command('lms:check-access')
    // 03:30, not 02:30: that hour does not exist on the night the clocks go forward.
    ->dailyAt('03:30')
    ->withoutOverlapping(120)
    ->onOneServer();

// Accounts & Users: reminders to practices whose intake is stalled (off unless INTAKE_REMINDERS_ENABLED=true).
Schedule::command('intake:send-reminders')
    ->dailyAt('09:30')
    ->withoutOverlapping(120)
    ->onOneServer();

// Submissions still waiting for review after the 5 business days promised to the client: tell the admins once.
Schedule::command('submissions:flag-overdue')
    ->dailyAt('08:00')
    ->withoutOverlapping(120)
    ->onOneServer();

// Background jobs: mark work a dead job left unfinished as failed, and tell the admins about failed jobs.
Schedule::command('queue:watch-health')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->onOneServer();

// Failed jobs older than 30 days (they can hold personal details) are removed.
Schedule::command('queue:prune-failed --hours=720')
    ->dailyAt('04:00')
    ->onOneServer();
