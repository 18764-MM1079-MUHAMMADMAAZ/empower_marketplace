<?php

use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Models\LmsAccessRequest;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Services\LmsApprovals;
use App\Services\LmsOnboarding;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * v6 C1 "Practice admin approves access": the practice admin sees everyone at the practice on the
 * Empower LMS, including people whose access ended (records kept), and approves or declines
 * requests for admin and reports access (PF-01 steps 11-12).
 */
new class extends Component
{
    public function mount(): void
    {
        if (! $this->practice || ! app(LmsOnboarding::class)->membershipFor(auth()->user(), $this->practice)?->isPracticeAdmin()) {
            $this->redirect(route('lms.launch'));
        }
    }

    #[Computed]
    public function practice(): ?LmsPractice
    {
        return app(LmsOnboarding::class)->practiceFor(auth()->user());
    }

    #[Computed]
    public function members(): Collection
    {
        return $this->practice->memberships()
            ->with(['user', 'accessRequests' => fn ($q) => $q->where('status', LmsAccessRequestStatus::Pending)])
            ->get()
            ->sortBy(fn (LmsMembership $m) => [$this->statusOf($m) === 'Access ended' ? 1 : 0, strtolower($m->displayName())])
            ->values();
    }

    #[Computed]
    public function pending(): Collection
    {
        return $this->members->flatMap->accessRequests->sortBy('created_at')->values();
    }

    public function statusOf(LmsMembership $membership): string
    {
        return match (true) {
            $membership->user === null || ! $membership->user->is_active => 'Access ended',
            $this->practice->isSuspended() => 'Subscription ended',
            $membership->suspended_at !== null || $membership->user->lms_suspended_at !== null => 'Access ended',
            $membership->joined_at === null => 'Setting up',
            default => 'Active',
        };
    }

    public function rightsOf(LmsMembership $membership): string
    {
        return match ($membership->manager_type) {
            LmsRole::MANAGER_COMPANY => 'Practice admin',
            LmsRole::MANAGER_REPORTER => 'Training reports',
            default => 'Learner',
        };
    }

    public function approve(int $requestId, LmsApprovals $approvals): void
    {
        $request = $this->findRequest($requestId, $approvals);

        if ($request === null) {
            return;
        }

        try {
            $approvals->approve($request, auth()->user());
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', message: 'The Empower LMS didn\'t answer, so nothing changed. Please try again in a minute.', type: 'error');

            return;
        }

        $this->refresh();
        $this->dispatch('toast', message: "Approved {$request->access->label()} for {$request->membership->user->name}.", type: 'success');
    }

    public function decline(int $requestId, LmsApprovals $approvals): void
    {
        $request = $this->findRequest($requestId, $approvals);

        if ($request === null) {
            return;
        }

        $approvals->decline($request, auth()->user());
        $this->refresh();
        $this->dispatch('toast', message: "Declined. {$request->membership->user->name} keeps their training courses.", type: 'success');
    }

    private function findRequest(int $requestId, LmsApprovals $approvals): ?LmsAccessRequest
    {
        $request = LmsAccessRequest::with('membership.user', 'membership.lmsPractice')->find($requestId);

        if ($request === null || ! $request->isPending() || $request->membership->lms_practice_id !== $this->practice?->id
            || ! $approvals->canDecide(auth()->user(), $request)) {
            $this->dispatch('toast', message: 'This request was already handled.', type: 'error');
            $this->refresh();

            return null;
        }

        return $request;
    }

    private function refresh(): void
    {
        unset($this->members, $this->pending);
    }
};
?>

@php
$practice = $this->practice;
$partner = match ($practice?->source) { 'talkehr' => 'talkEHR', 'cch' => 'CareCloud', default => null };
@endphp

