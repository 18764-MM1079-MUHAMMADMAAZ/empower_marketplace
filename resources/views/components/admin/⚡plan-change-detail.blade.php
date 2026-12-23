<?php

use App\Models\PlanChangeRequest;
use App\Services\PackageChangeOrders;
use App\Services\PlanChangeApprovers;
use App\Services\PlanChangeRequests;
use App\Services\PlanChangeTerms;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * One plan change request, for the approvers: the facts, the requested change with its prices and start
 * date, the client's agreement and note, the decision card (approve, request info, reject), and its history.
 */
new class extends Component
{
    public PlanChangeRequest $planChange;

    /** The comment typed in the decision card (and carried into the dialog). */
    public string $comment = '';

    /** The Reject / Request info dialog: '', 'more_info' or 'reject'. */
    public string $dialog = '';

    public bool $showHistory = false;

    public function mount(PlanChangeRequest $planChange): void
    {
        abort_unless($planChange->change_type, 404);

        $this->planChange = $planChange;

        if ($this->canAct) {
            app(PlanChangeRequests::class)->viewed($planChange, auth()->user());
        }
    }

    #[Computed]
    public function canAct(): bool
    {
        return app(PlanChangeApprovers::class)->canAct(auth()->user());
    }

    #[Computed]
    public function order()
    {
        return app(PackageChangeOrders::class)->currentOrder($this->planChange);
    }

    #[Computed]
    public function providers(): int
    {
        return max(1, (int) $this->planChange->account->practices()->get()->max('billable_providers_count'));
    }

    /** Current and requested price: monthly and total annual (null monthly = custom quote). */
    #[Computed]
    public function money(): array
    {
        $price = function ($package) {
            $monthly = $package ? PlanChangeTerms::monthlyPrice($package) : null;

            return ['monthly' => $monthly === null ? null : $monthly * $this->providers, 'unit' => $monthly, 'annual' => $monthly === null ? null : $monthly * $this->providers * 12];
        };

        $from = $price($this->planChange->from);
        $to = $price($this->planChange->to);
        $diff = $from['monthly'] !== null && $to['monthly'] !== null ? ['monthly' => $to['monthly'] - $from['monthly'], 'annual' => $to['annual'] - $from['annual']] : null;

        return compact('from', 'to', 'diff');
    }

    #[Computed]
    public function events()
    {
        return $this->planChange->events()->with('user')->get();
    }

    public function approve(): void
    {
        $this->decide('approve');
    }

    public function openDialog(string $type): void
    {
        abort_unless(in_array($type, ['more_info', 'reject'], true), 404);

        $this->resetErrorBag();
        $this->dialog = $type;
    }

    public function closeDialog(): void
    {
        $this->dialog = '';
        $this->resetErrorBag();
    }

    public function send(): void
    {
        $this->decide($this->dialog);
    }

    private function decide(string $decision): void
    {
        $this->resetErrorBag();

        try {
            app(PlanChangeRequests::class)->decide($this->planChange, $decision, $this->comment, auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'decision' ? 'comment' : $field, $messages[0]);
            }

            return;
        }

        $this->planChange->refresh();
        $this->dialog = '';
        $this->comment = '';
        $message = $this->planChange->isApproved() ? 'Approved. It starts on its date and the practice was told.' : ($decision === 'approve' ? 'Your approval is recorded. More approvals are needed.' : ['more_info' => 'The practice was asked for more information.', 'reject' => 'Rejected. The practice was told why.'][$decision]);
        $this->dispatch('toast', message: $message, type: 'success');
        unset($this->events);
    }

    public function cancelScheduled(): void
    {
        try {
            app(PlanChangeRequests::class)->cancelScheduled($this->planChange, auth()->user());
        } catch (ValidationException $e) {
            $this->dispatch('toast', message: collect($e->errors())->flatten()->first(), type: 'error');

            return;
        }

        $this->planChange->refresh();
        unset($this->events);
        $this->dispatch('toast', message: 'The scheduled change was cancelled and the practice was told.', type: 'success');
    }
};
?>

