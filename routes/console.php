<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('plans:apply-scheduled')
    ->dailyAt('05:30')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('subscriptions:process-billing')
    ->dailyAt('06:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('reports:finance-daily')
    ->dailyAt('07:00')
    ->withoutOverlapping()
    ->onOneServer();

Schedule::command('reminders:send-signup')
    ->dailyAt('10:00')
    ->withoutOverlapping()
    ->onOneServer();

// LMS practice onboarding (v6 BR-17): admin invite day 7 reminder and day 14 escalation.
Schedule::command('lms:follow-up-admin-invites')
    ->dailyAt('09:00')
    ->withoutOverlapping()
    ->onOneServer();

// LMS practice onboarding (v6 BR-12): suspend or reactivate anything an event missed.
Schedule::command('lms:check-access')
    ->dailyAt('02:30')
    ->withoutOverlapping()
    ->onOneServer();

// Accounts & Users: reminders to practices whose intake is stalled (off unless INTAKE_REMINDERS_ENABLED=true).
Schedule::command('intake:send-reminders')
    ->dailyAt('09:30')
    ->withoutOverlapping()
    ->onOneServer();

// Submissions still waiting for review after the 5 business days promised to the client: tell the admins once.
Schedule::command('submissions:flag-overdue')
    ->dailyAt('08:00')
    ->withoutOverlapping()
    ->onOneServer();
