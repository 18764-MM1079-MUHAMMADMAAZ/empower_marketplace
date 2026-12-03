<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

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
