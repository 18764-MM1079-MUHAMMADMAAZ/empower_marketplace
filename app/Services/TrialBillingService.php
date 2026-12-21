<?php

namespace App\Services;

use App\Enums\AdminEmail;
use App\Enums\BillingCycle;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Exceptions\EmpowerPaymentApiException;
use App\Mail\AdminPaymentReceivedMail;
use App\Mail\ClientPaymentReceiptMail;
use App\Mail\ClientRenewalFailedMail;
use App\Mail\ClientRenewalReceiptMail;
use App\Mail\ClientSubscriptionCancellationMail;
use App\Mail\ClientTrialCancelledMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\PaymentLog;
use App\Models\User;
use App\Notifications\PaymentReceivedNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Orchestrates free-trial → paid conversion and recurring annual renewals, shared by the portal's
 * client-initiated "Proceed with Payment" action and the daily ProcessSubscriptionBilling command
 * so the charge/update/notify logic never has two copies.
 */
class TrialBillingService
{
    /** Renewal attempts per billing cycle before giving up and cancelling — see plan.md's
     *  2026-09-19 update for the reasoning (0/3/7-day retry spacing, driven by the scheduled
     *  command re-running daily and only acting once this count is reached). */
    private const MAX_RENEWAL_ATTEMPTS = 3;

    public function __construct(private EmpowerPaymentApiClient $client) {}

    /** The client's first paid charge, converting a Trialing order to Paid. */
    public function convertTrialToPaid(Order $order): ChargeResult
    {
        // One charge per order at a time: a double click, or the client and an admin together,
        // must never both reach the card.
        $lock = Cache::lock("order-charge:{$order->id}", 120);

        if (! $lock->get()) {
            return new ChargeResult(success: false, declineMessage: 'A payment for this subscription is already being processed. Please wait a moment.');
        }

        try {
            return $this->convertLockedTrial($order);
        } finally {
            $lock->release();
        }
    }

    private function convertLockedTrial(Order $order): ChargeResult
    {
        // Read again inside the lock: it may have been converted or cancelled a moment ago.
        $order->refresh();

        if ($order->payment_status !== PaymentStatus::Trialing || $order->status === OrderStatus::Cancelled) {
            return new ChargeResult(success: false, declineMessage: 'This free trial is no longer active, so it was not charged.');
        }

        $amount = (float) $order->original_price;
        $result = $this->chargeStoredCard($order, $amount);

        if ($result->outcomeUnknown) {
            $this->recordUnknownOutcome($order, $amount, 'free trial conversion');

            return $result;
        }

        if (! $result->success) {
            PaymentLog::record(
                success: false,
                amount: $amount,
                user: $order->user,
                package: $order->package,
                order: $order,
                transactionId: $result->transactionId,
                message: $result->declineMessage,
            );

            return $result;
        }

        $order->update([
            'payment_status' => PaymentStatus::Paid,
            'payment_reference' => $result->transactionId,
            'amount_paid' => $amount,
            'paid_at' => now(),
            'trial_confirmed_at' => now(),
            'next_bill_date' => $order->billing_cycle === BillingCycle::Monthly ? now()->addMonth() : now()->addYear(),
        ]);

        ActivityLog::record(
            'trial.converted',
            "Free trial converted to a paid subscription for {$order->package->name} (\${$amount}).",
            user: $order->user,
            order: $order,
        );

        PaymentLog::record(
            success: true,
            amount: $amount,
            user: $order->user,
            package: $order->package,
            order: $order,
            transactionId: $result->transactionId,
        );

        $this->sendQuietly(fn () => Mail::to($order->user->email)->queue(new ClientPaymentReceiptMail($order)));
        $this->notifyAdmins($order);

        return $result;
    }

    /**
     * What the next automatic renewal of this order will charge. Also shown on My Account, so it
     * includes changes the client scheduled for the renewal (a lower provider count, or a switch
     * between monthly and annual).
     */
    public function renewalAmount(Order $order): float
    {
        $cycle = $order->scheduled_billing_cycle ?? $order->billing_cycle ?? BillingCycle::Annual;
        // Re-derives from the practice's *current* provider count, not the frozen count at
        // purchase time — a provider count change should take effect at the next renewal, same
        // as a package price change already does below.
        $practice = $order->user->practice;
        $providers = max(1, $practice?->scheduled_billable_providers ?? $practice?->billable_providers_count ?? 1);
        $perProviderPrice = $order->package->priceForCycle($cycle);

        // Falls back to the order's own frozen original_price if the package's price for this
        // cycle has since been unset (e.g. an admin cleared monthly_price after monthly
        // subscribers already exist on it) — a renewal must never silently charge $0. The frozen
        // value already has the provider count baked in from when it was first charged, so it's
        // not multiplied again here.
        return $perProviderPrice !== null ? $perProviderPrice * $providers : (float) $order->original_price;
    }

