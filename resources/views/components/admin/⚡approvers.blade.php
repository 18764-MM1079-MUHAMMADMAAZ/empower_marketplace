<?php

use App\Services\PlanChangeApprovers;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/** Settings > Approvers: who can decide on plan change requests, and how many of them must approve. */
new class extends Component
{
    public string $newApprover = '';

    public string $rule = 'any';

    public function mount(): void
    {
        $this->rule = app(PlanChangeApprovers::class)->rule();
    }

    public function add(PlanChangeApprovers $approvers): void
    {
        $this->resetErrorBag();

        try {
            $approvers->add((int) $this->newApprover, auth()->user());
        } catch (ValidationException $e) {
            $this->addError('newApprover', $e->errors()['approver'][0]);

            return;
        }

        $this->newApprover = '';
        $this->dispatch('toast', message: 'Approver added.', type: 'success');
    }

    public function remove(int $approverId, PlanChangeApprovers $approvers): void
    {
        $approvers->remove($approverId, auth()->user());
        $this->dispatch('toast', message: 'Approver removed.', type: 'success');
    }

    public function saveRule(PlanChangeApprovers $approvers): void
    {
        try {
            $approvers->setRule($this->rule, auth()->user());
        } catch (ValidationException $e) {
            $this->addError('rule', $e->errors()['rule'][0]);

            return;
        }

        $this->dispatch('toast', message: 'Approval rule saved. It applies to new requests.', type: 'success');
    }
};
?>

@php $service = app(PlanChangeApprovers::class); $list = $service->list(); @endphp

<div class="space-y-4" data-approvers-page>
    <div>
        <h1 data-tour="page-title" class="text-2xl font-bold text-navy">Approvers</h1>
        <p class="mt-1 text-sm text-empower-muted">Who can approve, reject or ask for more information on plan change requests. Only Staff admin (Empower team) users can be added.</p>
    </div>

    <section class="rounded-[1.25rem] border border-empower-border bg-white shadow-[0_18px_50px_rgba(10,32,55,0.08)]">
        <div class="p-4">
            <label for="ap-new" class="text-sm font-semibold text-[#173045]">Add approver</label>
            <form wire:submit="add" class="mt-1 flex flex-wrap items-center gap-2">
                <select id="ap-new" wire:model="newApprover" class="h-10 min-w-[18rem] rounded-lg border border-[#cbd5e1] bg-white px-3 text-sm">
                    <option value="">Choose a Staff admin user…</option>
                    @foreach($service->candidates() as $u)<option value="{{ $u->id }}">{{ $u->name }} · Staff admin ({{ $u->email }})</option>@endforeach
                </select>
                <button type="submit" data-add-approver class="h-10 rounded-lg bg-navy px-5 text-sm font-bold text-white">Add</button>
            </form>
            @error('newApprover')<p class="mt-1 text-xs text-[#b42318]">{{ $message }}</p>@enderror
            @unless($list->isNotEmpty())<p class="mt-2 text-xs text-empower-muted">No approvers yet, so any staff admin can decide on requests until you add some.</p>@endunless
        </div>
        <table class="w-full text-left text-sm">
            <thead><tr class="border-y border-empower-border text-[0.68rem] font-extrabold uppercase tracking-wider text-empower-muted"><th class="px-4 py-3">Approver</th><th class="px-4 py-3">Role</th><th class="px-4 py-3">Approves</th><th class="px-4 py-3">Added</th><th></th></tr></thead>
            <tbody>
                @foreach($list as $ap)
                    <tr class="border-b border-[#eef2f6]" data-approver-row="{{ $ap->id }}">
                        <td class="px-4 py-3 font-semibold text-navy">{{ $ap->user->name }}</td>
                        <td class="px-4 py-3 text-empower-muted">Staff admin (Empower team)</td>
                        <td class="px-4 py-3">Plan changes</td>
                        <td class="px-4 py-3 text-empower-muted">{{ $ap->created_at->timezone('America/New_York')->format('M j, Y') }}</td>
                        <td class="px-4 py-3 text-right"><button type="button" wire:click="remove({{ $ap->id }})" wire:confirm="Remove {{ $ap->user->name }} as an approver?" data-remove-approver class="h-9 rounded-lg border border-[#f0b7b0] bg-white px-4 text-sm font-semibold text-[#b42318] hover:bg-[#fff5f4]">Remove</button></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>

    <section class="rounded-[1.25rem] border border-empower-border bg-white p-5 shadow-[0_18px_50px_rgba(10,32,55,0.08)]">
        <h2 class="text-lg font-semibold text-navy">Approval rule</h2>
        <div class="mt-3 grid gap-3 md:grid-cols-3">
            @foreach(\App\Services\PlanChangeApprovers::RULES as $key => [$label, $hint])
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 {{ $rule === $key ? 'border-[#1a6fb5] bg-[#f4f8fd]' : 'border-[#e3e8ef]' }}">
                    <input type="radio" wire:model.live="rule" value="{{ $key }}" class="mt-1" data-rule-option="{{ $key }}">
                    <span><b class="block text-[#173045]">{{ $label }}</b><span class="text-sm text-empower-muted">{{ $hint }}</span></span>
                </label>
            @endforeach
        </div>
        <p class="mt-3 text-sm text-empower-muted">Every add, remove and rule change is written to the Activity Log with the name of the person who made it. A new rule applies to requests made after it is saved. Refunds stay outside the portal.</p>
        <button type="button" wire:click="saveRule" data-save-rule class="mt-3 h-10 rounded-lg bg-navy px-5 text-sm font-bold text-white">Save rule</button>
    </section>
</div>
