<?php

namespace App\Console\Commands;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\SignupReminderStage;
use App\Enums\UserRole;
use App\Mail\SignupReminderMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\SignupReminder;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * Emails clients who stalled part-way through signing up, up to three times per stage
 * (config/reminders.php):
 *
 * - Checkout: has an account (or signed in with talkEHR / CareCloud) but never bought a package.
 *   Measured from when the account was created.
 * - Intake: bought a package but hasn't submitted the practice intake, so no manuals can be built
 *   yet. Measured from when the order was paid.
 *
 * Admins, deactivated and dummy accounts, and anyone who unsubscribed are skipped. Each send is
 * recorded in signup_reminders (and the activity log), so running this twice never repeats one.
 */
#[Signature('reminders:send-signup {--dry-run : List who would be emailed without sending anything}')]
#[Description('Sends "finish signing up" reminder emails to clients who stalled at checkout or intake')]
class SendSignupReminders extends Command
{
    public function handle(): int
    {
        if (! config('reminders.signup.enabled')) {
            $this->components->info('Signup reminders are switched off (SIGNUP_REMINDERS_ENABLED).');

            return self::SUCCESS;
        }

        $sent = 0;

        User::query()
            ->where('role', UserRole::Client)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('user_type')->orWhere('user_type', '!=', 'dummy'))
            ->with(['practice', 'orders.intakeSubmission', 'orders.package'])
            ->chunkById(200, function ($users) use (&$sent) {
                foreach ($users as $user) {
                    if ($user->wantsSignupReminders() && $this->remind($user)) {
                        $sent++;
                    }
                }
            });

        $this->components->info(($this->option('dry-run') ? 'Would send' : 'Sent')." {$sent} signup reminder(s).");

        return self::SUCCESS;
    }

    /** Sends this user's next due reminder, if any. At most one per user per run. */
    private function remind(User $user): bool
    {
        $live = $user->orders->filter(fn (Order $order) => in_array($order->payment_status, Order::PAID_STATUSES, true)
            && $order->status !== OrderStatus::Cancelled
            && $order->cancelled_at === null);

        if ($live->isEmpty()) {
            // Before the public launch only talkEHR / CareCloud clients can buy, so a checkout
            // reminder would only land everyone else on "Sign up for updates".
            if ($this->purchasesGatedFor($user)) {
                return false;
            }

            return $this->sendIfDue($user, SignupReminderStage::Checkout, null, $user->created_at);
        }

        $unfinished = $live
            ->filter(fn (Order $order) => $order->intakeSubmission === null || $order->intakeSubmission->status === IntakeSubmissionStatus::Draft)
            ->sortBy(fn (Order $order) => $order->paid_at ?? $order->created_at)
            ->first();

        return $unfinished !== null
            && $this->sendIfDue($user, SignupReminderStage::Intake, $unfinished, $unfinished->paid_at ?? $unfinished->created_at);
    }

    private function sendIfDue(User $user, SignupReminderStage $stage, ?Order $order, ?Carbon $stalledAt): bool
    {
        $days = config('reminders.signup.days');

        if ($stalledAt === null || $stalledAt->lt(now()->subDays((int) config('reminders.signup.max_age_days')))) {
            return false;
        }

        $previous = SignupReminder::where('user_id', $user->id)
            ->where('stage', $stage)
            ->where('order_id', $order?->id)
            ->orderByDesc('reminder_number')
            ->first();

        $number = ($previous?->reminder_number ?? 0) + 1;

        if ($number > count($days)) {
            return false;
        }

        $dueByAge = $stalledAt->copy()->addDays($days[$number - 1])->lte(now());
        // Keep the original spacing even if an earlier reminder went out late.
        $dueBySpacing = $previous === null
            || $previous->sent_at->copy()->addDays($days[$number - 1] - $days[$number - 2])->lte(now());

        if (! $dueByAge || ! $dueBySpacing) {
            return false;
        }

        if ($this->option('dry-run')) {
            $this->line("  {$user->email}: {$stage->label()} reminder {$number}");

            return true;
        }

        try {
            Mail::to($user->email)->queue(new SignupReminderMail($user, $stage, $number, $order));
        } catch (\Throwable $e) {
            report($e);

            return false;
        }

        SignupReminder::create([
            'user_id' => $user->id,
            'order_id' => $order?->id,
            'stage' => $stage,
            'reminder_number' => $number,
            'sent_at' => now(),
        ]);

        ActivityLog::record(
            'reminder.signup_sent',
            "Sent \"{$stage->label()}\" reminder {$number} of ".count($days).'.',
            user: $user,
            order: $order,
        );

        return true;
    }

    private function purchasesGatedFor(User $user): bool
    {
        $launchAt = Setting::read('public_launch_at') ?? config('app.public_launch_at');

        return filled($launchAt) && now()->lt($launchAt)
            && ! in_array($user->practice?->source_system, ['cch', 'talkehr'], true);
    }
}
