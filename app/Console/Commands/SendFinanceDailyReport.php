<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Mail\FinanceDailyReportMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Services\FinanceOrderForms;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Daily digest for Finance of every new subscription and cancellation from the previous day
 * (sso.md §10 / the SSO requirements doc §5). Reports every order, not just CareCloud/talkEHR
 * add-on ones — that distinction doesn't exist in the data yet (practices.source_system is always
 * null until the SSO work in sso.md §1-3/§6-9 lands); once it does, narrowing this to add-on-only
 * is a one-line `->whereNotNull('source_system')` addition.
 */
#[Signature('reports:finance-daily {--date= : Report this date (Y-m-d) instead of yesterday, for backfills/testing}')]
#[Description('Emails Finance a daily CSV of new subscriptions and cancellations')]
class SendFinanceDailyReport extends Command
{
    /** The activity log entry that marks a day as reported (or checked and found empty). */
    private const REPORTED = 'finance.daily_report';

    /** How far back a run looks for days an earlier run missed. */
    private const CATCH_UP_DAYS = 14;

    public function handle(): int
    {
        if ($this->option('date')) {
            return $this->report(Carbon::parse($this->option('date')));
        }

        // Yesterday, plus any day since the last report that was missed (server or cron down at
        // 07:00). Each day is its own report and is marked in the activity log once handled.
        $yesterday = now()->subDay()->startOfDay();
        $last = ActivityLog::where('event_type', self::REPORTED)->latest('id')->first()?->metadata['date'] ?? null;
        $from = $last ? Carbon::parse($last)->addDay()->startOfDay() : $yesterday->copy();
        $from = $from->max($yesterday->copy()->subDays(self::CATCH_UP_DAYS - 1));

        for ($date = $from; $date->lte($yesterday); $date = $date->copy()->addDay()) {
            $this->report($date->copy());
            ActivityLog::record(self::REPORTED, "Finance daily report handled for {$date->toDateString()}.", metadata: ['date' => $date->toDateString()]);
        }

        return self::SUCCESS;
    }

    private function report(Carbon $date): int
    {
        $rows = $this->newSubscriptionRows($date)->concat($this->reversalRows($date));

        if ($rows->isEmpty()) {
            $this->components->info("No new subscriptions or cancellations on {$date->toDateString()} — skipping the report.");

            return self::SUCCESS;
        }

        $finance = app(FinanceOrderForms::class);
        $recipients = $finance->recipients();
        $copies = $finance->copies();
        $orderFormOrderIds = $rows->where('Status', 'New')->pluck('Order ID')->all();

        Mail::to($recipients->all())->cc($copies->all())->queue(new FinanceDailyReportMail($date, $rows, $orderFormOrderIds));

        $this->components->info("Sent the {$date->toDateString()} Finance report ({$rows->count()} row(s), ".count($orderFormOrderIds)." order form(s)) to {$recipients->implode(', ')}".($copies->isNotEmpty() ? " (cc {$copies->implode(', ')})" : '').'.');

        return self::SUCCESS;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function newSubscriptionRows(Carbon $date): Collection
    {
        return Order::with(['user', 'package', 'user.practice'])
            ->whereDate('created_at', $date)
            ->get()
            ->map(fn (Order $order) => $this->toRow($order, 'New', $order->created_at));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function reversalRows(Carbon $date): Collection
    {
        return Order::with(['user', 'package', 'user.practice'])
            ->where('status', OrderStatus::Cancelled)
            ->whereDate('cancelled_at', $date)
            // A same-day subscribe-then-cancel already appears once above as "New" — the doc's
            // report is about yesterday's net activity, not double-counting a single order.
            ->whereDate('created_at', '!=', $date)
            ->get()
            ->map(fn (Order $order) => $this->toRow($order, 'Reversed', $order->cancelled_at));
    }

    /** @return array<string, mixed> */
    private function toRow(Order $order, string $status, ?Carbon $eventDate): array
    {
        $practice = $order->user?->practice;

        return [
            'Order ID' => $order->id,
            'Order Date' => $eventDate?->toDateTimeString(),
            'Status' => $status,
            'Source System' => match ($practice?->source_system) {
                'cch' => 'CareCloud',
                'talkehr' => 'talkEHR',
                default => 'Direct',
            },
            'Practice ID' => $practice?->id,
            'Subscription/Account ID' => $practice?->subscription_account_id,
            'Practice Name' => $practice?->name,
            'Practice Address' => $practice?->address,
            'Plan' => $order->package?->name,
            'Price' => $order->original_price !== null ? number_format((float) $order->original_price, 2, '.', '') : null,
            'Term' => $order->billing_cycle?->period(),
            'Start Date' => $order->paid_at?->toDateString(),
            'Preferred Billing Option' => $practice?->preferred_billing_option
                ?? ($order->hasSavedCard() ? 'Card on file' : null),
            'Subscribed By Name' => $order->user?->name,
            'Subscribed By Email' => $order->user?->email,
        ];
    }
}
