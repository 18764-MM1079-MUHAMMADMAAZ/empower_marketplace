<?php

namespace App\Console\Commands;

use App\Services\IntakeReminderSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('intake:send-reminders {--force : Send even though INTAKE_REMINDERS_ENABLED is off}')]
#[Description('Email the practices whose intake reminder is due today (Accounts & Users > Intake Reminders)')]
class SendIntakeReminders extends Command
{
    public function handle(IntakeReminderSender $sender): int
    {
        if (! config('intake.reminders_enabled') && ! $this->option('force')) {
            $this->components->info('Intake reminders are switched off (INTAKE_REMINDERS_ENABLED). Nothing sent.');

            return self::SUCCESS;
        }

        $result = $sender->sendDue();
        $this->components->info("Sent {$result['emails']} reminder emails to {$result['accounts']} accounts.");

        return self::SUCCESS;
    }
}