    /**
     * Puts changes the client scheduled on My Account into effect: a new billing period on this
     * order and a lower provider count on the practice. Runs just before a renewal charge, so the
     * renewal is billed (and next_bill_date advanced) on the new terms.
     */
    public function applyScheduledChanges(Order $order): void
    {
        app(AccountPlanChange::class)->applyScheduledPackage($order);

        if ($order->scheduled_billing_cycle) {
            $from = $order->billing_cycle ?? BillingCycle::Annual;
            $order->update(['billing_cycle' => $order->scheduled_billing_cycle, 'scheduled_billing_cycle' => null]);
            ActivityLog::record('plan.billing_cycle_changed', "Billing changed from {$from->label()} to {$order->billing_cycle->label()} at renewal.", user: $order->user, order: $order);
        }

        $practice = $order->user->practice;

        if ($practice?->scheduled_billable_providers) {
            $from = $practice->billable_providers_count;
            $practice->update(['billable_providers_count' => $practice->scheduled_billable_providers, 'scheduled_billable_providers' => null]);
            ActivityLog::record('plan.providers_changed', "Billable providers changed from {$from} to {$practice->billable_providers_count} at renewal.", user: $order->user, order: $order, subject: $practice);
        }

        [$oldInvoice, $newInvoice] = app(AccountPlanChange::class)->syncPartnerPrice($order, (int) ($practice?->billable_providers_count ?? 1));
        if ($newInvoice !== null && $oldInvoice !== $newInvoice) {
            ActivityLog::record('plan.invoice_amount_changed', 'The invoice amount changed from $'.number_format($oldInvoice, 2).' to $'.number_format($newInvoice, 2).' when the scheduled plan change took effect.', user: $order->user, order: $order, metadata: ['invoice_from' => $oldInvoice, 'invoice_to' => $newInvoice]);
        }
    }

    /**
     * A one-off charge to the order's saved card for a mid-term plan change (adding providers),
     * recorded in the payment log with $description so it reads well in the billing history and
     * on the receipt.
     */
    public function chargeForPlanChange(Order $order, float $amount, string $description): ChargeResult
    {
        $result = $this->chargeStoredCard($order, $amount);

        PaymentLog::record(
            success: $result->success,
            amount: $amount,
            user: $order->user,
            package: $order->package,
            order: $order,
            transactionId: $result->transactionId,
            message: $result->success ? $description : $result->declineMessage,
            billingAddress: $order->billing_address ?? [],
        );

        // No admin "payment received" email here: that email reports the order's own
        // amount_paid, which a plan-change charge doesn't touch. Admins see it in the payment log.
        return $result;
    }

    /** An automatic year-2+ renewal charge. Advances next_bill_date on success; tracks a retry
     *  count and cancels after MAX_RENEWAL_ATTEMPTS consecutive failures on failure. */
    public function renew(Order $order): ChargeResult
    {
        $lock = Cache::lock("order-charge:{$order->id}", 120);

        if (! $lock->get()) {
            return new ChargeResult(success: false, declineMessage: 'A payment for this subscription is already being processed.');
        }

        try {
            return $this->renewLocked($order);
        } finally {
            $lock->release();
        }
    }

