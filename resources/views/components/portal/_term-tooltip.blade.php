{{--
    A term with a plain-English explanation (intake glossary terms, compliance role titles).
    Desktop: opens on mouse hover and on keyboard focus. Phones and tablets: opens on tap, closes
    on a second tap, a tap elsewhere or Escape. Kept inside the screen on narrow phones.
    A tap never reaches a checkbox/radio label it sits in. Expects: $label, $description, $id.
    Rendered to a string by the intake wizard's termTooltip(), so keep it free of Livewire state.
--}}
<span class="relative inline" x-data="{
        open: false,
        shift: 0,
        show() {
            this.shift = 0;
            this.open = true;
            this.$nextTick(() => {
                const box = this.$refs.tip.getBoundingClientRect();
                const over = box.right - (window.innerWidth - 8);
                this.shift = over > 0 ? -Math.min(over, box.left - 8) : 0;
            });
        },
    }"
    x-on:pointerenter="$event.pointerType === 'mouse' && show()"
    x-on:pointerleave="$event.pointerType === 'mouse' && (open = false)"
    x-on:click.outside="open = false"
    x-on:keydown.escape="open = false"><abbr tabindex="0" aria-describedby="{{ $id }}"
        x-on:focus="$el.matches(':focus-visible') && show()"
        x-on:blur="open = false"
        x-on:click.stop.prevent="open ? (open = false) : show()"
        class="underline decoration-dotted decoration-[#9ba9b7] underline-offset-2 cursor-help">{{ $label }}</abbr><span
        id="{{ $id }}" role="tooltip" x-ref="tip" x-cloak x-show="open" x-transition.opacity.duration.100ms
        x-bind:style="{ transform: `translateX(${shift}px)` }"
        x-on:click.stop.prevent=""
        class="absolute left-0 top-full z-50 mt-1.5 block w-max max-w-[min(20rem,calc(100vw-1rem))] whitespace-normal rounded-md border border-[#cfd8e3] bg-white px-2.5 py-1.5 text-left text-xs font-normal normal-case leading-snug tracking-normal text-[#12304f] shadow-lg">{{ $description }}</span></span>
