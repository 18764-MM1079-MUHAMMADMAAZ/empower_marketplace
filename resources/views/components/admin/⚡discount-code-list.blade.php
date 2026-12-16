<?php

use App\Enums\DiscountType;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\DiscountCode;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

new class extends Component
{
    /** 'all' or one domain key (talkehr | cch | marketplace). */
    #[Url(as: 'domain')]
    public string $domain = 'all';

    #[Computed]
    public function discountCodes(): Collection
    {
        return DiscountCode::query()
            ->when(array_key_exists($this->domain, Account::DOMAINS), fn ($q) => $q->where('source', $this->domain))
            ->latest()
            ->get();
    }

    /** @return array<string, int> codes per domain, for the filter tabs */
    #[Computed]
    public function domainCounts(): array
    {
        return DiscountCode::query()->selectRaw('source, count(*) as total')->groupBy('source')->pluck('total', 'source')->all();
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function statusFor(DiscountCode $discountCode): array
    {
        return match (true) {
            ! $discountCode->is_active => ['Inactive', 'bg-[#edf2f7] text-empower-muted'],
            $discountCode->isExpired() => ['Expired', 'bg-red-50 text-red-700'],
            $discountCode->hasReachedUsageLimit() => ['Limit Reached', 'bg-[#fdf3e0] text-[#9a6700]'],
            // Enabled but its "Valid From" date hasn't begun yet: customers can't use it.
            $discountCode->hasNotStarted() => ['Scheduled', 'bg-[#e8f1fb] text-[#1a5a96]'],
            default => ['Active', 'bg-[#dff7f0] text-[#0f7a4f]'],
        };
    }

    public function toggleActive(int $discountCodeId): void
    {
        $discountCode = DiscountCode::findOrFail($discountCodeId);
        $discountCode->update(['is_active' => ! $discountCode->is_active]);

        ActivityLog::record(
            $discountCode->is_active ? 'discount_code.activated' : 'discount_code.deactivated',
            "{$discountCode->code} was ".($discountCode->is_active ? 'activated' : 'deactivated').'.',
            user: auth()->user(),
            subject: $discountCode,
        );

        unset($this->discountCodes);

        $this->dispatch('toast', message: "{$discountCode->code} ".($discountCode->is_active ? 'activated' : 'deactivated').'.', type: 'success');
    }

    public function delete(int $discountCodeId): void
    {
        $discountCode = DiscountCode::findOrFail($discountCodeId);
        $code = $discountCode->code;
        $discountCode->delete();

        ActivityLog::record('discount_code.deleted', "{$code} was deleted.", user: auth()->user());

        unset($this->discountCodes);

        $this->dispatch('toast', message: "{$code} deleted.", type: 'success');
    }
};
?>

<div class="space-y-4" x-data="{ confirmId: null, confirmLabel: '' }">
    <div class="flex justify-between items-center">
        <h1 data-tour="page-title" class="text-2xl font-bold text-navy">Discount Codes</h1>
        <a data-tour="new" href="{{ route('admin.discount-codes.create') }}" wire:navigate
            class="inline-flex items-center gap-1 rounded-lg bg-[#2299dd] px-4 py-2 text-xs font-bold text-white hover:bg-[#087fa9] transition-colors">
            + New Discount Code
        </a>
    </div>

    <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Domain" data-domain-filter>
        @foreach(['all' => 'All domains'] + Account::DOMAINS as $key => $label)
        <button type="button" wire:click="$set('domain', '{{ $key }}')"
            class="rounded-full border px-3.5 py-1.5 text-xs font-bold transition-colors {{ $domain === $key ? 'border-navy bg-navy text-white' : 'border-empower-border bg-white text-empower-muted hover:bg-page' }}">
            {{ $label }} <span class="opacity-70">{{ $key === 'all' ? array_sum($this->domainCounts) : ($this->domainCounts[$key] ?? 0) }}</span>
        </button>
        @endforeach
    </div>

    <div class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] overflow-hidden">
        <div class="w-full overflow-x-auto">
            <table data-tour="table" class="w-full min-w-[820px] text-sm">
            <thead>
                <tr class="bg-page text-left text-xs font-extrabold uppercase tracking-wider text-empower-muted">
                    <th class="px-5 py-3">Code</th>
                    <th class="px-5 py-3">Domain</th>
                    <th class="px-5 py-3">Type</th>
                    <th class="px-5 py-3">Value</th>
                    <th class="px-5 py-3">Expires</th>
                    <th class="px-5 py-3">Used</th>
                    <th class="px-5 py-3">Status</th>
                    <th class="px-5 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-empower-border">
                @forelse($this->discountCodes as $discountCode)
                    @php [$statusLabel, $statusClasses] = $this->statusFor($discountCode); @endphp
                    <tr class="hover:bg-page/60 transition-colors">
                        <td class="px-5 py-3.5">
                            <div class="font-mono font-semibold text-navy">{{ $discountCode->code }}</div>
                        </td>
                        <td class="px-5 py-3.5"><span class="inline-flex rounded-full bg-[#eef6fb] px-2.5 py-1 text-[0.68rem] font-extrabold uppercase tracking-wider text-empower-muted">{{ $discountCode->domainLabel() }}</span></td>
                        <td class="px-5 py-3.5 text-empower-text">{{ $discountCode->type->label() }}</td>
                        <td class="px-5 py-3.5 text-empower-text">
                            {{ $discountCode->type === DiscountType::Percentage
                                ? $discountCode->percentage.'%'
                                : $discountCode->trial_days.' days' }}
                        </td>
                        <td class="px-5 py-3.5 text-empower-text">
                            {{ $discountCode->expires_at?->format('M j, Y') ?? 'Never' }}
                        </td>
                        <td class="px-5 py-3.5 text-empower-text">
                            {{ $discountCode->used_count }}{{ $discountCode->max_uses ? ' / '.$discountCode->max_uses : '' }}
                        </td>
                        <td class="px-5 py-3.5">
                            <button wire:click="toggleActive({{ $discountCode->id }})" wire:target="toggleActive({{ $discountCode->id }})"
                                wire:loading.attr="disabled" wire:target="toggleActive({{ $discountCode->id }})"
                                class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[0.68rem] font-extrabold uppercase tracking-wider transition-colors {{ $statusClasses }}">
                                <span wire:loading.remove wire:target="toggleActive({{ $discountCode->id }})">{{ $statusLabel }}</span>
                                <span wire:loading wire:target="toggleActive({{ $discountCode->id }})"><x-spinner class="h-3 w-3" /></span>
                            </button>
                        </td>
                        <td class="px-5 py-3.5 text-right space-x-3">
                            <a href="{{ route('admin.discount-codes.send', $discountCode) }}" wire:navigate class="text-xs font-bold text-[#1a7aad] hover:underline">Send</a>
                            <a href="{{ route('admin.discount-codes.edit', $discountCode) }}" wire:navigate title="Edit" aria-label="Edit" class="inline-flex items-center p-1 rounded hover:bg-page text-[#0b9ed0]"><svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zm0 0L19.5 7.125"/></svg></a>
                            <button type="button" x-on:click="confirmId = {{ $discountCode->id }}; confirmLabel = @js($discountCode->code)"
                                title="Delete" aria-label="Delete" class="inline-flex items-center p-1 rounded hover:bg-page text-red-600"><svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"/></svg></button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-5 py-10 text-center text-sm text-empower-muted italic">No discount codes yet.</td>
                    </tr>
                @endforelse
            </tbody>
            </table>
        </div>
    </div>

    <div x-show="confirmId !== null" x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm px-4">
        <div class="w-full max-w-sm bg-white rounded-[1.25rem] shadow-xl p-6" x-on:click.outside="confirmId = null">
            <h3 class="text-base font-semibold text-navy mb-2">Delete <span x-text="confirmLabel"></span>?</h3>
            <p class="text-sm text-empower-muted mb-5">This cannot be undone.</p>
            <div class="flex justify-end gap-3">
                <button type="button" x-on:click="confirmId = null"
                    class="rounded-lg border border-empower-border px-4 py-2 text-sm font-semibold text-empower-muted hover:bg-page transition-colors">
                    Cancel
                </button>
                <button type="button" wire:target="delete"
                    x-on:click="$wire.delete(confirmId).then(() => confirmId = null).catch(() => {})"
                    wire:loading.attr="disabled" wire:loading.class="opacity-70 cursor-not-allowed" wire:target="delete"
                    class="inline-flex items-center gap-1 rounded px-5 py-2 text-sm font-bold transition-colors bg-red-600 text-white hover:bg-red-700">
                    <span wire:loading.remove wire:target="delete">Delete</span>
                    <span wire:loading.inline-flex wire:target="delete" class="inline-flex items-center gap-1.5"><x-spinner class="h-3.5 w-3.5" /> Deleting…</span>
                </button>
            </div>
        </div>
    </div>
</div>