@php
    $r = $planChange;
    $a = $r->account;
    $order = $this->order;
    $est = fn ($d) => $d?->copy()->timezone('America/New_York')->format('M j, Y · g:i A T');
    $money = fn (?float $v) => $v === null ? 'custom quote' : '$'.number_format($v, $v == floor($v) ? 0 : 2);
    $signed = fn (float $v) => ($v < 0 ? '−' : '+').'$'.number_format(abs($v), 0);
    $m = $this->money;
    $approvers = app(PlanChangeApprovers::class)->list();
    $rule = app(PlanChangeApprovers::class)->rule();
    [$sc, $sb] = $r->statusColors();
    $open = $r->isOpen();
    $kind = ucfirst($r->change_type);
    $statusText = $r->isApproved() ? 'Approved · scheduled' : $r->statusLabel();
@endphp

<div class="space-y-4" data-plan-change-detail>
    <div>
        <a href="{{ route('admin.plan-changes') }}" wire:navigate class="text-sm font-semibold text-[#0b9ed0] hover:underline">← Plan Change Requests</a>
        <div class="mt-1 flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-3">
                <h1 data-tour="page-title" class="text-2xl font-bold text-navy">{{ $kind }} request · {{ $a->displayName() }}</h1>
                <span class="rounded-full px-3 py-1 text-xs font-bold" style="background:{{ $sb }};color:{{ $sc }}" data-request-status="{{ $r->status }}">{{ $statusText }}</span>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('admin.accounts.show', $a) }}" wire:navigate class="inline-flex h-10 items-center rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy hover:bg-page">Open account</a>
                @if($order)<a href="{{ route('admin.orders.order-form', $order) }}" target="_blank" rel="noopener" class="inline-flex h-10 items-center rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy hover:bg-page">View order form</a>@endif
            </div>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <div class="space-y-4">
            <section class="rounded-2xl border border-empower-border bg-white p-5">
                <dl class="grid grid-cols-2 gap-x-6 gap-y-4 text-sm sm:grid-cols-4">
                    @foreach([
                        ['Practice', $a->displayName()],
                        ['Domain', $a->domainLabel()],
                        ['Practice ID', $a->source === \App\Models\LmsPractice::SOURCE_CARECLOUD ? $a->displayPid() : ($a->external_practice_id ?: $a->pid)],
                        ['Billable providers', $this->providers],
                        ['Requested by', ($r->requestedBy?->name ?? '—').($r->requestedBy?->is_practice_admin ? ' · Practice administrator' : '')],
                        ['Requested on', $est($r->created_at)],
                        ['Subscribed on', $order?->created_at?->timezone('America/New_York')->format('M j, Y') ?? '—'],
                        ['Current term', $order ? $order->created_at->timezone('America/New_York')->format('M j, Y').' – '.PlanChangeTerms::renewalDate($order)->copy()->subDay()->format('M j, Y') : '—'],
                    ] as [$label, $value])
                        <div><dt class="text-[0.68rem] font-extrabold uppercase tracking-wider text-empower-muted">{{ $label }}</dt><dd class="mt-0.5 font-semibold text-[#173045]">{{ $value }}</dd></div>
                    @endforeach
                </dl>
            </section>

            <section class="rounded-2xl border border-empower-border bg-white p-5" data-requested-change>
                <div class="flex items-center justify-between"><h2 class="text-lg font-semibold text-navy">Requested change</h2><span class="rounded-full px-3 py-1 text-xs font-bold" style="{{ $r->change_type === 'downgrade' ? 'background:#fdf1d6;color:#7a4d00' : 'background:#e4effa;color:#145a93' }}">{{ $kind }}</span></div>
                <div class="mt-3 grid items-stretch gap-3 md:grid-cols-[1fr_auto_1fr_1fr]">
                    <div class="rounded-xl border border-[#e3e8ef] bg-[#f8fafc] p-3"><p class="text-[0.68rem] font-extrabold uppercase tracking-wider text-empower-muted">Current</p><p class="mt-1 text-lg font-bold text-navy">{{ $r->from?->name ?? 'No plan' }}</p><p class="text-sm text-[#5d6e7f]" data-current-price>@if($m['from']['unit'] !== null){{ $this->providers }} × {{ $money($m['from']['unit']) }} = {{ $money($m['from']['monthly']) }} / month @else custom quote @endif</p>@if($m['from']['annual'] !== null)<p class="text-sm font-semibold text-[#334155]">Total annual: {{ $money($m['from']['annual']) }}</p>@endif</div>
                    <div class="hidden items-center text-xl text-[#5d6e7f] md:flex">→</div>
                    <div class="rounded-xl border border-[#f1dfb4] bg-[#fffaf0] p-3"><p class="text-[0.68rem] font-extrabold uppercase tracking-wider text-[#7a4d00]">Requested</p><p class="mt-1 text-lg font-bold text-navy">{{ $r->to->name }}</p><p class="text-sm text-[#5d6e7f]" data-requested-price>@if($m['to']['unit'] !== null){{ $this->providers }} × {{ $money($m['to']['unit']) }} = {{ $money($m['to']['monthly']) }} / month @else custom quote @endif</p>@if($m['to']['annual'] !== null)<p class="text-sm font-semibold text-[#334155]">Total annual: {{ $money($m['to']['annual']) }}</p>@endif</div>
                    <div class="rounded-xl border border-[#bcd3ec] bg-[#e8f1fa] p-3"><p class="text-[0.68rem] font-extrabold uppercase tracking-wider text-[#145a93]">Takes effect if approved</p><p class="mt-1 text-lg font-bold text-navy" data-effective-on>{{ $r->effective_on?->format('M j, Y') ?? '—' }}</p><p class="text-sm text-[#145a93]">{{ $r->change_type === 'downgrade' ? 'At renewal' : 'Next monthly subscription date' }}@if($m['diff']) · <span data-difference>{{ $signed($m['diff']['monthly']) }} / month</span><br><span class="font-semibold">{{ $signed($m['diff']['annual']) }} / year</span>@else · custom quote @endif</p></div>
                </div>
            </section>

            <div class="grid gap-4 md:grid-cols-2">
                <section class="rounded-2xl border border-empower-border bg-white p-4 text-sm" data-agreement>
                    <p class="font-semibold text-navy">@if($r->terms_accepted_at)✓ Client agreed to {{ $r->change_type }} terms ({{ $r->terms_version }})@else No agreement was recorded @endif</p>
                    @if($r->terms_accepted_at)
                        <p class="mt-1 text-[#5d6e7f]">{{ $r->requestedBy?->name }} · {{ $est($r->terms_accepted_at) }} · {{ \App\Services\ClientActivity::device($r->terms_accepted_user_agent) }} · IP {{ $r->terms_accepted_ip }}</p>
                        <p class="mt-1 text-[#5d6e7f]">{{ $r->change_type === 'downgrade' ? 'Stays on '.$r->from?->name.' until renewal; no refund or credit for the current term.' : 'Starts on the next monthly subscription date; no refund, credit or pro-rata.' }}</p>
                    @endif
                </section>
                <section class="rounded-2xl border border-empower-border bg-white p-4 text-sm" data-client-note>
                    <p class="flex justify-between text-[0.68rem] font-extrabold uppercase tracking-wider text-empower-muted"><span>Client note</span><span class="font-semibold normal-case tracking-normal">{{ $est($r->created_at) }}</span></p>
                    @if(filled($r->note))
                        <p class="mt-1 text-base text-[#173045]">“{{ $r->note }}”</p>
                        <p class="mt-1 text-[#5d6e7f]">{{ $r->requestedBy?->name }}{{ $r->requestedBy?->is_practice_admin ? ' · Practice administrator' : '' }}</p>
                    @else
                        <p class="mt-1 text-[#5d6e7f]">No note.</p>
                    @endif
                </section>
            </div>
        </div>

        <div class="space-y-4">
            <section class="rounded-2xl border border-empower-border bg-white p-5" data-decision-card>
                <div class="flex items-baseline justify-between"><h2 class="text-lg font-semibold text-navy">Decision</h2><span class="text-xs text-empower-muted" data-rule>Rule: {{ strtolower(\App\Services\PlanChangeApprovers::RULES[$rule][0]) }}@if($r->approvalsNeeded() > 1) · {{ $r->approvals()->count() }} of {{ $r->approvalsNeeded() }}@endif</span></div>
                <ul class="mt-3 space-y-2 text-sm">
                    @forelse($approvers as $ap)
                        @php $done = $r->approvals->firstWhere('user_id', $ap->user_id); @endphp
                        <li class="flex items-center justify-between gap-2" data-approver="{{ $ap->user_id }}"><span class="font-semibold text-[#173045]">{{ $ap->user->name }}</span>
                            @if($done)<span class="rounded-full bg-[#e3f4ea] px-2.5 py-0.5 text-xs font-bold text-[#146c43]">Approved · {{ $done->created_at->timezone('America/New_York')->format('M j, g:i A') }}</span>
                            @elseif($open)<span class="text-xs text-empower-muted">Can decide</span>
                            @else<span class="text-xs text-empower-muted">No action needed</span>@endif</li>
                    @empty
                        <li class="text-xs text-empower-muted">No approvers are set up yet, so any staff admin can decide. Add approvers in Settings › Approvers.</li>
                    @endforelse
                </ul>

                @if($open && $this->canAct)
                    <label for="pc-comment" class="mt-4 block text-sm font-semibold text-[#173045]">Comment to the practice</label>
                    <p class="text-xs text-empower-muted">Required for Reject and Request info</p>
                    <textarea id="pc-comment" wire:model="comment" rows="4" maxlength="1000" class="mt-1 w-full rounded-lg border border-[#cbd5e1] px-3 py-2 text-sm"></textarea>
                    @if(! $dialog)@error('comment')<p class="mt-1 text-xs text-[#b42318]" data-decision-error>{{ $message }}</p>@enderror @endif
                    <button type="button" wire:click="approve" wire:loading.attr="disabled" data-decide="approve" class="mt-3 h-11 w-full rounded-lg bg-navy text-sm font-bold text-white hover:bg-navy-dark">Approve</button>
                    <div class="mt-2 grid grid-cols-2 gap-2">
                        <button type="button" wire:click="openDialog('more_info')" data-decide="more_info" class="h-10 rounded-lg border border-[#cbd5e1] bg-white text-sm font-semibold text-navy hover:bg-page">Request info</button>
                        <button type="button" wire:click="openDialog('reject')" data-decide="reject" class="h-10 rounded-lg border border-[#f0b7b0] bg-white text-sm font-semibold text-[#b42318] hover:bg-[#fff5f4]">Reject</button>
                    </div>
                    <p class="mt-3 text-xs text-empower-muted">Approve schedules the {{ $r->change_type }} for {{ $r->effective_on?->format('M j, Y') }} and emails the practice. Plan and invoice do not change before then.</p>
                @elseif($open)
                    <p class="mt-4 rounded-lg bg-[#f4f7fb] px-3 py-2 text-xs text-empower-muted" data-read-only>Only approvers can act on this request.</p>
                @endif

                @if($r->isApproved())
                    <div class="mt-4 rounded-xl border border-[#bcd3ec] bg-[#e8f1fa] p-3 text-sm text-[#145a93]" data-scheduled>
                        <p class="font-bold">{{ $kind }} scheduled for {{ $r->effective_on?->format('M j, Y') }}.</p>
                        <p>{{ $r->from?->name }} stays active and billed until then.@if($r->decided_at) Practice emailed on {{ $r->decided_at->timezone('America/New_York')->format('M j, Y') }}.@endif</p>
                    </div>
                    @if($this->canAct)<button type="button" wire:click="cancelScheduled" wire:confirm="Cancel this scheduled {{ $r->change_type }}? The practice is told and stays on {{ $r->from?->name }}." data-cancel-scheduled class="mt-3 h-10 rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy hover:bg-page">Cancel scheduled {{ $r->change_type }}</button>@endif
                @elseif(in_array($r->status, [\App\Models\PlanChangeRequest::REJECTED, \App\Models\PlanChangeRequest::MORE_INFO], true) && filled($r->admin_comment))
                    <div class="mt-4 rounded-xl border border-[#e3e8ef] bg-[#f8fafc] p-3 text-sm text-[#334155]" data-decision-comment><p class="font-bold">{{ $r->status === 'rejected' ? 'Rejected' : 'Waiting for the practice' }}</p><p>“{{ $r->admin_comment }}”</p></div>
                @elseif($r->status === \App\Models\PlanChangeRequest::DONE)
                    <p class="mt-4 rounded-xl bg-[#e3f4ea] px-3 py-2 text-sm text-[#146c43]">The {{ $r->change_type }} started. The account is now on {{ $r->to->name }}.</p>
                @endif
            </section>

            <section class="rounded-2xl border border-empower-border bg-white p-5" data-history>
                <h2 class="text-lg font-semibold text-navy">History</h2>
                <ul class="mt-2 space-y-2 text-sm">
                    @foreach($this->events->take(3) as $e)
                        <li data-history-item><p class="font-semibold text-[#173045]">{{ $est($e->created_at) }} · {{ $e->actor() }}</p><p class="text-[#5d6e7f]">{{ $e->message }}</p></li>
                    @endforeach
                </ul>
                <button type="button" wire:click="$set('showHistory', true)" data-full-history class="mt-2 text-sm font-semibold text-[#0b9ed0] hover:underline">View full history ({{ $this->events->count() }})</button>
            </section>
        </div>
    </div>

    @if($dialog)
        <div class="fixed inset-0 z-[1000] flex items-center justify-center bg-navy-dark/50 p-4" data-decision-dialog="{{ $dialog }}" x-data x-on:keydown.escape.window="$wire.closeDialog()">
            <div role="dialog" aria-modal="true" aria-labelledby="dd-t" class="w-full max-w-xl rounded-2xl bg-white p-6 shadow-[0_24px_60px_rgba(10,32,55,0.28)]">
                <h2 id="dd-t" class="text-xl font-bold text-navy">Reject or ask for more information</h2>
                <div class="mt-3 grid grid-cols-2 gap-2">
                    @foreach(['more_info' => 'Request info', 'reject' => 'Reject'] as $key => $label)
                        <button type="button" wire:click="openDialog('{{ $key }}')" class="h-11 rounded-lg border text-sm font-semibold {{ $dialog === $key ? 'border-navy bg-[#eef3fb] text-navy' : 'border-[#cbd5e1] bg-white text-[#173045]' }}">{{ $label }}</button>
                    @endforeach
                </div>
                <label for="dd-c" class="mt-4 block text-sm font-semibold text-[#173045]">Comment to the practice (required)</label>
                <textarea id="dd-c" wire:model="comment" rows="4" maxlength="1000" class="mt-1 w-full rounded-lg border border-[#cbd5e1] px-3 py-2 text-sm"></textarea>
                @error('comment')<p class="mt-1 text-xs text-[#b42318]" data-decision-error>{{ $message }}</p>@enderror
                <p class="mt-2 text-sm text-empower-muted">{{ $dialog === 'reject' ? 'Rejecting closes the request. The practice sees your comment on its Plan card and gets an email.' : 'The request stays open with status Info requested. The practice sees your comment on its Plan card and gets an email.' }}</p>
                <div class="mt-4 flex justify-end gap-2"><button type="button" wire:click="closeDialog" class="h-10 rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy">Cancel</button><button type="button" wire:click="send" data-decision-send class="h-10 rounded-lg bg-navy px-5 text-sm font-bold text-white">Send</button></div>
            </div>
        </div>
    @endif

    @if($showHistory)
        <div class="fixed inset-0 z-[1000] flex items-center justify-center bg-navy-dark/50 p-4" data-history-dialog x-data x-on:keydown.escape.window="$wire.set('showHistory', false)" x-on:click.self="$wire.set('showHistory', false)">
            <div role="dialog" aria-modal="true" aria-labelledby="hd-t" class="max-h-[85vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-[0_24px_60px_rgba(10,32,55,0.28)]">
                <div class="flex items-center justify-between"><h2 id="hd-t" class="text-xl font-bold text-navy">Request history · {{ $a->displayName() }}</h2><button type="button" wire:click="$set('showHistory', false)" aria-label="Close" data-history-close class="h-10 w-10 rounded-lg border border-[#cbd5e1] text-lg font-bold">×</button></div>
                <ul class="mt-4 space-y-3 border-t border-empower-border pt-4 text-sm">
                    @foreach($this->events as $e)
                        <li data-history-full-item><p class="font-semibold text-[#173045]">{{ $est($e->created_at) }} · {{ $e->actor() }}</p><p class="text-[#5d6e7f]">{{ $e->message }}</p></li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
