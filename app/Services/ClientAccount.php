<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\GeneratedDocument;
use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Read model behind the My Account page (resources/views/account). Each section component builds
 * one of these for the signed-in client, so they all agree on which subscription is "the" plan.
 */
class ClientAccount
{
    private ?Collection $orders = null;

    public function __construct(public readonly User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    /** Every order, newest first, with what the account sections read from it. */
    public function orders(): Collection
    {
        return $this->orders ??= $this->user->orders()
            ->with(['package', 'intakeSubmission.reviewerQuestions', 'intakeSubmission.intakeUploads', 'generatedDocuments.oshaLocation', 'generatedDocuments.intakeUpload'])
            ->latest('id')
            ->get();
    }

    /** Paid (or trialing / partner-billed) orders that haven't been cancelled. */
    public function activeOrders(): Collection
    {
        return $this->orders()
            ->filter(fn (Order $order) => $order->isPaid() && $order->status !== OrderStatus::Cancelled)
            ->values();
    }

    /** The subscription the overview talks about: the newest active one, else the newest order. */
    public function primaryOrder(): ?Order
    {
        return $this->activeOrders()->first() ?? $this->orders()->first();
    }

    /** Billed through talkEHR / CareCloud rather than a card on file with us. */
    public function isPartnerBilled(?Order $order = null): bool
    {
        if ($order?->payment_status === PaymentStatus::ExternallyBilled) {
            return true;
        }

        return in_array($this->user->practice?->source_system, ['cch', 'talkehr'], true);
    }

    /**
     * 'partner' | 'trial' | 'past_due' | 'cancelled' | 'ending' | 'unpaid' | 'active'
     * ('ending': cancelled by the client, still active until cancels_at)
     */
    public function billingState(Order $order): string
    {
        return match (true) {
            $order->status === OrderStatus::Cancelled => 'cancelled',
            $order->cancels_at !== null => 'ending',
            $this->isPartnerBilled($order) => 'partner',
            $order->payment_status === PaymentStatus::Trialing => 'trial',
            $order->payment_status === PaymentStatus::PastDue => 'past_due',
            ! $order->isPaid() => 'unpaid',
            default => 'active',
        };
    }

    /**
     * Partner-billed users: the partner sends no billing date, so this counts forward from the day
     * the plan started in whole billing cycles. shortcut: an estimate (the partner bills on its own
     * day), replace it when the partner's login response carries a real date.
     */
    public function estimatedPartnerBillDate(Order $order): Carbon
    {
        $start = ($order->paid_at ?? $order->created_at)->copy()->startOfDay();
        $unit = $order->billing_cycle === BillingCycle::Monthly ? 'addMonthsNoOverflow' : 'addYearsNoOverflow';

        // Counted from the start each time, so Jan 31 -> Feb 28 -> Mar 31 doesn't drift.
        for ($i = 1, $date = $start->copy()->{$unit}(1); $date->lte(today()); $date = $start->copy()->{$unit}(++$i));

        return $date;
    }

    /** Documents across every order, in a stable order for the documents table. */
    public function documents(): Collection
    {
        return $this->orders()
            ->flatMap(fn (Order $order) => $order->generatedDocuments->each->setRelation('order', $order))
            ->sortBy(fn (GeneratedDocument $doc) => [$doc->order_id, $doc->document_type->label(), $doc->id])
            ->values();
    }
}
