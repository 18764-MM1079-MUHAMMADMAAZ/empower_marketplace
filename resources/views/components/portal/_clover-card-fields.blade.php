{{--
    Clover's secure card fields (CloverPayAPI, clover-payments-plan.md §5.3): card number, expiry,
    CVV and ZIP are Clover-hosted iframes, so this page never sees the card. Needs a parent
    x-data that spreads cloverCardFields({ ..., prefix: $prefix }) and calls mountCardFields().
    Expects: $prefix (unique on the page), $compact (smaller, for the dashboard's Update card).
--}}
@php
$compact ??= false;
$box = $compact
    ? 'h-[38px] w-full rounded-lg border border-empower-border bg-white px-3 py-2'
    : 'h-[44px] w-full rounded-xl border border-empower-border bg-[#f8fbfd] px-4 py-2.5';
$label = $compact ? 'block text-xs font-semibold text-[#31465b] mb-1' : 'block text-sm font-semibold text-[#31465b] mb-1.5';
$fields = [
    'number' => ['CARD_NUMBER', 'Card number', $compact ? 'sm:col-span-2' : 'sm:col-span-2'],
    'date' => ['CARD_DATE', 'Expiry', ''],
    'cvv' => ['CARD_CVV', 'CVC', ''],
    'zip' => ['CARD_POSTAL_CODE', 'Card ZIP', ''],
];
@endphp
{{-- wire:ignore: Livewire re-renders must never remove Clover's iframes. --}}
<div wire:ignore data-clover-card-fields="{{ $prefix }}">
    <div class="grid grid-cols-1 {{ $compact ? 'sm:grid-cols-5' : 'sm:grid-cols-4' }} gap-3">
        @foreach($fields as $key => [$type, $text, $span])
        <div class="{{ $key === 'number' ? ($compact ? 'sm:col-span-2' : 'sm:col-span-4') : '' }}">
            <label class="{{ $label }}">{{ $text }} <span class="text-red-500">*</span></label>
            <div id="{{ $prefix }}-{{ $key }}" class="{{ $box }} overflow-hidden"
                x-bind:class="cardErrors['{{ $type }}'] ? 'border-red-400' : ''"></div>
            <p x-show="cardErrors['{{ $type }}']" x-text="cardErrors['{{ $type }}']" x-cloak class="mt-1 text-xs text-red-600"></p>
        </div>
        @endforeach
    </div>
    <p x-show="! cardFieldsReady && ! cardFieldsError" class="mt-2 inline-flex items-center gap-1.5 text-xs text-empower-muted">
        <x-spinner class="h-3 w-3" /> Loading the secure card form&hellip;
    </p>
    <p x-show="cardFieldsError" x-text="cardFieldsError" x-cloak class="mt-2 text-xs font-semibold text-red-600"></p>
    <p class="mt-2 flex items-center gap-1.5 text-[11px] text-empower-muted">
        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" /></svg>
        Card details are entered securely with Clover and never reach Empower's servers.
    </p>
</div>
