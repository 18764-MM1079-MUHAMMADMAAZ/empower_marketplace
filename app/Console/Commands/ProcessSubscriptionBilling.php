<?php

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\ClientTrialEndingReminderMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\User;
use App\Notifications\ClientNotification;
use App\Services\TrialBillingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/**
 * Daily pass over every free-trial and converted-subscription order: sends the trial-ending
 * reminder, auto-cancels trials no one responded to, and drives automatic annual renewals
 * (including the retry/cancellation policy for failed renewal charges) — see plan.md's
 * 2026-09-19 update for the reasoning behind the retry spacing below.
 */
#[Signature('subscriptions:process-billing')]
#[Description('Sends trial-ending reminders, cancels lapsed trials, and processes automatic subscription renewals')]
class ProcessSubscriptionBilling extends Command
{
    /** Renewal attempts happen this many days after next_bill_date: on the due date itself, then
     *  +3 days, then +7 days — matching TrialBillingService::MAX_RENEWAL_ATTEMPTS (3). */
    private const RETRY_OFFSETS_DAYS = [0, 3, 7];

    public function __construct(private TrialBillingService $billing)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $reminders = $this->sendTrialEndingReminders();
        $cancelled = $this->cancelLapsedTrials();
        $ended = $this->endCancelledSubscriptions();
        $this->olderCardsCanBeCharged = $this->checkOlderCardSettings();
        $renewals = $this->processRenewals();

        $this->components->info(
            "Sent {$reminders} trial reminder(s), cancelled {$cancelled} lapsed trial(s), ended {$ended} cancelled subscription(s), processed {$renewals} renewal attempt(s)."
        );

        return self::SUCCESS;
    }

    /** False when the settings for cards saved with the older payment API are missing. */
    private bool $olderCardsCanBeCharged = true;

    /**
     * Subscriptions saved before CloverPayAPI renew through the older Empower Payment API. If its
     * settings are missing every such renewal would look like a declined card, and three of those
     * cancel a paying subscription. So those renewals are left untouched and the admins are told.
     */
    private function checkOlderCardSettings(): bool
    {
        $settings = config('services.empower_payment_api');

        if (filled($settings['base_url'] ?? null) && filled($settings['charge_username'] ?? null) && filled($settings['charge_password'] ?? null)) {
            return true;
        }

        $waiting = Order::query()->whereNull('clover_customer_id')->whereNotNull('clover_card_token')
            ->where('status', '!=', OrderStatus::Cancelled)->whereNotNull('next_bill_date')->whereDate('next_bill_date', '<=', now())->count();

        if ($waiting > 0) {
            $message = "{$waiting} subscription renewal(s) use a card saved with the older payment API, and its settings (EMPOWER_PAYMENT_API_BASE_URL and the charge username and password) are missing on this server. They were not charged and not marked as failed. Add the settings, or ask the clients to update their card.";

            Log::critical('Older saved cards cannot be charged: payment API settings missing', ['renewals_waiting' => $waiting]);
            $this->components->error($message);

            try {
                ActivityLog::record('billing.older_card_settings_missing', $message);
                Notification::send(User::where('role', UserRole::Admin)->where('is_active', true)->get(), new ClientNotification('Renewals not charged', $message, route('admin.payment-logs')));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return false;
    }

    private function sendTrialEndingReminders(): int
    {
        $reminderDays = (int) config('services.empower_payment_api.trial_reminder_days_before', 3);
        $count = 0;

        Order::query()
            ->where('payment_status', PaymentStatus::Trialing)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNull('trial_reminder_sent_at')
            ->whereNotNull('trial_ends_at')
            ->whereBetween('trial_ends_at', [now(), now()->addDays($reminderDays)])
            ->chunkById(50, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    try {
                        Mail::to($order->user->email)->queue(new ClientTrialEndingReminderMail($order));
                        $order->update(['trial_reminder_sent_at' => now()]);
                        $count++;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    private function cancelLapsedTrials(): int
    {
        $count = 0;

        Order::query()
            ->where('payment_status', PaymentStatus::Trialing)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', now())
            ->chunkById(50, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    try {
                        $this->billing->cancel($order, 'trial_expired');
                        $count++;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    /** Subscriptions the client cancelled from My Account end on their cancels_at date (the end
     *  of the paid term) instead of renewing. */
    private function endCancelledSubscriptions(): int
    {
        $count = 0;

        Order::query()
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNotNull('cancels_at')
            ->where('cancels_at', '<=', now())
            ->chunkById(50, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    try {
                        $this->billing->cancel($order, 'term_ended');
                        $count++;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    private function processRenewals(): int
    {
        $count = 0;

        Order::query()
            ->whereIn('payment_status', [PaymentStatus::Paid, PaymentStatus::PastDue])
            ->where('status', '!=', OrderStatus::Cancelled)
            // Never renew a subscription the client has cancelled, whatever its end date.
            ->whereNull('cancels_at')
            // Nor for a practice whose account Empower set to inactive.
            ->whereDoesntHave('user.practice.account', fn ($account) => $account->where('status', AccountStatus::Inactive))
            // Nor while an unanswered charge is waiting to be checked (subscriptions:release-hold).
            ->whereNull('renewal_hold_at')
            // Nor a card saved with the older payment API while that API's settings are missing.
            ->when(! $this->olderCardsCanBeCharged, fn ($orders) => $orders->whereNotNull('clover_customer_id'))
            ->whereNotNull('next_bill_date')
            ->whereDate('next_bill_date', '<=', now())
            ->where('renewal_attempts', '<', count(self::RETRY_OFFSETS_DAYS))
            ->chunkById(50, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    $offsetDays = self::RETRY_OFFSETS_DAYS[$order->renewal_attempts] ?? null;

                    if ($offsetDays === null || now()->lt($order->next_bill_date->copy()->addDays($offsetDays))) {
                        continue;
                    }

                    try {
                        $this->billing->renew($order);
                        $count++;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }
}
