<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Mail\ClientLmsAccessMail;
use App\Models\ActivityLog;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * An admin approving a client's package change (an upgrade or a downgrade). The client never goes through
 * checkout or the practice intake again: the new package becomes a new order that carries over the
 * client's billing details, intake answers, uploads and wizard progress, and the order it replaces is
 * closed. Nothing is charged here; the new price applies from the next billed date, as with the other
 * plan changes an admin makes.
 */
class PackageChangeOrders
{
    public function __construct(private PlanChangeRequests $requests, private FinanceOrderForms $finance) {}

    /** The newest live order of the account, which sets its plan and billing. */
    public function currentOrder(PlanChangeRequest $request): ?Order
    {
        return $this->liveOrders($request)->first();
    }

    /** Every live order of the account, newest first. A package change replaces all of them. @return \Illuminate\Database\Eloquent\Collection<int, Order> */
    private function liveOrders(PlanChangeRequest $request)
    {
        return $request->account->orders()
            ->whereIn('payment_status', Order::PAID_STATUSES)
            ->where('status', '!=', OrderStatus::Cancelled)->whereNull('cancelled_at')
            ->with(['package', 'user.practice', 'intakeSubmission.intakeUploads', 'intakeSubmission.intakeAnswers'])
            ->latest('orders.id')->get();
    }

