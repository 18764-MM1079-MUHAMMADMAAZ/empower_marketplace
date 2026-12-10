{{--
    Clover's secure card fields (CloverPayAPI, clover-payments-plan.md §5.3): card number, expiry,
    CVV and ZIP are Clover-hosted iframes, so this page never sees the card. Needs a parent
    x-data that spreads cloverCardFields({ ..., prefix: $prefix }) and calls mountCardFields().
    Expects: $prefix (unique on the page), $compact (smaller, for the dashboard's Update card),
    $part: 'all' (default), 'number' (just the card number, to sit beside another field) or
    'rest' (expiry, CVC, ZIP and the notes). Mounting finds the boxes by id, wherever they are.

    Each box is styled like our other inputs; the iframe inside fills it (.clover-field in
    app.css) and Clover's own input is made transparent (cloverCardFields() styles).
--}}
@php
$compact ??= false;
$part ??= 'all';
$box = $compact
    ? 'clover-field h-[38px] w-full rounded-lg border bg-white'
    : 'clover-field h-[44px] w-full rounded-xl border bg-[#f8fbfd]';
$label = $compact ? 'block text-xs font-semibold text-[#31465b] mb-1' : 'block text-sm font-semibold text-[#31465b] mb-1.5';
// Clover's SDK will not return a token (createToken() never resolves) unless its postal code field
// is on the page, so the card ZIP is asked for here as well as in the billing address.
$all = [
    'number' => ['CARD_NUMBER', 'Card number', 'col-span-3'],
    'date' => ['CARD_DATE', 'Expiry', 'col-span-1'],
    'cvv' => ['CARD_CVV', 'CVC', 'col-span-1'],
    'zip' => ['CARD_POSTAL_CODE', 'Card ZIP', 'col-span-1'],
];
$fields = match ($part) {
    'number' => array_intersect_key($all, ['number' => true]),
    'rest' => array_diff_key($all, ['number' => true]),
    default => $all,
};
@endphp
{{-- wire:ignore: Livewire re-renders must never remove Clover's iframes. --}}
<div wire:ignore data-clover-card-fields="{{ $prefix }}-{{ $part }}">
    <div @class(['grid gap-3', 'grid-cols-3' => $part !== 'number'])>
        @foreach($fields as $key => [$type, $text, $span])
        <div @class(['min-w-0', $span => $part !== 'number'])>
            <label class="{{ $label }}">{{ $text }} <span class="text-red-500">*</span></label>
            <div id="{{ $prefix }}-{{ $key }}" class="{{ $box }} overflow-hidden transition"
                x-bind:class="cardErrors['{{ $type }}'] ? 'border-red-400' : 'border-empower-border'"></div>
            <p x-show="cardErrors['{{ $type }}']" x-text="cardErrors['{{ $type }}']" x-cloak class="mt-1 text-xs text-red-600"></p>
        </div>
        @endforeach
    </div>
    @if($part !== 'number')
    <p x-show="! cardFieldsReady && ! cardFieldsError" class="mt-2 inline-flex items-center gap-1.5 text-xs text-empower-muted">
        <x-spinner class="h-3 w-3" /> Loading the secure card form&hellip;
    </p>
    <p x-show="cardFieldsError" x-text="cardFieldsError" x-cloak class="mt-2 text-xs font-semibold text-red-600"></p>
    <p class="mt-2 flex items-center gap-1.5 text-[11px] text-empower-muted">
        <svg class="h-3.5 w-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" /></svg>
        Card details are entered securely with Clover and never reach Empower's servers.
    </p>
    @endif
</div>
