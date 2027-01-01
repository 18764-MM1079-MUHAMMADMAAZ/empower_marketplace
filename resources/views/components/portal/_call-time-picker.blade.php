{{--
    A calendar and the two Eastern Time slots, for the "Talk to a specialist" form. Weekends, today and past
    dates can't be picked. The choice goes straight into the wizard's $dateField ("Y-m-d") and $slotField;
    bookSpecialistCall() checks both again.

    Expects: $dateField, $slotField, $title (string), $required (bool).
--}}
@php
    use App\Enums\CallSlot;
    use App\Services\SpecialistCallSettings;
@endphp
<div class="mb-4 rounded-xl border border-[#dbe4ee] p-3" role="group" aria-label="{{ $title }}" data-call-time-picker="{{ $dateField }}"
    wire:key="call-time-{{ $dateField }}"
    x-data="{
        today: @js(SpecialistCallSettings::today()->toDateString()),
        first: @js(SpecialistCallSettings::firstDate()->toDateString()),
        last: @js(SpecialistCallSettings::lastDate()->toDateString()),
        hours: @js(collect(CallSlot::cases())->mapWithKeys(fn ($slot) => [$slot->value => $slot->hours()])),
        month: '',
        init() { this.month = (this.$wire.{{ $dateField }} || this.first).slice(0, 7); },
        {{-- Dates are handled in UTC so the visitor's own time zone can't shift them by a day. --}}
        text(iso, options) { return new Date(iso + 'T00:00:00Z').toLocaleDateString('en-US', { timeZone: 'UTC', ...options }); },
        move(by) { const d = new Date(this.month + '-01T00:00:00Z'); d.setUTCMonth(d.getUTCMonth() + by); this.month = d.toISOString().slice(0, 7); },
        get blanks() { return new Date(this.month + '-01T00:00:00Z').getUTCDay(); },
        get days() {
            const [y, m] = this.month.split('-').map(Number);
            return Array.from({ length: new Date(Date.UTC(y, m, 0)).getUTCDate() }, (_, i) => {
                const iso = this.month + '-' + String(i + 1).padStart(2, '0');
                const weekend = [0, 6].includes((this.blanks + i) % 7);
                return { iso, number: i + 1, weekend, off: weekend || iso < this.first || iso > this.last };
            });
        },
        get summary() {
            const date = this.$wire.{{ $dateField }}, slot = this.$wire.{{ $slotField }};
            if (! date && ! slot) return 'Pick a date and a time slot.';
            if (! date) return 'Now pick a date.';
            const day = this.text(date, { weekday: 'long', month: 'long', day: 'numeric' });
            return slot ? day + ', ' + this.hours[slot] : day + '. Now pick a time slot.';
        },
    }">
    <p class="mb-2 text-xs font-bold text-[#31465b]">{{ $title }} @if($required)<span class="text-red-500">*</span>@endif</p>

    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div class="rounded-xl border border-[#dbe4ee] p-2">
            <div class="mb-1 flex items-center justify-between">
                <button type="button" x-on:click="move(-1)" x-bind:disabled="month <= today.slice(0, 7)" aria-label="Previous month"
                    class="h-8 w-8 rounded-lg border border-[#dbe4ee] font-bold text-[#173045] hover:bg-[#f2f8fd] disabled:opacity-30">&lsaquo;</button>
                <span class="text-sm font-bold text-[#173045]" aria-live="polite" x-text="text(month + '-01', { month: 'long', year: 'numeric' })"></span>
                <button type="button" x-on:click="move(1)" x-bind:disabled="month >= last.slice(0, 7)" aria-label="Next month"
                    class="h-8 w-8 rounded-lg border border-[#dbe4ee] font-bold text-[#173045] hover:bg-[#f2f8fd] disabled:opacity-30">&rsaquo;</button>
            </div>
            <div class="grid grid-cols-7 gap-0.5 text-center">
                @foreach(['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'] as $weekday)
                <span class="py-1 text-[0.65rem] font-bold text-[#5d6e7f]" aria-hidden="true">{{ $weekday }}</span>
                @endforeach
                <template x-for="blank in blanks" x-bind:key="month + '-blank-' + blank"><span></span></template>
                <template x-for="day in days" x-bind:key="day.iso">
                    <button type="button" x-text="day.number" x-bind:disabled="day.off" x-bind:data-date="day.iso"
                        x-on:click="$wire.{{ $dateField }} = day.iso"
                        x-bind:aria-label="text(day.iso, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })"
                        x-bind:aria-pressed="$wire.{{ $dateField }} === day.iso"
                        x-bind:class="{
                            'bg-[#12304f] font-bold text-white': $wire.{{ $dateField }} === day.iso,
                            'font-semibold text-[#173045] hover:bg-[#eaf5fb]': ! day.off && $wire.{{ $dateField }} !== day.iso,
                            'cursor-not-allowed text-[#a7b4c2]': day.off,
                            'bg-[#eef2f6]': day.weekend,
                            'ring-1 ring-inset ring-[#9ed3e9]': day.iso === today,
                        }"
                        class="h-8 rounded-md text-xs"></button>
                </template>
            </div>
        </div>

        <div class="space-y-2">
            @foreach(CallSlot::cases() as $slot)
            <button type="button" x-on:click="$wire.{{ $slotField }} = '{{ $slot->value }}'" data-slot="{{ $slot->value }}"
                x-bind:aria-pressed="$wire.{{ $slotField }} === '{{ $slot->value }}'"
                x-bind:class="$wire.{{ $slotField }} === '{{ $slot->value }}' ? 'border-[#12304f] bg-[#f2f8fd] ring-1 ring-[#12304f]' : 'border-[#dbe4ee] hover:bg-[#f2f8fd]'"
                class="block w-full rounded-xl border px-3.5 py-2.5 text-left transition-colors">
                <span class="block text-xs font-bold text-[#173045]">{{ $slot->label() }}</span>
                <span class="block text-sm text-[#31465b]">{{ $slot->hours() }}</span>
            </button>
            @endforeach
            <p class="text-xs text-[#5d6e7f]" role="status" x-text="summary" data-call-time-summary></p>
        </div>
    </div>

    <p class="mt-2 text-xs text-[#5d6e7f]">Monday to Friday only. All times are Eastern Time (ET).</p>
    {{-- Goes away as soon as the choice changes, without waiting for the server. The key makes each new error start afresh. --}}
    @error($dateField)
    <p wire:key="call-time-error-{{ $dateField }}-{{ uniqid() }}" x-data="{ wrong: $wire.{{ $dateField }} + $wire.{{ $slotField }} }"
        x-show="wrong === $wire.{{ $dateField }} + $wire.{{ $slotField }}" class="mt-1 text-xs text-red-600">{{ $message }}</p>
    @enderror
</div>
