{{-- A warning that must not be missed (a toast is easy to overlook). Any Livewire component can open it with
$this->dispatch('notice-popup', title: '...', message: '...'). It closes itself after 15 seconds, and
has a close icon at the top and a Close button. --}}
<div x-data="{ show: false, title: '', message: '', timer: null, open(detail) { this.title = detail.title ?? 'Notice'; this.message = detail.message ?? ''; this.show = true; clearTimeout(this.timer); this.timer = setTimeout(() => this.close(), 15000); }, close() { this.show = false; clearTimeout(this.timer); } }"
    x-on:notice-popup.window="open($event.detail)" x-on:keydown.escape.window="close()"
    x-show="show" x-cloak data-notice-popup
    class="fixed inset-0 z-[110] flex items-center justify-center bg-black/60 backdrop-blur-sm px-4">
    <div class="w-full max-w-md rounded-[1.25rem] bg-white p-6 shadow-xl" role="alertdialog" aria-modal="true" aria-labelledby="notice-popup-title"
        x-on:click.outside="close()">
        <div class="flex items-start justify-between gap-4">
            <div class="flex items-center gap-3">
                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[#fdf1d6] text-lg font-black text-[#8a5a00]" aria-hidden="true">!</span>
                <h3 id="notice-popup-title" class="text-base font-semibold text-navy" x-text="title"></h3>
            </div>
            <button type="button" x-on:click="close()" aria-label="Close" data-notice-popup-x
                class="-mr-1 -mt-1 rounded-lg p-1.5 text-empower-muted hover:bg-page hover:text-navy transition-colors">
                <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M4.28 3.22a.75.75 0 0 0-1.06 1.06L8.94 10l-5.72 5.72a.75.75 0 1 0 1.06 1.06L10 11.06l5.72 5.72a.75.75 0 1 0 1.06-1.06L11.06 10l5.72-5.72a.75.75 0 0 0-1.06-1.06L10 8.94 4.28 3.22Z"/></svg>
            </button>
        </div>
        <p class="mt-4 text-sm leading-relaxed text-empower-text" x-text="message"></p>
        <div class="mt-6 flex justify-end">
            <button type="button" x-on:click="close()" data-notice-popup-close
                class="rounded-lg bg-navy px-5 py-2 text-sm font-bold text-white hover:opacity-90 transition-opacity">Close</button>
        </div>
    </div>
</div>
