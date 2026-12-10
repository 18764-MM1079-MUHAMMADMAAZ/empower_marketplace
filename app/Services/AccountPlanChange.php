<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\PaymentStatus;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * An admin changing an account's plan from the Account page: package, billing period and billable
 * providers on the account's live order. It never charges the card. "Now" changes the order at once and
 * the new price applies from the next renewal; "next billed date" is stored on the order and put into
 * effect by TrialBillingService::applyScheduledChanges, just before that renewal (or by the daily
 * plans:apply-scheduled job for orders that are not renewed by card).
 */
class AccountPlanChange
{
    public function __construct(private PlanChangeRequests $requests) {}

    /** @return 'now'|'next' when it takes effect */
    public function apply(Account $account, Order $order, Package $package, BillingCycle $cycle, int $providers, string $when, string $reason, ?string $note, User $by, ?PlanChangeRequest $request = null): string
    {
        if (! $package->is_active) {
            throw ValidationException::withMessages(['pkg' => 'Pick an active package.']);
        }
        if ($providers < 1 || $providers > 999) {
            throw ValidationException::withMessages(['providers' => 'Use a whole number from 1 to 999.']);
        }
        if (! in_array($reason, PlanChangeRequest::REASONS, true)) {
            throw ValidationException::withMessages(['reason' => 'Choose a reason.']);
        }
        if ($reason === 'Other' && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Add a note when the reason is Other.']);
        }
        if ($package->priceForCycle($cycle) === null) {
            throw ValidationException::withMessages(['cycle' => "{$package->name} has no {$cycle->label()} price."]);
        }

        $when = $when === 'next' ? 'next' : 'now';
        if ($when === 'next' && ! $order->next_bill_date) {
            throw ValidationException::withMessages(['when' => 'This order has no next billed date, so the change can only take effect now.']);
        }

        $practices = $account->practices()->get();
        $nowProviders = (int) $practices->max('billable_providers_count');
        $currentCycle = $order->billing_cycle ?? BillingCycle::Annual;

        if ($package->id === $order->package_id && $cycle === $currentCycle && $providers === $nowProviders && ! $order->scheduled_package_id && ! $order->scheduled_billing_cycle && $practices->every(fn ($p) => $p->scheduled_billable_providers === null)) {
            throw ValidationException::withMessages(['pkg' => 'Nothing to change: pick a different package, billing period or provider count.']);
        }

        $from = ($order->package?->name ?? 'No plan').', '.$currentCycle->label().', '.$nowProviders.' '.($nowProviders === 1 ? 'provider' : 'providers');
        $to = $package->name.', '.$cycle->label().', '.$providers.' '.($providers === 1 ? 'provider' : 'providers');
        $tail = ". Reason: {$reason}".(filled($note) ? ' ('.trim($note).')' : '').'.';

        DB::transaction(function () use ($account, $order, $package, $cycle, $providers, $when, $practices, $currentCycle, $nowProviders, $from, $to, $tail, $by) {
            if ($when === 'now') {
                $updates = ['package_id' => $package->id, 'billing_cycle' => $cycle, 'scheduled_package_id' => null, 'scheduled_billing_cycle' => null];
                if ($order->payment_status === PaymentStatus::Trialing) {
                    $updates['original_price'] = $package->priceForCycle($cycle) * $providers;
                    $updates['discount_amount'] = $package->priceForCycle($cycle) * $providers;
                }
                $order->update($updates);
                $practices->each(fn ($p) => $p->update(['billable_providers_count' => $providers, 'scheduled_billable_providers' => null]));

                ActivityLog::record('account.plan_changed', "Plan changed now: {$from} → {$to}. Nothing was charged; the new price applies from the next renewal{$tail}", user: $by, order: $order, subject: $account, metadata: ['account_id' => $account->id, 'to_package_id' => $package->id]);
            } else {
                $order->update([
                    'scheduled_package_id' => $package->id === $order->package_id ? null : $package->id,
                    'scheduled_billing_cycle' => $cycle === $currentCycle ? null : $cycle,
                ]);
                $practices->each(fn ($p) => $p->update(['scheduled_billable_providers' => $providers === $nowProviders ? null : $providers]));

                ActivityLog::record('account.plan_scheduled', "Plan change scheduled for {$order->next_bill_date->format('M j, Y')}: {$from} → {$to}{$tail}", user: $by, order: $order, subject: $account, metadata: ['account_id' => $account->id, 'to_package_id' => $package->id]);
            }
        });

        if ($request && $request->isPending()) {
            $this->requests->resolve($request, PlanChangeRequest::DONE, $by);
        }

        return $when;
    }

    public function cancelScheduled(Account $account, Order $order, User $by): void
    {
        $order->update(['scheduled_package_id' => null, 'scheduled_billing_cycle' => null]);
        $account->practices()->get()->each(fn ($p) => $p->update(['scheduled_billable_providers' => null]));

        ActivityLog::record('account.plan_schedule_cancelled', 'The scheduled plan change was cancelled.', user: $by, order: $order, subject: $account, metadata: ['account_id' => $account->id]);
    }

    /** Whether the order has a package, billing period or provider change waiting for its next billed date. */
    public function hasScheduled(Order $order, ?int $scheduledProviders = null): bool
    {
        return $order->scheduled_package_id !== null || $order->scheduled_billing_cycle !== null || $scheduledProviders !== null;
    }

    /** The package part of the scheduled changes, put into effect (the daily job and the renewal both call this). */
    public function applyScheduledPackage(Order $order): void
    {
        if (! $order->scheduled_package_id) {
            return;
        }

        $from = $order->package?->name ?? 'No plan';
        $to = $order->scheduledPackage;
        $order->update(['package_id' => $order->scheduled_package_id, 'scheduled_package_id' => null]);

        ActivityLog::record('plan.package_changed', "Package changed from {$from} to ".($to?->name ?? 'the scheduled package').' at the next billed date.', user: $order->user, order: $order);
    }

    /** Orders whose next billed date has come and that still hold a scheduled package, billing period or provider change. */
    public function applyDue(TrialBillingService $billing): int
    {
        $count = 0;

        Order::query()->whereNotNull('next_bill_date')->where('next_bill_date', '<=', now())
            ->where(fn ($q) => $q->whereNotNull('scheduled_package_id')->orWhereNotNull('scheduled_billing_cycle')
                ->orWhereHas('user.practice', fn ($p) => $p->whereNotNull('scheduled_billable_providers')))
            ->each(function (Order $order) use ($billing, &$count) {
                $billing->applyScheduledChanges($order);
                $count++;
            });

        return $count;
    }
}
