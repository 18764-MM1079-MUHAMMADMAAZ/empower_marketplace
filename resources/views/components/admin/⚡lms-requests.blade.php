<?php

use App\Models\LmsAccessRequest;
use App\Models\LmsPractice;
use App\Services\LmsApprovals;
use App\Services\LmsOnboarding;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * v6 C3 "Empower team approves": requests from practices that have no LMS admin yet (BR-13),
 * grouped by practice with the admin invite's status and a resend button, and a flag on anyone
 * who isn't the practice's admin on record. Once a practice has an admin its requests move to
 * them (BR-14) and leave this page. Practices still without an admin after the invite show too.
 */
new class extends Component
{
    /** @return Collection<int, array{practice: LmsPractice, requests: Collection}> */
    #[Computed]
    public function practices(): Collection
    {
        $requests = app(LmsApprovals::class)->empowerQueue()->groupBy(fn (LmsAccessRequest $r) => $r->membership->lms_practice_id);

        // Invited (or flagged with no one to invite) and still without an admin.
        $invited = LmsPractice::where(fn ($q) => $q->whereNotNull('admin_invite_sent_at')->orWhereNotNull('admin_escalated_at'))
            ->whereNull('suspended_at')
            ->whereDoesntHave('memberships', fn ($q) => $q->where('manager_type', \App\Enums\LmsRole::MANAGER_COMPANY)->whereNull('suspended_at'))
            ->get()
            ->keyBy('id');

        $ids = $requests->keys()->merge($invited->keys())->unique();
        $practices = LmsPractice::whereIn('id', $ids)->get()->keyBy('id');

        return $ids
            ->map(fn ($id) => ['practice' => $practices[$id], 'requests' => $requests->get($id, collect())])
            // Day 14 first, then the oldest invite.
            ->sortBy(fn ($row) => [$row['practice']->admin_escalated_at ? 0 : 1, $row['practice']->admin_invite_sent_at?->timestamp ?? PHP_INT_MAX])
            ->values();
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
            $this->dispatch('toast', message: 'The Empower LMS didn\'t answer, so nothing changed: '.$e->getMessage(), type: 'error');

            return;
        }

        unset($this->practices);
        $this->dispatch('toast', message: "Approved {$request->access->label()} for {$request->membership->user->name}.", type: 'success');
    }

    public function decline(int $requestId, LmsApprovals $approvals): void
    {
        $request = $this->findRequest($requestId, $approvals);

        if ($request === null) {
            return;
        }

        $approvals->decline($request, auth()->user());
        unset($this->practices);
        $this->dispatch('toast', message: "Declined. {$request->membership->user->name} keeps their training courses.", type: 'success');
    }

    public function resendInvite(int $practiceId, LmsApprovals $approvals): void
    {
        $practice = LmsPractice::findOrFail($practiceId);

        if ($practice->hasAdmin()) {
            unset($this->practices);

            return;
        }

        $sent = $approvals->sendInvite($practice, reminder: $practice->admin_invite_sent_at !== null);
        unset($this->practices);

        $this->dispatch('toast', ...$sent
            ? ['message' => "Invite sent to {$approvals->inviteRecipient($practice)['email']}.", 'type' => 'success']
            : ['message' => 'There is no admin or practice email on record to send the invite to.', 'type' => 'error']);
    }

    private function findRequest(int $requestId, LmsApprovals $approvals): ?LmsAccessRequest
    {
        $request = LmsAccessRequest::with('membership.user', 'membership.lmsPractice')->find($requestId);

        if ($request === null || ! $request->isPending() || ! $approvals->canDecide(auth()->user(), $request)) {
            unset($this->practices);
            $this->dispatch('toast', message: 'This request was already handled, or the practice now has an admin who decides it.', type: 'error');

            return null;
        }

        return $request;
    }
};
?>

@php
$onboarding = app(LmsOnboarding::class);
$approvals = app(LmsApprovals::class);
$partners = ['talkehr' => 'talkEHR', 'cch' => 'CareCloud', 'marketplace' => 'Marketplace'];
@endphp