<div class="max-w-5xl mx-auto px-4 sm:px-6 py-8 sm:py-10">
    @if($practice)
    @if(session('status'))
    <div class="mb-5 rounded-xl border border-[#bfe5d4] bg-[#dff7f0] px-4 py-3 text-sm font-semibold text-[#0f7a4f]" role="status">{{ session('status') }}</div>
    @endif
    @if(session('error'))
    <div class="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-700" role="alert">{{ session('error') }}</div>
    @endif

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.12em] text-accent-dark">Practice admin</p>
            <h1 class="mt-2 text-2xl sm:text-3xl font-bold text-navy">{{ $practice->name }} on Empower LMS</h1>
            <p class="mt-1 text-sm text-empower-muted">
                {{ collect([$partner ? "{$partner} practice ID {$practice->external_practice_id}" : null, $this->members->count().' '.Str::plural('person', $this->members->count())])->filter()->implode(' · ') }}
            </p>
        </div>
        <a href="{{ route('lms.launch') }}" target="_blank" rel="noopener"
            class="inline-flex items-center gap-1.5 rounded-lg bg-navy px-4 py-2.5 text-sm font-bold text-white hover:opacity-90">Go to LMS</a>
    </div>

    {{-- Requests waiting on this admin --}}
    <section class="mt-6 rounded-2xl border border-empower-border bg-white p-5 sm:p-6" data-lms-pending>
        <h2 class="text-lg font-bold text-navy">Access requests</h2>
        @forelse($this->pending as $request)
        @php($member = $request->membership->user)
        <div wire:key="request-{{ $request->id }}" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-empower-border px-4 py-3.5" data-lms-request="{{ $request->id }}">
            <div class="min-w-0">
                <p class="font-semibold text-navy">{{ $member->name }} <span class="font-normal text-empower-muted">· {{ $member->email }}</span></p>
                <p class="mt-0.5 text-sm text-empower-muted">
                    Picked <strong class="text-empower-text">{{ $request->membership->role->label() }}</strong> and asks for
                    <strong class="text-empower-text">{{ Str::lower($request->access->label()) }}</strong> · {{ $request->created_at->format('M j, Y') }}
                </p>
                <p class="mt-0.5 text-xs text-empower-muted">Their training courses are already assigned. Declining keeps them.</p>
            </div>
            <div class="flex gap-2">
                <button type="button" wire:click="decline({{ $request->id }})" wire:loading.attr="disabled" wire:confirm="Decline {{ $request->access->label() }} for {{ $member->name }}?"
                    class="rounded-lg border border-empower-border bg-white px-4 py-2 text-xs font-bold text-empower-text hover:bg-page disabled:opacity-50">Decline</button>
                <button type="button" wire:click="approve({{ $request->id }})" wire:loading.attr="disabled"
                    class="rounded-lg bg-navy px-4 py-2 text-xs font-bold text-white hover:opacity-90 disabled:opacity-50">
                    <span wire:loading.remove wire:target="approve({{ $request->id }})">Approve</span>
                    <span wire:loading wire:target="approve({{ $request->id }})">Approving&hellip;</span>
                </button>
            </div>
        </div>
        @empty
        <p class="mt-2 text-sm text-empower-muted">No requests waiting. When someone picks Admin or Office Manager, their request shows here.</p>
        @endforelse
    </section>

    {{-- Everyone at the practice --}}
    <section class="mt-5 rounded-2xl border border-empower-border bg-white overflow-hidden">
        <h2 class="px-5 sm:px-6 pt-5 text-lg font-bold text-navy">Your team</h2>
        <div class="mt-3 overflow-x-auto">
            <table class="w-full min-w-[640px] text-sm" data-lms-team>
                <thead>
                    <tr class="bg-page text-left text-xs font-extrabold uppercase tracking-wider text-empower-muted">
                        <th class="px-5 py-3">Name</th>
                        <th class="px-5 py-3">Role</th>
                        <th class="px-5 py-3">Access</th>
                        <th class="px-5 py-3">Status</th>
                        <th class="px-5 py-3">Joined</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-empower-border">
                    @foreach($this->members as $membership)
                    @php($status = $this->statusOf($membership))
                    <tr wire:key="member-{{ $membership->id }}" class="{{ $status === 'Access ended' ? 'text-empower-muted' : '' }}">
                        <td class="px-5 py-3">
                            <div class="font-semibold {{ $status === 'Access ended' ? '' : 'text-navy' }}">{{ $membership->displayName() }}@if($membership->user_id === auth()->id()) <span class="text-xs font-normal text-empower-muted">(you)</span>@endif</div>
                            <div class="text-xs text-empower-muted">{{ $membership->displayEmail() }}</div>
                        </td>
                        <td class="px-5 py-3">{{ $membership->role->label() }}</td>
                        <td class="px-5 py-3">
                            {{ $this->rightsOf($membership) }}
                            @if($membership->accessRequests->isNotEmpty())
                            <span class="ml-1 rounded-full bg-[#fdf1d6] px-2 py-0.5 text-xs font-semibold text-[#8a5a00]">Request pending</span>
                            @endif
                        </td>
                        <td class="px-5 py-3">
                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-bold {{ match($status) {
                                'Active' => 'bg-[#dff7f0] text-[#0f7a4f]',
                                'Setting up' => 'bg-[#e6f3fb] text-[#087fa9]',
                                default => 'bg-[#eef1f5] text-[#5f6b7a]',
                            } }}">{{ $status }}</span>
                            @if($status !== 'Active' && $status !== 'Setting up')
                            <div class="mt-1 text-xs">Training records kept</div>
                            @endif
                        </td>
                        <td class="px-5 py-3 whitespace-nowrap">{{ $membership->joined_at?->format('M j, Y') ?? '—' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
</div>
