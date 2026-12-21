<?php

use App\Enums\AdminEmail;
use App\Enums\BillingCycle;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\PlanChangeRequestMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\PlanChangeRequest;
use App\Models\User;
use App\Notifications\PlanChangeRequestedNotification;
use App\Services\ClientAccount;
use App\Services\PlanChangeRequests;
use App\Services\PlanChangeTerms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * My Account › Plan (v5): the package, provider count and what's included. Card-paying clients can
 * "Request a change" (provider count, billing period, note): the Empower team is emailed and
 * notified and makes the change in the admin panel; nothing is charged here. talkEHR / CareCloud
 * clients change their plan with the partner.
 */
new class extends Component
{
    public const MAX_REQUESTS_PER_HOUR = 3;

    public bool $requesting = false;

    public int $requestedProviders = 1;

    public string $requestedCycle = 'annual';

    public string $note = '';

    /** A different package asked for (package id), or '' to keep the current one. */
    public string $requestedPackage = '';

    /** The terms popup is open, and whether its box is ticked. */
    public bool $confirming = false;

    public bool $agreed = false;

    #[Computed]
    public function account(): ClientAccount
    {
        return ClientAccount::for(auth()->user());
    }

    /** The subscription a request is about: the newest active one. */
    #[Computed]
    public function order(): ?Order
    {
        return $this->account->primaryOrder();
    }

    #[Computed]
    public function canRequest(): bool
    {
        $order = $this->order;

        return $order !== null
            && auth()->user()->canRequestPlanChange()
            && in_array($this->account->billingState($order), ['active', 'trial', 'past_due', 'partner'], true);
    }

    /** The latest request in the last 30 days, shown under the button. */
    #[Computed]
    public function lastRequest(): ?ActivityLog
    {
        return ActivityLog::where('user_id', auth()->id())
            ->where('event_type', 'plan.change_requested')
            ->where('created_at', '>=', now()->subDays(30))
            ->latest('id')
            ->first();
    }

    /**
     * What became of the latest request: still waiting ('pending'), or already carried out ('done', with
     * the package it moved to and when). A request the Empower team cancelled shows nothing. So the note
     * under the button never claims a change is awaiting approval after it was applied.
     *
     * @return array{state: string, at: \Illuminate\Support\Carbon, package: ?string}|null
     */
    #[Computed]
    public function lastRequestOutcome(): ?array
    {
        $log = $this->lastRequest;

        if (! $log) {
            return null;
        }

        // A package change is a request on the account; the team marks it done (or cancelled) when approving.
        $resolved = PlanChangeRequest::where('account_id', auth()->user()->account?->id)
            ->whereIn('status', [PlanChangeRequest::DONE, PlanChangeRequest::CANCELLED])
            ->where('resolved_at', '>=', $log->created_at->copy()->subMinute())
            ->latest('resolved_at')->first();

        if ($resolved) {
            return $resolved->status === PlanChangeRequest::DONE
                ? ['state' => 'done', 'at' => $resolved->resolved_at, 'package' => $resolved->to?->name]
                : null;
        }

        // A providers / billing-cycle request has no such record: the team's edit to the plan answers it.
        $edited = ActivityLog::where('user_id', auth()->id())
            ->whereIn('event_type', ['plan.providers_updated_by_admin', 'plan.billing_cycle_updated_by_admin'])
            ->where('created_at', '>', $log->created_at)
            ->latest('id')->first();

        return $edited
            ? ['state' => 'done', 'at' => $edited->created_at, 'package' => null]
            : ['state' => 'pending', 'at' => $log->created_at, 'package' => null];
    }

    /** The package picked on the form, or null while "keep my current package" is chosen. */
    #[Computed]
    public function selectedPackage(): ?\App\Models\Package
    {
        return $this->requestedPackage === '' ? null : $this->otherPackages->firstWhere('id', (int) $this->requestedPackage);
    }

    /**
     * What picking that package means for the client: upgrade or downgrade, when it would start, the new
     * price and which services move. Shown beside the form and in the terms popup.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function comparison(): ?array
    {
        $to = $this->selectedPackage;
        $order = $this->order;

        if (! $to || ! $order?->package) {
            return null;
        }

        $type = PlanChangeTerms::type($order->package, $to);

        if (! $type) {
            return null;
        }

        $effectiveOn = PlanChangeTerms::effectiveOn($type, $order);
        $renewal = PlanChangeTerms::renewalDate($order);
        $monthly = PlanChangeTerms::monthlyPrice($to);
        $providers = $this->currentProviders();

        return [
            'type' => $type,
            'from' => $order->package->name,
            'to' => $to->name,
            'effectiveOn' => $effectiveOn,
            'renewal' => $renewal,
            'providers' => $providers,
            'unit' => $monthly,
            'monthly' => $monthly !== null ? $monthly * $providers : null,
            'annual' => $monthly !== null ? $monthly * $providers * 12 : null,
            'services' => PlanChangeTerms::compare($order->package, $to),
            'currentMonthly' => (function () use ($order, $providers) {
                $unit = PlanChangeTerms::monthlyPrice($order->package);

                return $unit !== null ? $unit * $providers : null;
            })(),
            'text' => PlanChangeTerms::text($type, $order->package->name, $to->name, $effectiveOn, $renewal),
        ];
    }

    /** Nothing to send: the same package, provider count and billing period. */
    #[Computed]
    public function nothingChanged(): bool
    {
        return $this->requestedPackage === ''
            && $this->requestedProviders === $this->currentProviders()
            && $this->requestedCycle === $this->currentCycle();
    }

    /** The account's request that is still open, or approved and not yet in effect, for the Plan card. */
    #[Computed]
    public function cardRequest(): ?PlanChangeRequest
    {
        $account = auth()->user()->account;

        if (! $account) {
            return null;
        }

        return PlanChangeRequest::with(['from', 'to'])->where('account_id', $account->id)
            ->where(fn ($q) => $q->whereIn('status', [PlanChangeRequest::PENDING, PlanChangeRequest::MORE_INFO, PlanChangeRequest::REJECTED])
                ->orWhere(fn ($q) => $q->where('status', PlanChangeRequest::APPROVED)->whereDate('effective_on', '>=', now(config('app.timezone'))->toDateString())))
            ->where(fn ($q) => $q->where('status', '!=', PlanChangeRequest::REJECTED)->orWhere('decided_at', '>=', now()->subDays(30)))
            ->whereNotNull('change_type')
            ->latest('id')->first();
    }

    /** Other packages the client can ask for, cheapest first (a package with no list price ranks last). */
    #[Computed]
    public function otherPackages()
    {
        return \App\Models\Package::where('is_active', true)->where('id', '!=', $this->order?->package_id)->get()
            ->sortBy(fn (\App\Models\Package $p) => [(float) $p->annual_price > 0 ? (float) $p->annual_price : INF, $p->sort_order])->values();
    }

    /** A talkEHR / CareCloud practice's provider count comes from the partner: it can't be changed here. */
    #[Computed]
    public function providersLocked(): bool
    {
        return (bool) $this->account->user->practice?->isPartnerLocked('billable_providers_count');
    }

    private function currentProviders(): int
    {
        return max(1, (int) ($this->account->user->practice?->billable_providers_count ?? 1));
    }

    private function currentCycle(): string
    {
        return ($this->order?->billing_cycle ?? BillingCycle::Annual)->value;
    }

    /** "Upgrade Your Package" and the pricing page's Select button land here with ?change=1[&package=slug]. */
    public function mount(): void
    {
        if (! request()->boolean('change') || ! $this->canRequest) {
            return;
        }

        $this->startRequest();
        $slug = request()->query('package');

        if (is_string($slug) && ($package = $this->otherPackages->firstWhere('slug', $slug))) {
            $this->requestedPackage = (string) $package->id;
        }
    }

    public function startRequest(): void
    {
        abort_unless($this->canRequest, 403);

        $this->requestedProviders = $this->currentProviders();
        $this->requestedCycle = $this->currentCycle();
        $this->requestedPackage = '';
        $this->note = '';
        $this->confirming = false;
        $this->agreed = false;
        $this->resetErrorBag();
        $this->requesting = true;
    }

    public function cancelRequest(): void
    {
        $this->requesting = false;
        $this->confirming = false;
        $this->agreed = false;
        $this->resetErrorBag();
    }

    public function sendRequest(): void
    {
        abort_unless($this->canRequest, 403);

        $cycles = $this->order->package?->hasMonthlyPricing() ? ['annual', 'monthly'] : ['annual'];

        // Whatever the page sends, a partner practice's count is the partner's.
        if ($this->providersLocked) {
            $this->requestedProviders = $this->currentProviders();
        }

        $this->validate([
            'requestedProviders' => 'required|integer|min:1|max:9999',
            'requestedCycle' => 'required|in:'.implode(',', $cycles),
            'requestedPackage' => ['nullable', \Illuminate\Validation\Rule::in($this->otherPackages->pluck('id')->map(fn ($id) => (string) $id)->all())],
            'note' => 'nullable|string|max:1000',
        ], [
            'requestedCycle.in' => "Monthly billing isn't available for your package.",
            'requestedPackage.in' => 'Pick one of the packages in the list.',
        ], ['requestedProviders' => 'billable providers']);

        $change = [
            'current_providers' => $this->currentProviders(),
            'providers' => $this->requestedProviders,
            'current_cycle' => $this->currentCycle(),
            'cycle' => $this->requestedCycle,
            'note' => trim($this->note) ?: null,
            'package' => $this->requestedPackage !== '' ? $this->otherPackages->firstWhere('id', (int) $this->requestedPackage)?->name : null,
        ];

        if ($this->nothingChanged) {
            $this->addError('requestedProviders', 'Pick a different package, or change the provider count or billing period.');

            return;
        }

        // A package change is confirmed in a popup first: the client reads and agrees to its terms.
        if ($this->comparison !== null) {
            if ($this->order->package && $this->openRequest()) {
                $this->addError('requestedPackage', 'You already have a package change request open. Wait for the Empower team to answer it.');

                return;
            }

            $this->agreed = false;
            $this->confirming = true;

            return;
        }

        $this->deliver($change);
    }

    /** The client ticked the box in the popup and submitted: the request is sent with a record of the agreement. */
    public function confirmRequest(): void
    {
        abort_unless($this->canRequest, 403);

        $comparison = $this->comparison;

        if ($comparison === null || ! $this->confirming) {
            $this->confirming = false;

            return;
        }

        if (! $this->agreed) {
            $this->addError('agreed', 'Tick the box to agree to the terms.');

            return;
        }

        $this->deliver([
            'current_providers' => $this->currentProviders(),
            'providers' => $this->currentProviders(),
            'current_cycle' => $this->currentCycle(),
            'cycle' => $this->requestedCycle,
            'note' => trim($this->note) ?: null,
            'package' => $comparison['to'],
        ], [
            'change_type' => $comparison['type'],
            'effective_on' => $comparison['effectiveOn']->toDateString(),
            'terms_version' => PlanChangeTerms::VERSION,
            'terms_text' => $comparison['text'],
            'terms_accepted_at' => now(),
            'terms_accepted_ip' => request()->ip(),
            'terms_accepted_user_agent' => mb_substr((string) request()->userAgent(), 0, 500),
        ]);
    }

    private function openRequest(): ?PlanChangeRequest
    {
        $account = auth()->user()->account;

        return $account ? app(PlanChangeRequests::class)->open($account) : null;
    }

    /** @param  array<string, mixed>  $agreement  the saved agreement when this is a package change */
    private function deliver(array $change, array $agreement = []): void
    {
        $key = 'plan-change-request:'.auth()->id();

        if (RateLimiter::tooManyAttempts($key, self::MAX_REQUESTS_PER_HOUR)) {
            $this->addError('requestedProviders', 'You have sent several requests already. The Empower team will be in touch; please try again later.');

            return;
        }

        RateLimiter::hit($key, 3600);

        $user = auth()->user();
        $summary = collect([
            $change['package'] ? ($this->order->package?->name ?? 'Current plan')." → {$change['package']}" : null,
            $change['providers'] !== $change['current_providers'] ? "{$change['current_providers']} → {$change['providers']} billable providers" : null,
            $change['cycle'] !== $change['current_cycle'] ? 'billed '.($change['cycle'] === 'monthly' ? 'monthly' : 'annually') : null,
            $change['note'] ? 'note added' : null,
        ])->filter()->implode(', ');

        // A package change also becomes a request on the account, so it shows on the admin's Accounts list and dashboard.
        $created = null;

        if ($change['package'] !== null && ($account = $user->account)) {
            try {
                $created = app(PlanChangeRequests::class)->request($account, $this->order->package, (int) $this->requestedPackage, $this->requestedCycle, 'next', 'Practice request', $change['note'], $user, notify: false, agreement: $agreement);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->addError('requestedPackage', $e->errors()['pkg'][0] ?? 'This package change cannot be requested right now.');

                return;
            }
        }

        ActivityLog::record('plan.change_requested', "Requested a plan change: {$summary}", user: $user, order: $this->order, metadata: $change);

        // A package change goes to the approvers; any other change to every admin, as before.
        $admins = $created ? app(\App\Services\PlanChangeApprovers::class)->notifiables() : User::where('role', UserRole::Admin)->get();

        $admins->filter(fn (User $admin) => $admin->wantsEmail(AdminEmail::PlanChangeRequests))
            ->each(function (User $admin) use ($user, $change) {
                try {
                    Mail::to($admin->email)->send(new PlanChangeRequestMail($user, $this->order, $change));
                } catch (\Throwable $e) {
                    report($e);
                }
            });

        try {
            if ($created) {
                app(PlanChangeRequests::class)->announce($created, $summary);
            } else {
                Notification::send($admins, new PlanChangeRequestedNotification($user, $summary));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $this->requesting = false;
        $this->confirming = false;
        $this->agreed = false;
        unset($this->lastRequest, $this->cardRequest);
        $this->dispatch('toast', message: 'Request sent. The Empower team will update your plan and let you know.', type: 'success');
    }
};
?>

@php
$account = $this->account;
$orders = $account->activeOrders()->isNotEmpty() ? $account->activeOrders() : collect([$account->primaryOrder()])->filter();
$providers = (int) ($account->user->practice?->billable_providers_count ?? 0);
$partnerBilled = $account->isPartnerBilled($orders->first());
$partner = $account->user->practice?->source_system === 'cch' ? 'CareCloud' : 'talkEHR';
$title = $orders->map(fn ($o) => $o->package ? str($o->package->name)->replaceLast(' Compliance', '')->value() : null)->filter()->unique()->implode(' + ');
$features = $orders->flatMap(fn ($o) => $o->package?->includedServices() ?? [])->unique()->values();
$monthlyAvailable = (bool) $this->order?->package?->hasMonthlyPricing();
$button = 'inline-flex h-10 items-center rounded-lg border px-4 text-[13px] font-semibold transition-colors';
$field = 'h-10 rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm text-[#0f2a44] focus:outline-none focus:ring-2 focus:ring-[#0b9ed0]';
@endphp

<section id="plan" data-account-section aria-labelledby="h-plan" x-data="{ payments: false, forms: false }" x-on:keydown.escape.window="payments = false; forms = false"
    class="scroll-mt-32 lg:scroll-mt-24 bg-white border border-[#dbe4ee] rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5 sm:p-6">
    {{-- Title and invoice amounts on the left, the buttons at the top right (stacked below on narrower screens),
         however many invoice pills there are. --}}
    <div class="flex flex-col gap-3 xl:flex-row xl:items-start xl:justify-between">
        <div class="min-w-0">
            <h2 id="h-plan" class="text-lg font-semibold text-[#12304f]">{{ $requesting ? 'Current Plan' : 'Plan' }}: {{ $title ?: '—' }}</h2>
            @if($providers > 0 || $orders->isNotEmpty())
            <div class="mt-2.5 flex flex-wrap gap-2">
                @if($providers > 0)
                <span class="rounded-full bg-[#eef2f6] px-2.5 py-0.5 text-xs font-semibold text-[#334155]">{{ $providers }} billable {{ Str::plural('provider', $providers) }}</span>
                @endif
                @foreach($orders as $invoiceOrder)
                @php
                // An order saved without an invoice amount shows the package's price for its billing period times the billable providers, never "$0".
                $invoice = (float) ($invoiceOrder->original_price ?? 0);
                $saved = $invoice > 0;
                if ($invoice <= 0 && $invoiceOrder->package) {
                    $invoice = (float) ($invoiceOrder->package->priceForCycle($invoiceOrder->billing_cycle ?? BillingCycle::Annual) ?? 0) * max(1, $providers);
                }
                // A client with a discount code sees the price after it, with the list price crossed out beside it.
                $discount = $saved ? (float) ($invoiceOrder->discount_amount ?? 0) : round($invoice * (float) ($invoiceOrder->discount_percentage ?? 0) / 100, 2);
                $discount = min(max($discount, 0), $invoice);
                $payable = $discount > 0 && $discount < $invoice ? $invoice - $discount : $invoice;
                $money = fn (float $v) => '$'.number_format($v, $v == floor($v) ? 0 : 2);
                @endphp
                @if($invoice > 0)
                <span class="rounded-full bg-[#eaf4fb] px-2.5 py-0.5 text-xs font-semibold text-[#0b5ea8]" data-invoice-amount>{{ $money($payable) }} / {{ $invoiceOrder->billing_cycle === BillingCycle::Annual ? 'year' : 'month' }} invoice
                    @if($payable < $invoice)
                    <s class="font-normal opacity-70" data-invoice-list-price>{{ $money($invoice) }}</s> · {{ $invoiceOrder->discount_code ?: 'Discount' }}
                    @if($invoiceOrder->discount_percentage) {{ rtrim(rtrim(number_format((float) $invoiceOrder->discount_percentage, 2), '0'), '.') }}% off @endif
                    @endif
                </span>
                @endif
                @endforeach
                @if($this->order)
                <span class="rounded-full bg-[#eaf6ef] px-2.5 py-0.5 text-xs font-semibold text-[#146c43]" data-plan-term>12-month term · renews {{ PlanChangeTerms::renewalDate($this->order)->format('M j, Y') }}</span>
                @endif
            </div>
            @endif
        </div>
        <div class="flex flex-wrap gap-2 xl:shrink-0 xl:justify-end" data-plan-actions>
            @if($this->canRequest && ! $requesting)
            @if($this->cardRequest?->isOpen() || $this->cardRequest?->isApproved())
            <button type="button" disabled data-request-pending class="{{ $button }} cursor-not-allowed border-[#e3e8ef] bg-[#f1f4f8] text-[#7a8896]">{{ $this->cardRequest->isApproved() ? 'Change scheduled' : 'Request pending' }}</button>
            @else
            <button type="button" wire:click="startRequest" data-request-plan-change class="{{ $button }} border-[#cbd5e1] bg-white text-[#173045] hover:bg-[#f4f7fb]">Request a change</button>
            @endif
            @endif
            <button type="button" x-on:click="payments = true" data-payments-log class="{{ $button }} border-[#12304f] bg-[#12304f] text-white hover:bg-[#0c233b]">Payments</button>
            @if($partnerBilled && $account->user->practice?->source_system)
            <button type="button" x-on:click="forms = true" data-order-form class="{{ $button }} gap-1.5 border-[#bfe6ef] bg-[#effafc] text-[#0e7490] hover:bg-[#dff3f8]">Order form</button>
            @endif
            <a href="{{ route('home') }}#pricing" data-compare-packages class="{{ $button }} border-[#bdd6ee] bg-[#eef5fc] text-[#1a6fb5] hover:bg-[#e0edf9]">Compare packages</a>
        </div>
    </div>

    @if($requesting)
    @php $cmp = $this->comparison; $money = fn (float $v) => '$'.number_format($v, $v == floor($v) ? 0 : 2); @endphp
    <style>@media (min-width:1024px){[data-plan-change-layout]{grid-template-columns:minmax(0,5fr) minmax(0,6fr)}}</style>
    <div class="mt-4 grid grid-cols-1 gap-4" data-plan-change-layout>
    <form wire:submit="sendRequest" novalidate data-plan-change-form class="rounded-xl border border-[#e3e8ef] bg-[#f8fafc] p-4">
        <h3 class="text-sm font-semibold text-[#173045]">Request a change</h3>
        <p class="mt-0.5 text-[13px] text-[#5d6e7f]">The Empower team reviews every request. Nothing changes until it is approved.</p>
        <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
            <label class="sm:col-span-2 flex flex-col gap-1.5 text-[13px] font-medium text-[#173045]">Package
                <select wire:model.live="requestedPackage" class="{{ $field }}" data-requested-package>
                    <option value="">Keep my current package{{ $this->order?->package ? ' ('.$this->order->package->name.')' : '' }}</option>
                    @foreach($this->otherPackages as $pkg)
                    @php $unit = \App\Services\PlanChangeTerms::monthlyPrice($pkg); @endphp
                    <option value="{{ $pkg->id }}">{{ $pkg->name }} — {{ $unit !== null ? $money($unit).' / provider / month' : 'custom quote' }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1.5 text-[13px] font-medium text-[#173045]">Billable providers
                <input type="number" min="1" max="9999" wire:model.live.blur="requestedProviders" data-requested-providers
                    @if($this->providersLocked) readonly aria-readonly="true" data-partner-locked="billable_providers_count" @endif
                    class="{{ $field }} {{ $this->providersLocked ? 'bg-[#f0f4f8] text-[#5d6e7f] cursor-not-allowed' : '' }}">
                @if($this->providersLocked)
                <span class="text-xs font-normal text-[#5d6e7f]">From your {{ $account->user->partnerName() }} account. To change it, update it there.</span>
                @endif
            </label>
            <label class="flex flex-col gap-1.5 text-[13px] font-medium text-[#173045]">Billing period
                <select wire:model.live="requestedCycle" class="{{ $field }}" data-requested-cycle>
                    <option value="annual">Annually</option>
                    @if($monthlyAvailable)<option value="monthly">Monthly</option>@endif
                </select>
                @if($requestedCycle === $this->order?->billing_cycle?->value)
                <span class="text-xs font-normal text-[#5d6e7f]">Unchanged in this request.</span>
                @endif
            </label>
            <label class="sm:col-span-2 flex flex-col gap-1.5 text-[13px] font-medium text-[#173045]">Note <span class="font-normal text-[#5d6e7f]">(optional)</span>
                <textarea wire:model="note" rows="4" maxlength="1000" placeholder="Anything we should know, e.g. when the change should start" class="rounded-lg border border-[#cbd5e1] bg-white px-3 py-2 text-sm text-[#0f2a44] focus:outline-none focus:ring-2 focus:ring-[#0b9ed0]"></textarea>
            </label>
        </div>
        @error('requestedProviders') <p class="mt-2 text-xs text-[#b42318]">{{ $message }}</p> @enderror
        @error('requestedCycle') <p class="mt-2 text-xs text-[#b42318]">{{ $message }}</p> @enderror
        @error('requestedPackage') <p class="mt-2 text-xs text-[#b42318]">{{ $message }}</p> @enderror
        @error('note') <p class="mt-2 text-xs text-[#b42318]">{{ $message }}</p> @enderror
        <div class="mt-3 flex flex-wrap gap-2">
            <button type="submit" wire:loading.attr="disabled" wire:target="sendRequest" @disabled($this->nothingChanged) data-send-request class="{{ $button }} border-[#2299dd] bg-[#2299dd] text-white hover:bg-[#087fa9] disabled:cursor-not-allowed disabled:border-[#cbd5e1] disabled:bg-[#cbd5e1] disabled:hover:bg-[#cbd5e1]">Send request</button>
            <button type="button" wire:click="cancelRequest" class="{{ $button }} border-[#cbd5e1] bg-white text-[#173045] hover:bg-[#f4f7fb]">Cancel</button>
        </div>
    </form>

    {{-- What the picked package changes: updated as the package is chosen. --}}
    <div data-plan-change-summary class="min-w-0 text-[13px] text-[#334155]">
        @if($cmp)
        <span data-change-type="{{ $cmp['type'] }}" class="inline-flex rounded-full px-3 py-1 text-xs font-bold {{ $cmp['type'] === 'downgrade' ? 'bg-[#fdf1d6] text-[#8a5a00]' : 'bg-[#e4effa] text-[#145a93]' }}">
            {{ $cmp['type'] === 'downgrade' ? 'Downgrade · takes effect at renewal ('.$cmp['effectiveOn']->format('M j, Y').')' : 'Upgrade · takes effect '.$cmp['effectiveOn']->format('M j, Y').' (monthly subscription date)' }}
        </span>
        <h3 class="mt-2 text-base font-semibold text-[#12304f]">What changes if you move to {{ $cmp['to'] }}</h3>
        <p class="mt-1 font-semibold text-[#12304f]" data-new-price>
            @if($cmp['monthly'] !== null)
            New price: {{ $money($cmp['monthly']) }} / month ({{ $cmp['providers'] }} × {{ $money($cmp['unit']) }}) · Total annual: {{ $money($cmp['annual']) }}
            @else
            New price: custom quote
            @endif
        </p>
        <p class="mt-1 text-[#5d6e7f]">
            @if($cmp['type'] === 'downgrade')
            Until {{ $cmp['effectiveOn']->format('M j, Y') }} you keep every {{ str($cmp['from'])->replaceLast(' Compliance', '')->value() }} service. The changes below start at renewal.
            @else
            If approved, the new services and price start on {{ $cmp['effectiveOn']->format('M j, Y') }}, your next monthly subscription date. Until then you keep {{ $cmp['from'] }}. Your renewal date stays {{ $cmp['renewal']->format('M j, Y') }}.
            @endif
        </p>
        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-[#5d6e7f]" data-legend>
            <span class="inline-flex items-center gap-1"><span class="inline-flex h-4 w-4 items-center justify-center rounded bg-[#e3f4ea] text-[#146c43]">&#10003;</span>Included</span>
            <span class="inline-flex items-center gap-1"><span class="inline-flex h-4 w-4 items-center justify-center rounded bg-[#e4effa] text-[#145a93]">+</span>Added</span>
            <span class="inline-flex items-center gap-1"><span class="inline-flex h-4 w-4 items-center justify-center rounded bg-[#fdf1d6] text-[#8a5a00]">&rarr;</span>Moves to your practice</span>
            <span class="inline-flex items-center gap-1"><span class="inline-flex h-4 w-4 items-center justify-center rounded bg-[#fdf1d6] text-[#8a5a00]">+</span>New for your practice</span>
        </div>
        @php
        $marks = [
            'included' => ['&#10003;', 'bg-[#e3f4ea] text-[#146c43]'],
            'added' => ['+', 'bg-[#e4effa] text-[#145a93]'],
            'removed' => ['×', 'bg-[#fbe7e4] text-[#9f2a1c]'],
            'moves' => ['&rarr;', 'bg-[#fdf1d6] text-[#8a5a00]'],
            'new' => ['+', 'bg-[#fdf1d6] text-[#8a5a00]'],
            'stays' => ['&bull;', 'bg-[#eef2f6] text-[#5d6e7f]'],
        ];
        @endphp
        <div class="mt-2.5 rounded-xl border border-[#e3e8ef] bg-white px-3 py-2.5" data-services-empower>
            <p class="text-xs"><b class="text-[#12304f]">Empower provides</b> <span class="text-[#5d6e7f]">· done for you by the Empower team</span></p>
            <ul class="mt-1.5 grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
                @foreach($cmp['services']['empower'] as $s)
                <li class="flex items-start gap-1.5 {{ $s['state'] === 'removed' ? 'text-[#9f2a1c] line-through' : '' }}" data-service-state="{{ $s['state'] }}"><span class="mt-px inline-flex h-4 w-4 shrink-0 items-center justify-center rounded text-[11px] font-bold {{ $marks[$s['state']][1] }}">{!! $marks[$s['state']][0] !!}</span>{{ $s['label'] }}</li>
                @endforeach
            </ul>
        </div>
        @if($cmp['services']['practice'])
        <div class="mt-2 rounded-xl border border-[#f1dfb4] bg-[#fffaf0] px-3 py-2.5" data-services-practice>
            <p class="text-xs"><b class="text-[#8a5a00]">Your practice provides</b> <span class="text-[#5d6e7f]">· your practice keeps these in place</span></p>
            <ul class="mt-1.5 grid grid-cols-1 gap-x-4 gap-y-1 sm:grid-cols-2">
                @foreach($cmp['services']['practice'] as $s)
                <li class="flex items-start gap-1.5" data-service-state="{{ $s['state'] }}"><span class="mt-px inline-flex h-4 w-4 shrink-0 items-center justify-center rounded text-[11px] font-bold {{ $marks[$s['state']][1] }}">{!! $marks[$s['state']][0] !!}</span>{{ $s['label'] }}</li>
                @endforeach
            </ul>
        </div>
        @endif
        @elseif($this->selectedPackage && $this->order?->package)
        <p class="rounded-lg bg-[#f1f4f8] px-3 py-2.5 text-[#5d6e7f]" data-change-type="none">No change: this is your current package.</p>
        @else
        <p class="rounded-lg bg-[#f1f4f8] px-3 py-2.5 text-[#5d6e7f]" data-change-type="none">Pick a package to see what changes: the price, when it starts and which services move.</p>
        @endif
    </div>
    </div>
    @elseif($this->canRequest && ! $this->cardRequest && ($outcome = $this->lastRequestOutcome))
    @if($outcome['state'] === 'pending')
    <p role="status" class="mt-4 rounded-lg bg-[#e8f1fa] px-3.5 py-2.5 text-[13px] text-[#145a93]" data-plan-change-pending>
        Change requested on {{ $outcome['at']->format('M j, Y') }}. The Empower team will update your plan and let you know.
    </p>
    @else
    <p role="status" class="mt-4 rounded-lg bg-[#e7f5ee] px-3.5 py-2.5 text-[13px] text-[#146c43]" data-plan-change-done>
        {{ $outcome['package'] ? "Your plan was changed to {$outcome['package']} on " : 'Your plan was updated on ' }}{{ $outcome['at']->format('M j, Y') }}.
    </p>
    @endif
    @endif

    @if(! $requesting && ($req = $this->cardRequest) && $this->canRequest)
    @php
    $tz = config('app.timezone');
    $kind = $req->change_type === 'downgrade' ? 'Downgrade' : 'Upgrade';
    $startsAt = $req->change_type === 'downgrade' ? 'your renewal date' : 'your next monthly subscription date';
    $newMonthly = ($u = PlanChangeTerms::monthlyPrice($req->to)) !== null ? '$'.number_format($u * max(1, $providers), 0).' / month' : 'custom quote';
    $tone = match ($req->status) {
        \App\Models\PlanChangeRequest::APPROVED => 'border:1px solid #bcd3ec;background:#e8f1fa;color:#145a93',
        \App\Models\PlanChangeRequest::MORE_INFO, \App\Models\PlanChangeRequest::REJECTED => 'border:1px solid #f3c4c0;background:#fceceb;color:#8f1f14',
        default => 'border:1px solid #f1dfb4;background:#fff5e0;color:#7a4d00',
    };
    @endphp
    <div role="status" data-plan-change-status="{{ $req->status }}" class="mt-4 rounded-xl px-4 py-3 text-[13px] leading-relaxed" style="{{ $tone }}">
        @if($req->status === 'approved')
        <p class="font-semibold">{{ $kind }} approved by the Empower team on {{ $req->decided_at?->timezone($tz)->format('M j, Y') }}</p>
        <p>You stay on {{ $req->from?->name ? str($req->from->name)->replaceLast(' Compliance', '')->value() : 'your current plan' }} until {{ $req->effective_on->copy()->subDay()->format('M j, Y') }}. {{ $req->to->name }} and its price ({{ $newMonthly }}) start on {{ $req->effective_on->format('M j, Y') }}{{ $req->change_type === 'downgrade' ? ', at renewal' : '' }}.</p>
        @elseif($req->status === 'more_info')
        <p class="font-semibold">The Empower team needs more information about your request</p>
        <p>Comment from Empower: “{{ $req->admin_comment }}” Reply by email or call your Empower contact; the request stays open until then.</p>
        @elseif($req->status === 'rejected')
        <p class="font-semibold">Your {{ strtolower($kind) }} request to {{ $req->to->name }} was not approved</p>
        @if($req->admin_comment)<p>Comment from Empower: “{{ $req->admin_comment }}”</p>@endif
        @else
        <p class="font-semibold">{{ $kind }} to {{ $req->to->name }} requested on {{ $req->created_at->timezone($tz)->format('M j, Y') }} – waiting for Empower approval</p>
        <p>If approved, {{ $req->to->name }} starts on {{ $req->effective_on->format('M j, Y') }} ({{ $startsAt }}). You keep {{ $req->from?->name ? str($req->from->name)->replaceLast(' Compliance', '')->value() : 'your current plan' }} and its services until then. We'll email you when the Empower team decides.</p>
        @endif
    </div>
    @endif

    @if($features->isNotEmpty())
    <ul aria-label="Included in your package" class="mt-5 pt-5 border-t border-[#eef2f6] grid grid-cols-1 md:grid-cols-2 gap-x-7 gap-y-3 text-sm text-[#334155]">
        @foreach($features as $feature)
        <li class="flex items-start gap-2.5">
            <svg class="mt-0.5 h-4 w-4 shrink-0 text-[#1f9d61]" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6L9 17l-5-5" /></svg>
            {{ $feature }}
        </li>
        @endforeach
    </ul>
    @endif

    <p class="mt-4.5 flex items-center gap-2 text-[13px] text-[#5d6e7f]" data-plan-billing-note>
        <svg class="h-4 w-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" /><path d="M12 11v5M12 8h.01" /></svg>
        @if($partnerBilled)
        Invoices and payments for this plan are managed through your {{ $partner }} Plan. No payment method is stored with Empower. @if($this->canRequest)To change your package, use Request a change above; once approved, your {{ $partner }} invoice follows.@else Only your practice administrator can request a package change.@endif
        @else
        Payments for this plan are charged to your card on file. Receipts, card details and cancellation are on your portal dashboard.
        @endif
    </p>
    @if($confirming && ($cmp = $this->comparison))
    @php $money = fn (float $v) => '$'.number_format($v, $v == floor($v) ? 0 : 2); $kindWord = $cmp['type']; @endphp
    <div data-plan-change-terms class="fixed inset-0 z-[1000] flex items-center justify-center bg-navy-dark/50 p-4" wire:key="plan-terms">
        <div role="dialog" aria-modal="true" aria-labelledby="plan-terms-title" class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-6 shadow-[0_24px_60px_rgba(10,32,55,0.28)]">
            <h3 id="plan-terms-title" class="text-lg font-semibold text-[#12304f]">Confirm {{ $kindWord }} request</h3>
            <p class="mt-1.5 text-[13px] leading-relaxed text-[#334155]" data-terms-text>{{ $cmp['text'] }}</p>
            <dl class="mt-3 divide-y divide-[#eef2f6] text-[13px]">
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">Current plan</dt><dd class="text-right font-medium text-[#173045]">{{ str($cmp['from'])->replaceLast(' Compliance', '')->value() }}@if($cmp['currentMonthly'] !== null) · {{ $money($cmp['currentMonthly']) }} / month ({{ $cmp['providers'] }} {{ Str::plural('provider', $cmp['providers']) }})@endif</dd></div>
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">Requested plan</dt><dd class="text-right font-medium text-[#173045]">{{ $cmp['to'] }}@if($cmp['monthly'] !== null) · {{ $money($cmp['monthly']) }} / month ({{ $cmp['providers'] }} {{ Str::plural('provider', $cmp['providers']) }})@else · custom quote @endif</dd></div>
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">If approved, takes effect</dt><dd class="text-right font-semibold text-[#173045]">{{ $cmp['effectiveOn']->format('M j, Y') }} ({{ $cmp['type'] === 'downgrade' ? 'your renewal date' : 'monthly subscription date' }})</dd></div>
                @if($cmp['type'] === 'downgrade')
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">Until then</dt><dd class="text-right font-medium text-[#173045]">You keep {{ str($cmp['from'])->replaceLast(' Compliance', '')->value() }}, all its services and its price</dd></div>
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">Refund or credit</dt><dd class="text-right font-medium text-[#173045]">None for the rest of the current term</dd></div>
                @else
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">Until then</dt><dd class="text-right font-medium text-[#173045]">You keep {{ str($cmp['from'])->replaceLast(' Compliance', '')->value() }} and its price; no extra charge</dd></div>
                <div class="flex justify-between gap-4 py-2"><dt class="text-[#5d6e7f]">Term</dt><dd class="text-right font-medium text-[#173045]">Unchanged · renews {{ $cmp['renewal']->format('M j, Y') }}</dd></div>
                @endif
            </dl>
            <label class="mt-3 flex cursor-pointer items-center gap-2.5 text-[13px] text-[#173045]">
                <input type="checkbox" wire:model.live="agreed" data-terms-agree class="h-4 w-4 rounded border-[#9fb2c4] accent-[#12304f]">
                I have read and agree to these {{ $kindWord }} terms.
            </label>
            @error('agreed') <p class="mt-1 text-xs text-[#b42318]">{{ $message }}</p> @enderror
            <div class="mt-4 flex justify-end gap-2">
                <button type="button" wire:click="$set('confirming', false)" data-terms-cancel class="{{ $button }} border-[#cbd5e1] bg-white text-[#173045] hover:bg-[#f4f7fb]">Cancel</button>
                <button type="button" wire:click="confirmRequest" wire:loading.attr="disabled" wire:target="confirmRequest" @disabled(! $agreed) data-terms-submit class="{{ $button }} border-[#12304f] bg-[#12304f] text-white hover:bg-[#0c233b] disabled:cursor-not-allowed disabled:border-[#cbd5e1] disabled:bg-[#cbd5e1] disabled:hover:bg-[#cbd5e1]">Submit request</button>
            </div>
            <p class="mt-3 text-xs text-[#5d6e7f]">Submit request stays disabled until the box is ticked. The agreement (user, date and time, terms) is saved with the request for the approvers.</p>
        </div>
    </div>
    @endif
    {{-- Order forms: one entry per package --}}
    @if($partnerBilled && $account->user->practice?->source_system)
    <div x-show="forms" x-cloak x-transition.opacity.duration.150ms data-order-forms-modal
        class="fixed inset-0 z-[1000] flex items-center justify-center bg-navy-dark/50 p-4" x-on:click.self="forms = false">
        <div role="dialog" aria-modal="true" aria-labelledby="order-forms-title" class="max-h-[85vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-[0_24px_60px_rgba(10,32,55,0.28)]">
            <div class="mb-4 flex items-start justify-between gap-3">
                <h3 id="order-forms-title" class="text-base font-bold text-[#12304f]">Order forms</h3>
                <button type="button" x-on:click="forms = false" aria-label="Close" class="rounded-lg p-1 text-[#5d6e7f] hover:bg-[#f4f7fb]">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                </button>
            </div>
            <div class="divide-y divide-[#eef2f6] rounded-xl border border-[#eef2f6]">
                @foreach($orders as $planOrder)
                @php
                    $formPackage = $planOrder->package ? str($planOrder->package->name)->replaceLast(' Compliance', '')->value() : 'Package';
                    $formAmount = (float) ($planOrder->original_price ?? 0);
                    $formDate = $planOrder->paid_at ?? $planOrder->created_at;
                @endphp
                <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" data-order-form-row>
                    <div>
                        <p class="text-sm font-semibold text-[#173045]">{{ $formPackage }}</p>
                        <p class="mt-0.5 text-xs text-[#5d6e7f]">${{ number_format($formAmount, $formAmount == floor($formAmount) ? 0 : 2) }} / {{ $planOrder->billing_cycle === BillingCycle::Annual ? 'year' : 'month' }}@if($formDate) · {{ $formDate->format('M j, Y') }}@endif</p>
                    </div>
                    <a href="{{ route('orders.order-form', $planOrder) }}" target="_blank" rel="noopener" data-order-form-download class="{{ $button }} gap-1.5 border-[#bfe6ef] bg-[#effafc] text-[#0e7490] hover:bg-[#dff3f8]">↓ Download order form</a>
                </div>
                @endforeach
            </div>
        </div>
    </div>
    @endif
    {{-- Payments log (moved from the dashboard's Payments tab) --}}
    <div x-show="payments" x-cloak x-transition.opacity.duration.150ms data-payments-modal
        class="fixed inset-0 z-[1000] flex items-center justify-center bg-navy-dark/50 p-4" x-on:click.self="payments = false">
        <div role="dialog" aria-modal="true" aria-labelledby="payments-title" class="max-h-[85vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-[0_24px_60px_rgba(10,32,55,0.28)]">
            <div class="mb-4 flex items-start justify-between gap-3">
                <h3 id="payments-title" class="text-base font-bold text-[#12304f]">Payments</h3>
                <button type="button" x-on:click="payments = false" aria-label="Close" class="rounded-lg p-1 text-[#5d6e7f] hover:bg-[#f4f7fb]">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
                </button>
            </div>
            <div class="divide-y divide-[#eef2f6] rounded-xl border border-[#eef2f6]">
                @forelse($account->orders()->filter(fn ($o) => $o->paid_at) as $payOrder)
                @php $summary = $payOrder->receiptSummary(); $amountPaid = $summary['total']; $isPaid = $summary['tone'] === 'paid'; @endphp
                <div class="flex items-center justify-between gap-3 px-4 py-3">
                    <p class="text-sm font-semibold text-[#173045]">{{ ($summary['date'] ?? $payOrder->paid_at)->format('M j, Y') }} · {{ $isPaid ? 'Initial payment' : 'Initial order' }}{{ $summary['partner'] ? " (with {$summary['partner']} invoice)" : '' }}{{ $payOrder->card_last_four && ! $summary['partner'] ? " (card ending {$payOrder->card_last_four})" : '' }}</p>
                    <div class="flex shrink-0 items-center gap-2">
                        <span class="text-sm font-semibold text-[#173045]">${{ number_format($amountPaid, $amountPaid == floor($amountPaid) ? 0 : 2) }}</span>
                        <span data-payment-status="{{ $isPaid ? 'paid' : 'pending' }}" class="inline-flex items-center rounded-full {{ $isPaid ? 'bg-[#d7f3ea] text-[#117a51]' : 'bg-[#fdf1d6] text-[#8a5a00]' }} px-2 py-0.5 text-[0.6rem] font-extrabold uppercase tracking-wider">{{ $isPaid ? 'Paid' : 'Pending' }}</span>
                        <a href="{{ route('orders.receipt', $payOrder) }}" target="_blank" rel="noopener" class="text-xs font-bold text-[#1a7aad] hover:underline">View Receipt</a>
                    </div>
                </div>
                @if($payOrder->next_bill_date && $payOrder->payment_status === PaymentStatus::Paid)
                @php $nextAmount = (float) ($payOrder->original_price ?? $payOrder->amount_paid); @endphp
                <div class="flex items-center justify-between gap-3 px-4 py-3">
                    <p class="text-sm font-semibold text-[#173045]">{{ $payOrder->next_bill_date->format('M j, Y') }} · Next {{ $payOrder->billing_cycle?->period() ?? 'monthly' }} charge</p>
                    <div class="flex shrink-0 items-center gap-2">
                        <span class="text-sm font-semibold text-[#173045]">${{ number_format($nextAmount, $nextAmount == floor($nextAmount) ? 0 : 2) }}</span>
                        <span class="inline-flex items-center rounded-full bg-[#edf2f7] px-2 py-0.5 text-[0.6rem] font-extrabold uppercase tracking-wider text-[#5d6e7f]">Scheduled</span>
                    </div>
                </div>
                @endif
                @empty
                <p class="px-4 py-3 text-sm italic text-[#5d6e7f]">No purchases yet.</p>
                @endforelse
            </div>
            <p class="mt-3 text-xs text-[#5d6e7f]">Want another compliance package for this practice? <a href="{{ route('home') }}#pricing" class="font-semibold text-[#1a7aad] hover:underline">View all packages &rarr;</a></p>
        </div>
    </div>
</section>