    public function approve(PlanChangeRequest $request, User $admin): Order
    {
        // Two admins (or a double click) approving the same request must make one order, not two.
        $lock = Cache::lock("plan-change-request:{$request->id}", 120);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['pkg' => 'This request is being handled right now. Please refresh in a moment.']);
        }

        try {
            return $this->approveLocked($request->refresh(), $admin);
        } finally {
            $lock->release();
        }
    }

    /** Whether the request can still become an order: an admin is told at once, not on the start date. */
    public function assertCanApply(PlanChangeRequest $request): void
    {
        $this->checked($request);
    }

    /** @return array{0: Order, 1: Collection<int, Order>, 2: Package, 3: BillingCycle} */
    private function checked(PlanChangeRequest $request): array
    {
        $to = $request->to;

        if (! $to || ! $to->is_active) {
            throw ValidationException::withMessages(['pkg' => 'The requested package is no longer available.']);
        }

        $current = $this->currentOrder($request);

        if (! $current) {
            throw ValidationException::withMessages(['pkg' => 'This account has no live order to change.']);
        }

        $live = $this->liveOrders($request);

        if ($live->contains('package_id', $to->id)) {
            throw ValidationException::withMessages(['pkg' => 'The account is already on this package.']);
        }

        $cycle = BillingCycle::tryFrom((string) $request->billing_cycle) ?? ($current->billing_cycle ?? BillingCycle::Annual);

        if ($to->priceForCycle($cycle) === null) {
            $cycle = BillingCycle::Annual;
        }

        // A custom-quote package (Complete) has no list price. A talkEHR / CareCloud account is billed by the partner, so it can still move there.
        if ($to->priceForCycle($cycle) === null && $current->payment_status !== PaymentStatus::ExternallyBilled) {
            throw ValidationException::withMessages(['pkg' => "{$to->name} has no list price, so it can't be added from a request. Use Change plan on the order instead."]);
        }

        return [$current, $live, $to, $cycle];
    }

    private function approveLocked(PlanChangeRequest $request, User $admin): Order
    {
        if (! $request->isOpen() && ! $request->isApproved()) {
            throw ValidationException::withMessages(['pkg' => 'This request has already been handled.']);
        }

        [$current, $live, $to, $cycle] = $this->checked($request);

        $providers = max(1, (int) $request->account->practices()->get()->max('billable_providers_count'));
        $price = (float) ($to->priceForCycle($cycle) ?? 0) * $providers;
        $hadLms = $this->hadLms($current);

        $new = DB::transaction(function () use ($request, $admin, $current, $live, $to, $cycle, $price) {
            $trial = $current->payment_status === PaymentStatus::Trialing;
            $partner = $current->payment_status === PaymentStatus::ExternallyBilled;
            $old = $current->intakeSubmission;
            $started = $old !== null && ! in_array($old->status, [IntakeSubmissionStatus::Draft, IntakeSubmissionStatus::Pending], true);

            $new = Order::create([
                'user_id' => $current->user_id,
                'external_practice_id' => $current->external_practice_id,
                'external_practice_name' => $current->external_practice_name,
                'package_id' => $to->id,
                'checkout_batch_id' => (string) Str::ulid(),
                'status' => $started ? OrderStatus::UnderReview : OrderStatus::Paid,
                'payment_status' => $current->payment_status,
                'billing_address' => $current->billing_address,
                'billing_cycle' => $cycle,
                'amount_paid' => 0,
                'original_price' => $price,
                'discount_amount' => $trial ? $price : 0,
                'paid_at' => now(),
                'terms_accepted_at' => $current->terms_accepted_at,
                'terms_accepted_ip' => $current->terms_accepted_ip,
                'terms_accepted_by_name' => $current->terms_accepted_by_name,
                'terms_accepted_by_title' => $current->terms_accepted_by_title,
                'terms_accepted_by_email' => $current->terms_accepted_by_email,
                'terms_accepted_user_agent' => $current->terms_accepted_user_agent,
                // The subscription carries on under the new order, so renewals charge the new package.
                'trial_ends_at' => $current->trial_ends_at,
                'trial_confirmed_at' => $current->trial_confirmed_at,
                'trial_reminder_sent_at' => $current->trial_reminder_sent_at,
                'clover_card_token' => $current->clover_card_token,
                'clover_customer_id' => $current->clover_customer_id,
                'card_expiry_month' => $current->card_expiry_month,
                'card_expiry_year' => $current->card_expiry_year,
                'card_last_four' => $current->card_last_four,
                'card_brand' => $current->card_brand,
                'card_holder_name' => $current->card_holder_name,
                'mtbc_reference_number' => $current->mtbc_reference_number,
                'next_bill_date' => $current->next_bill_date,
                'cancels_at' => $current->cancels_at,
                'notes' => ($partner
                    ? 'Package change approved by '.$admin->name.'. Subscription billed through '.($current->user?->practice?->source_system === 'cch' ? 'CareCloud' : 'talkEHR').'; no payment was collected through the Empower portal.'
                    : 'Package change approved by '.$admin->name.'. Nothing was charged; the new price applies from the next billed date.')
                    ." Replaces order #{$current->id}.",
            ]);

            if ($old) {
                $this->carryOverIntake($old, $new, $started);
            }

            $current->update([
                'status' => OrderStatus::Cancelled,
                'cancelled_at' => now(),
                'notes' => trim(($current->notes ? $current->notes."\n" : '')."Replaced by order #{$new->id} (package change approved by {$admin->name})."),
            ]);

            // Any other package on the account (e.g. Professional + Advanced) is replaced too, so only
            // the new base package stays active and nothing keeps billing.
            foreach ($live->where('id', '!=', $current->id) as $other) {
                $other->update([
                    'status' => OrderStatus::Cancelled,
                    'cancelled_at' => now(),
                    'notes' => trim(($other->notes ? $other->notes."\n" : '')."Replaced by order #{$new->id} (package change approved by {$admin->name})."),
                ]);
            }

            $this->requests->resolve($request, PlanChangeRequest::DONE, $admin);

            ActivityLog::record(
                'account.package_change_approved',
                "Package change approved: {$current->package?->name} → {$to->name}. Order #{$new->id} replaces order #{$current->id}; the intake data was carried over and nothing was charged.",
                user: $admin,
                order: $new,
                subject: $request->account,
                metadata: ['account_id' => $request->account_id, 'request_id' => $request->id, 'from_order_id' => $current->id, 'order_id' => $new->id],
            );

            return $new;
        });

        $this->finance->sendNewOrder($new);
        $this->announceLms($new, $hadLms);

        return $new;
    }

    /** Copies the answers, uploads and wizard progress, so the client fills in nothing again. */
    private function carryOverIntake(IntakeSubmission $old, Order $new, bool $started): void
    {
        $copy = $old->replicate();
        $copy->order_id = $new->id;
        $copy->reviewer_notes = null;
        $copy->reviewed_by = null;
        $copy->reviewed_at = null;
        $copy->approval_welcome_shown_at = null;
        $copy->documents_generation_started_at = null;
        $copy->documents_generation_started_by = null;

        // An upgrade that adds the workflow questions (Essential → Professional and up): what was answered
        // still counts, but the intake is no longer finished. It reopens at the first new section, and every
        // section is open in the menu, so the client can go straight to the ones they still owe.
        if ($new->package?->includesWorkflowQuestionnaire() && ! $old->order?->package?->includesWorkflowQuestionnaire()) {
            $copy->wizard_unlocked = true;

            if (! $started && $copy->wizard_screen === 'done') {
                $copy->wizard_screen = 't_practice';
            }
        }

        // A started intake goes straight to the compliance team for the new package's documents; one
        // still being filled in keeps its progress so the client carries on where they were.
        if ($started) {
            $copy->status = IntakeSubmissionStatus::UnderReview;
            $copy->submitted_at ??= now();
            $copy->under_review_started_at = now();
        }

        $copy->save();

        $old->intakeUploads->each(fn ($upload) => $upload->replicate()->fill(['intake_submission_id' => $copy->id])->save());
        $old->intakeAnswers->each(fn ($answer) => $answer->replicate()->fill(['intake_submission_id' => $copy->id])->save());
    }

    /** Whether the client already had the Empower LMS through a live order other than the one being replaced. */
    private function hadLms(Order $replaced): bool
    {
        return (bool) $replaced->package?->includesLmsAccess();
    }

    private function announceLms(Order $new, bool $hadLms): void
    {
        $user = $new->user;

        if ($hadLms || ! $new->package?->includesLmsAccess() || $user->lmsMemberships()->exists()) {
            return;
        }

        try {
            // The package it replaces had no LMS, so this is an upgrade to it: the same login, now with training.
            Mail::to($user->email)->queue(new ClientLmsAccessMail($user, true));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
