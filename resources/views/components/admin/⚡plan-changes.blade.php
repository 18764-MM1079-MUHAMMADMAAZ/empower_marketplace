<?php

use App\Exports\RowsExport;
use App\Models\Account;
use App\Models\PlanChangeRequest;
use App\Services\PlanChangeApprovers;
use App\Services\PlanChangeTerms;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The approvers' queue of plan change requests (upgrades and downgrades from My Account > Plan): tiles,
 * filters, search and an Excel export. Each row opens the request.
 */
new class extends Component
{
    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $status = 'all';

    #[Url(as: 'type')]
    public string $type = 'all';

    #[Url(as: 'domain')]
    public string $domain = 'all';

    public function updated(string $property): void
    {
        if ($property === 'status' && ! in_array($this->status, ['all', ...$this->statuses()], true)) {
            $this->status = 'all';
        }
        if ($property === 'type' && ! in_array($this->type, ['all', 'upgrade', 'downgrade'], true)) {
            $this->type = 'all';
        }
        if ($property === 'domain' && ! in_array($this->domain, ['all', ...array_keys(Account::DOMAINS)], true)) {
            $this->domain = 'all';
        }
    }

    /** @return list<string> */
    private function statuses(): array
    {
        return ['pending', 'more_info', 'approved', 'done', 'rejected', 'cancelled'];
    }

    private function base()
    {
        return PlanChangeRequest::query()->whereNotNull('change_type');
    }

    /** @return array{pending: int, info: int, approved: int, scheduled: int} */
    #[Computed]
    public function tiles(): array
    {
        return [
            'pending' => $this->base()->where('status', PlanChangeRequest::PENDING)->count(),
            'info' => $this->base()->where('status', PlanChangeRequest::MORE_INFO)->count(),
            'approved' => $this->base()->whereIn('status', [PlanChangeRequest::APPROVED, PlanChangeRequest::DONE])->where('decided_at', '>=', now()->subDays(30))->count(),
            'scheduled' => $this->base()->where('status', PlanChangeRequest::APPROVED)->where('change_type', 'downgrade')->count(),
        ];
    }

    /** @return Collection<int, PlanChangeRequest> */
    #[Computed]
    public function requests(): Collection
    {
        $term = trim($this->search);

        return $this->base()->with(['account', 'from', 'to', 'requestedBy'])->withCount('approvals')
            ->when($this->status !== 'all', fn ($q) => $q->where('status', $this->status))
            ->when($this->type !== 'all', fn ($q) => $q->where('change_type', $this->type))
            ->when($this->domain !== 'all', fn ($q) => $q->whereHas('account', fn ($a) => $a->where('source', $this->domain)))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('account', fn ($a) => $a->where('name', 'like', "%{$term}%")->orWhere('pid', 'like', "%{$term}%")->orWhereHas('practices', fn ($p) => $p->where('be_id', 'like', "%{$term}%")))
                ->orWhereHas('requestedBy', fn ($u) => $u->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%"))))
            ->latest('id')->get();
    }

    #[Computed]
    public function canAct(): bool
    {
        return app(PlanChangeApprovers::class)->canAct(auth()->user());
    }

    public function export()
    {
        $rows = $this->requests->map(fn (PlanChangeRequest $r) => [
            $r->account->displayName(), $r->requestedBy?->name, $r->account->domainLabel(), $r->from?->name, $r->to->name, ucfirst($r->change_type),
            $r->effective_on?->format('Y-m-d'), $r->approvals_count.' of '.$r->approvalsNeeded(), $r->statusLabel(),
            $r->created_at->timezone('America/New_York')->format('Y-m-d H:i').' EST',
        ]);

        return Excel::download(new RowsExport(['Practice', 'Requested by', 'Domain', 'Current package', 'Requested package', 'Type', 'Takes effect', 'Approvals', 'Status', 'Requested'], $rows), 'plan-change-requests-'.now()->format('Y-m-d').'.xlsx');
    }
};
?>

<div class="space-y-4" data-plan-changes-page>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 data-tour="page-title" class="text-2xl font-bold text-navy">Plan Change Requests</h1>
            <p class="mt-1 text-sm text-empower-muted">Every upgrade and downgrade request from talkEHR, CareCloud and Marketplace practices. Nothing changes on an account until it is approved here.</p>
        </div>
        <a href="{{ route('admin.settings.approvers') }}" wire:navigate class="inline-flex h-10 items-center rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy hover:bg-page">Manage approvers</a>
    </div>

    @unless($this->canAct)
        <p class="rounded-xl border border-[#f1dfb4] bg-[#fffaf0] px-4 py-2.5 text-sm text-[#7a4d00]" data-read-only>You can read these requests, but only approvers can act on them.</p>
    @endunless

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach([['Pending approval', $this->tiles['pending'], 'pending'], ['Info requested', $this->tiles['info'], 'info'], ['Approved (30 days)', $this->tiles['approved'], 'approved'], ['Downgrades scheduled', $this->tiles['scheduled'], 'scheduled']] as [$label, $value, $key])
            <div class="rounded-2xl border border-empower-border bg-white px-4 py-3" data-tile="{{ $key }}">
                <p class="text-[0.7rem] font-extrabold uppercase tracking-wider text-empower-muted">{{ $label }}</p>
                <p class="mt-1 text-3xl font-bold text-navy">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    <div class="rounded-[1.25rem] border border-empower-border bg-white shadow-[0_18px_50px_rgba(10,32,55,0.08)]">
        <div class="flex flex-wrap items-center gap-2 p-4">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search practice or user" aria-label="Search practice or user" class="h-10 min-w-[14rem] flex-1 rounded-lg border border-[#cbd5e1] px-3 text-sm">
            <select wire:model.live="status" aria-label="Status" class="h-10 rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm">
                <option value="all">All statuses</option><option value="pending">Pending approval</option><option value="more_info">Info requested</option><option value="approved">Approved</option><option value="done">Applied</option><option value="rejected">Rejected</option><option value="cancelled">Cancelled</option>
            </select>
            <select wire:model.live="type" aria-label="Type" class="h-10 rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm">
                <option value="all">Upgrades and downgrades</option><option value="upgrade">Upgrades</option><option value="downgrade">Downgrades</option>
            </select>
            <select wire:model.live="domain" aria-label="Domain" class="h-10 rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm">
                <option value="all">All domains</option>
                @foreach(App\Models\Account::DOMAINS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <button type="button" wire:click="export" class="ml-auto h-10 rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy hover:bg-page">Export to Excel</button>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="border-y border-empower-border text-[0.68rem] font-extrabold uppercase tracking-wider text-empower-muted">
                        @foreach(['Practice / requested by', 'Domain', 'Change', 'Type', 'Takes effect if approved', 'Approvals', 'Status', 'Requested', ''] as $h)<th class="px-4 py-3">{{ $h }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse($this->requests as $r)
                        @php
                            [$sc, $sb] = $r->statusColors();
                            $custom = PlanChangeTerms::monthlyPrice($r->to) === null;
                        @endphp
                        <tr class="border-b border-[#eef2f6] align-top" data-request-row="{{ $r->id }}" data-status="{{ $r->status }}">
                            <td class="px-4 py-3"><a href="{{ route('admin.accounts.show', $r->account) }}" wire:navigate class="font-semibold text-navy hover:underline">{{ $r->account->displayName() }}</a><div class="text-xs text-empower-muted">{{ $r->requestedBy?->name }} ({{ $r->requestedBy?->is_practice_admin ? 'Practice administrator' : 'Team member' }})</div></td>
                            <td class="px-4 py-3"><span class="rounded-md bg-[#e8f1fa] px-2 py-1 text-xs font-bold text-[#12304f]">{{ $r->account->domainLabel() }}</span></td>
                            <td class="px-4 py-3">{{ $r->from?->name ? str_replace(' Compliance', '', $r->from->name) : '—' }} → {{ str_replace(' Compliance', '', $r->to->name) }}</td>
                            <td class="px-4 py-3"><span class="whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-bold" style="{{ $r->change_type === 'downgrade' ? 'background:#fdf1d6;color:#7a4d00' : 'background:#e4effa;color:#145a93' }}">{{ ucfirst($r->change_type) }}</span></td>
                            <td class="px-4 py-3">{{ $r->effectiveLabel() }}@if($custom) · custom quote @endif</td>
                            <td class="px-4 py-3" data-approvals>{{ $r->approvals_count }} of {{ $r->approvalsNeeded() }}</td>
                            <td class="px-4 py-3"><span class="whitespace-nowrap rounded-full px-2.5 py-1 text-xs font-bold" style="background:{{ $sb }};color:{{ $sc }}">{{ $r->statusLabel() }}</span></td>
                            <td class="px-4 py-3 text-empower-muted">{{ $r->created_at->timezone('America/New_York')->format('M j, Y') }}</td>
                            <td class="px-4 py-3"><a href="{{ route('admin.plan-changes.show', $r) }}" wire:navigate data-open-request class="inline-flex h-9 items-center rounded-lg border border-[#cbd5e1] bg-white px-4 text-sm font-semibold text-navy hover:bg-page">{{ $r->isOpen() && $this->canAct ? 'Review' : 'Open' }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-10 text-center text-empower-muted" data-empty>No plan change requests match.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <p class="text-sm text-empower-muted">The bell notification and the "Package changes waiting" counter on Accounts &amp; Users › Dashboard open this page.</p>
</div>
