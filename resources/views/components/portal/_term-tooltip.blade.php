{{--
    A term with a plain-English explanation (intake glossary terms, compliance role titles).
    Desktop: opens on mouse hover and on keyboard focus. Phones and tablets: opens on tap, closes
    on a second tap, a tap elsewhere, scrolling or Escape. A tap never reaches a checkbox/radio
    label it sits in. Expects: $label, $description, $id.

    The tooltip is moved to <body> and placed with fixed positioning next to the term, so a box
    with hidden or scrolling overflow (e.g. "Why we ask") never clips it or gets a scrollbar. It
    stays inside the screen, and opens above the term when there's no room below.
    Rendered to a string by the intake wizard's termTooltip(), so keep it free of Livewire state.
--}}
<span class="inline" x-data="{
        open: false,
        top: 0,
        left: 0,
        show() {
            const term = this.$refs.term.getBoundingClientRect();
            this.top = term.bottom + 6;
            this.left = term.left;
            this.open = true;
            this.$nextTick(() => {
                const tip = document.getElementById(@js($id)).getBoundingClientRect();
                this.left = Math.max(8, Math.min(term.left, window.innerWidth - tip.width - 8));
                if (term.bottom + 6 + tip.height > window.innerHeight - 8 && term.top - tip.height - 6 >= 8) {
                    this.top = term.top - tip.height - 6;
                }
            });
        },
    }"
    x-on:pointerenter="$event.pointerType === 'mouse' && show()"
    x-on:pointerleave="$event.pointerType === 'mouse' && (open = false)"
    x-on:click.outside="open = false"
    x-on:keydown.escape.window="open = false"
    x-on:scroll.window.capture.passive="open = false"
    x-on:resize.window="open = false"><abbr x-ref="term" tabindex="0" aria-describedby="{{ $id }}"
        x-on:focus="$el.matches(':focus-visible') && show()"
        x-on:blur="open = false"
        x-on:click.stop.prevent="open ? (open = false) : show()"
        class="underline decoration-dotted decoration-[#9ba9b7] underline-offset-2 cursor-help">{{ $label }}</abbr><template x-teleport="body"><span
        id="{{ $id }}" role="tooltip" x-cloak x-show="open" x-transition.opacity.duration.100ms
        x-bind:style="{ top: top + 'px', left: left + 'px' }"
        x-on:click.stop.prevent=""
        class="fixed z-[70] block w-max max-w-[min(20rem,calc(100vw-1rem))] whitespace-normal rounded-md border border-[#cfd8e3] bg-white px-2.5 py-1.5 text-left text-xs font-normal normal-case leading-snug tracking-normal text-[#12304f] shadow-lg">{{ $description }}</span></template></span>