    private function renewLocked(Order $order): ChargeResult
    {
        $order->refresh();

        if ($order->renewal_hold_at !== null) {
            return new ChargeResult(success: false, declineMessage: 'This renewal is on hold until an earlier charge has been checked.');
        }

        $this->applyScheduledChanges($order);
        $order->refresh();
        $amount = $this->renewalAmount($order);
        $result = $this->chargeStoredCard($order, $amount);

        // Sent, no answer: the card may have been charged. Not a failed attempt, no "payment failed"
        // email, and no automatic retry until someone has checked it (subscriptions:release-hold).
        if ($result->outcomeUnknown) {
            $order->update(['renewal_hold_at' => now(), 'last_renewal_attempt_at' => now()]);
            $this->recordUnknownOutcome($order, $amount, 'renewal');

            return $result;
        }

        if (! $result->success) {
            $order->update([
                'payment_status' => PaymentStatus::PastDue,
                'renewal_attempts' => $order->renewal_attempts + 1,
                'last_renewal_attempt_at' => now(),
                // The column is 255 characters; a longer processor message must not stop this update.
                'last_renewal_error' => Str::limit((string) $result->declineMessage, 250, '') ?: null,
            ]);

            PaymentLog::record(
                success: false,
                amount: $amount,
                user: $order->user,
                package: $order->package,
                order: $order,
                transactionId: $result->transactionId,
                message: $result->declineMessage,
            );

            if ($order->renewal_attempts >= self::MAX_RENEWAL_ATTEMPTS) {
                $this->cancel($order, 'renewal_failed');
            } else {
                $this->sendQuietly(fn () => Mail::to($order->user->email)->queue(new ClientRenewalFailedMail($order, cancelled: false)));
            }

            return $result;
        }

        // Advanced from the order's own scheduled date, not now() — a late retry never drifts the
        // billing anniversary forward.
        $nextBillDate = ($order->billing_cycle ?? BillingCycle::Annual) === BillingCycle::Monthly
            ? ($order->next_bill_date ?? now())->copy()->addMonth()
            : ($order->next_bill_date ?? now())->copy()->addYear();

        $order->update([
            'payment_status' => PaymentStatus::Paid,
            'payment_reference' => $result->transactionId,
            'amount_paid' => $amount,
            'paid_at' => now(),
            'renewal_attempts' => 0,
            'last_renewal_error' => null,
            'next_bill_date' => $nextBillDate,
        ]);

        ActivityLog::record(
            'order.renewed',
            "Subscription renewed for {$order->package->name} (\${$amount}).",
            user: $order->user,
            order: $order,
        );

        PaymentLog::record(
            success: true,
            amount: $amount,
            user: $order->user,
            package: $order->package,
            order: $order,
            transactionId: $result->transactionId,
        );

        $this->sendQuietly(fn () => Mail::to($order->user->email)->queue(new ClientRenewalReceiptMail($order)));
        $this->notifyAdmins($order);

        return $result;
    }

    private function recordUnknownOutcome(Order $order, float $amount, string $what): void
    {
        PaymentLog::record(
            success: false,
            amount: $amount,
            user: $order->user,
            package: $order->package,
            order: $order,
            message: 'OUTCOME UNKNOWN: the charge was sent but the payment processor did not answer. Check it in Clover.',
        );

        PaymentAlerts::outcomeUnknown($amount, "{$order->user->name} ({$order->user->email})", "{$what}, order #{$order->id}", $order);
    }

    /**
     * After an admin has checked a held renewal in Clover. $charged: the money did move, so the
     * renewal is recorded as paid; otherwise the hold is lifted and the next billing run tries again.
     */
    public function releaseHold(Order $order, bool $charged, ?string $transactionId = null): void
    {
        if (! $charged) {
            $order->update(['renewal_hold_at' => null]);
            ActivityLog::record('order.renewal_hold_released', "Renewal hold lifted for order #{$order->id}: the charge did not go through, so it will be tried again.", user: $order->user, order: $order);

            return;
        }

        $amount = $this->renewalAmount($order);

        $order->update([
            'renewal_hold_at' => null,
            'payment_status' => PaymentStatus::Paid,
            'payment_reference' => $transactionId ?? $order->payment_reference,
            'amount_paid' => $amount,
            'paid_at' => now(),
            'renewal_attempts' => 0,
            'last_renewal_error' => null,
            'next_bill_date' => ($order->billing_cycle ?? BillingCycle::Annual) === BillingCycle::Monthly
                ? ($order->next_bill_date ?? now())->copy()->addMonth()
                : ($order->next_bill_date ?? now())->copy()->addYear(),
        ]);

        ActivityLog::record('order.renewed', "Subscription renewed for {$order->package->name} (\${$amount}), confirmed by hand after the processor did not answer.", user: $order->user, order: $order);
        PaymentLog::record(success: true, amount: $amount, user: $order->user, package: $order->package, order: $order, transactionId: $transactionId, message: 'Confirmed by hand after an unanswered charge.');
    }