<div class="space-y-4">
    <div>
        <h1 data-tour="page-title" class="text-2xl font-bold text-navy">LMS Requests</h1>
        <p class="mt-1 text-sm text-empower-muted">Admin and reports requests from practices with no LMS admin yet. Check the requester's talkEHR or CareCloud role before approving. Once a practice has an admin, its requests move to them.</p>
    </div>

    @forelse($this->practices as $row)
    @php
        $practice = $row['practice'];
        $recipient = $approvals->inviteRecipient($practice);
    @endphp
    <section wire:key="practice-{{ $practice->id }}" data-lms-queue-practice="{{ $practice->id }}"
        class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] overflow-hidden">
        <div class="flex flex-wrap items-start justify-between gap-3 px-5 py-4 border-b border-empower-border">
            <div>
                <h2 class="font-bold text-navy">{{ $practice->name }}
                    <span class="ml-1 text-xs font-semibold text-empower-muted">{{ $practice->company_code }} · {{ $partners[$practice->source] ?? $practice->source }}</span>
                </h2>
                <p class="mt-1 text-xs text-empower-muted">
                    Admin on record: {{ collect([$practice->admin_on_record_name, $practice->admin_on_record_email])->filter()->implode(', ') ?: ($practice->source === 'marketplace' ? 'the practice owner' : 'not sent by the partner') }}
                </p>
                <p class="mt-1 text-xs" data-lms-invite-status>
                    @if($practice->admin_escalated_at)
                    <span class="rounded-full bg-red-50 px-2 py-0.5 font-bold text-red-700">{{ $practice->admin_invite_sent_at ? 'No admin after 14 days' : 'No email to invite an admin' }}: call the practice</span>
                    @endif
                    @if($practice->admin_invite_sent_at)
                    <span class="text-empower-muted">Invite sent {{ $practice->admin_invite_sent_at->format('M j, Y') }}{{ $practice->admin_invite_reminded_at ? ', resent '.$practice->admin_invite_reminded_at->format('M j, Y') : '' }}.</span>
                    @elseif(! $recipient)
                    <span class="font-semibold text-[#8a5a00]">No admin or practice email on record.</span>
                    @else
                    <span class="text-empower-muted">No invite sent yet.</span>
                    @endif
                </p>
            </div>
            @if($recipient)
            <button type="button" wire:click="resendInvite({{ $practice->id }})" wire:loading.attr="disabled" wire:target="resendInvite({{ $practice->id }})"
                class="rounded-lg border border-empower-border bg-white px-3.5 py-2 text-xs font-bold text-navy hover:bg-page disabled:opacity-50">
                {{ $practice->admin_invite_sent_at ? 'Resend invite' : 'Send invite' }}
            </button>
            @endif
        </div>

        @forelse($row['requests'] as $request)
        @php
            $member = $request->membership->user;
            $isAdminOnRecord = $onboarding->isAdminOnRecord($member, $practice);
        @endphp
        <div wire:key="request-{{ $request->id }}" data-lms-request="{{ $request->id }}" class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5 border-b border-empower-border last:border-b-0">
            <div class="min-w-0 text-sm">
                <p class="font-semibold text-navy">{{ $member->name }} <span class="font-normal text-empower-muted">· {{ $member->email }}</span>
                    @unless($isAdminOnRecord)
                    <span class="ml-1 rounded-full bg-[#fdf1d6] px-2 py-0.5 text-xs font-semibold text-[#8a5a00]" data-lms-not-admin-on-record>Not the admin on record</span>
                    @endunless
                </p>
                <p class="mt-0.5 text-empower-muted">
                    Asks for <strong class="text-empower-text">{{ Str::lower($request->access->label()) }}</strong> as {{ $request->membership->role->label() }}
                    · Source role: {{ collect([$member->title, $member->is_practice_admin ? 'practice admin in '.($partners[$practice->source] ?? 'the source') : null])->filter()->implode(', ') ?: 'not given' }}
                    · {{ $request->created_at->format('M j, Y') }}
                </p>
            </div>
            <div class="flex gap-2">
                <button type="button" wire:click="decline({{ $request->id }})" wire:loading.attr="disabled" wire:confirm="Decline {{ $request->access->label() }} for {{ $member->name }}?"
                    class="rounded-lg border border-empower-border bg-white px-4 py-2 text-xs font-bold text-empower-text hover:bg-page disabled:opacity-50">Decline</button>
                <button type="button" wire:click="approve({{ $request->id }})" wire:loading.attr="disabled"
                    class="rounded-lg bg-navy px-4 py-2 text-xs font-bold text-white hover:opacity-90 disabled:opacity-50">Approve</button>
            </div>
        </div>
        @empty
        <p class="px-5 py-3.5 text-sm text-empower-muted">No requests waiting. The practice still has no admin.</p>
        @endforelse
    </section>
    @empty
    <div class="bg-white border border-empower-border rounded-[1.25rem] px-5 py-8 text-center text-sm text-empower-muted">
        No requests waiting. Every practice on the LMS with requests has an admin.
    </div>
    @endforelse
</div>