    /** @param  'client_requested'|'trial_expired'|'renewal_failed'|'term_ended'  $reason */
    public function cancel(Order $order, string $reason): void
    {
        $order->update([
            'status' => OrderStatus::Cancelled,
            'cancelled_at' => now(),
            'cancels_at' => null,
            'scheduled_billing_cycle' => null,
        ]);

        ActivityLog::record(
            'trial.cancelled',
            "Subscription cancelled ({$reason}) for {$order->package->name}.",
            user: $order->user,
            order: $order,
        );

        if ($reason === 'term_ended') {
            $this->sendQuietly(fn () => Mail::to($order->user->email)->queue(new ClientSubscriptionCancellationMail($order, ended: true)));

            return;
        }

        if ($reason === 'renewal_failed') {
            $this->sendQuietly(fn () => Mail::to($order->user->email)->queue(new ClientRenewalFailedMail($order, cancelled: true)));

            return;
        }

        $this->sendQuietly(fn () => Mail::to($order->user->email)->queue(new ClientTrialCancelledMail($order, $reason)));
    }

    /**
     * The CVV-discipline chokepoint: the only place the recovered raw card number and CVV briefly
     * exist. They're read once to build the charge request and go out of scope the moment this
     * method returns — never logged, never assigned to $order, never persisted.
     */
    private function chargeStoredCard(Order $order, float $amount): ChargeResult
    {
        if (! $order->hasSavedCard()) {
            return new ChargeResult(success: false, declineMessage: 'No payment method is on file for this subscription.');
        }

        if ($this->cardIsExpired($order)) {
            return new ChargeResult(success: false, declineMessage: 'The card on file has expired. Please update your payment details.');
        }

        $billingAddress = $order->billing_address ?? [];

        // Saved at Clover (CloverPayAPI): charged by customer id, no card data involved at all.
        if (filled($order->clover_customer_id)) {
            return app(CloverPayApiClient::class)->chargeSavedCard(
                [
                    'name' => $billingAddress['name'] ?? $order->card_holder_name ?? $order->user->name,
                    'address1' => $billingAddress['address1'] ?? '',
                    'city' => $billingAddress['city'] ?? '',
                    'state' => $billingAddress['state'] ?? '',
                    'zip' => $billingAddress['zip'] ?? '',
                ],
                $order->package->name,
                $amount,
                $order->clover_customer_id,
            );
        }

        // Older subscriptions, saved with the Empower Payment API before CloverPayAPI.
        try {
            $card = $this->client->detokenize($order->clover_card_token);
        } catch (EmpowerPaymentApiException $e) {
            report($e);

            return new ChargeResult(success: false, declineMessage: 'Could not retrieve the saved card. Please try again or update your payment details.');
        }

        $result = $this->client->charge([
            'name' => $billingAddress['name'] ?? $order->user->name,
            'address1' => $billingAddress['address1'] ?? '',
            'city' => $billingAddress['city'] ?? '',
            'state' => $billingAddress['state'] ?? '',
            'zip' => $billingAddress['zip'] ?? '',
            'product_Name' => $order->package->name,
            'amount' => $amount,
            'cardNumber' => $card['cardNumber'],
            'expMonth' => $order->card_expiry_month,
            'expYear' => $order->card_expiry_year,
            'cvv' => $card['cvv'],
        ]);

        unset($card);

        return $result;
    }

    private function cardIsExpired(Order $order): bool
    {
        if (! $order->card_expiry_month || ! $order->card_expiry_year) {
            return true;
        }

        $currentYear = (int) now()->format('Y');
        $currentMonth = (int) now()->format('n');

        return $order->card_expiry_year < $currentYear
            || ($order->card_expiry_year === $currentYear && $order->card_expiry_month < $currentMonth);
    }

    private function notifyAdmins(Order $order): void
    {
        $admins = User::where('role', UserRole::Admin)->get();

        $admins->filter(fn (User $admin) => $admin->wantsEmail(AdminEmail::Payments))->each(
            fn (User $admin) => $this->sendQuietly(fn () => Mail::to($admin->email)->queue(new AdminPaymentReceivedMail($order)))
        );

        $this->sendQuietly(fn () => Notification::send($admins, new PaymentReceivedNotification($order)));
    }

    private function sendQuietly(\Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
