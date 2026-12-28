{{-- The welcome video from Mitchell Brie, shown once per person (App\Support\SplashScreen). It counts as seen as
soon as it opens. It opens 5 seconds after the page, and waits while the person is typing or has another popup
open. Nothing plays until the person presses play: browsers block sound that starts by itself. --}}
@if (\App\Support\SplashScreen::shouldShow(request()))
<dialog data-splash-screen aria-labelledby="splash-title"
    x-data="{
        started: false, ended: false, failed: false,
        busy() {
            const field = document.activeElement;
            return (field?.matches('input, textarea') && field.value !== '')
                || [...document.querySelectorAll('[aria-modal=true]')].some(popup => popup.getClientRects().length > 0);
        },
        open() {
            if (! this.$root.isConnected) return;
            if (this.busy()) return setTimeout(() => this.open(), 1000);
            if (document.cookie.split('; ').some(c => c.startsWith('{{ \App\Support\SplashScreen::COOKIE }}='))) return;
            this.$root.showModal();
            document.documentElement.style.overflow = 'hidden';
            document.cookie = '{{ \App\Support\SplashScreen::COOKIE }}=1; path=/; max-age=34560000; samesite=lax' + (location.protocol === 'https:' ? '; secure' : '');
            fetch(@js(route('splash.seen', absolute: false)), { method: 'POST', keepalive: true, headers: { 'X-CSRF-TOKEN': @js(csrf_token()), Accept: 'application/json' } }).catch(() => {});
        },
        play() { this.started = true; this.$refs.video.play().catch(() => { this.started = false }); },
    }"
    x-init="setTimeout(() => open(), 5000)"
    x-on:close="$refs.video.pause(); document.documentElement.style.overflow = ''"
    class="m-auto w-[min(56rem,calc(100vw-1.5rem))] max-w-none max-h-[calc(100dvh-1.5rem)] overflow-y-auto rounded-[1.25rem] bg-white p-0 text-empower-text shadow-2xl backdrop:bg-black/70">
    <div class="flex items-start justify-between gap-4 px-4 py-3 sm:px-6 sm:py-4">
        <div>
            <h2 id="splash-title" class="text-base sm:text-lg font-bold text-navy">Welcome from Mitchell Brie</h2>
            <p class="text-xs sm:text-sm text-empower-muted">Chief Compliance Officer of CareCloud and President of Empower</p>
        </div>
        <button type="button" x-on:click="$root.close()" aria-label="Close" data-splash-close
            class="-mr-1 shrink-0 rounded-lg p-2 text-empower-muted hover:bg-page hover:text-navy transition-colors">
            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M4.28 3.22a.75.75 0 0 0-1.06 1.06L8.94 10l-5.72 5.72a.75.75 0 1 0 1.06 1.06L10 11.06l5.72 5.72a.75.75 0 1 0 1.06-1.06L11.06 10l5.72-5.72a.75.75 0 0 0-1.06-1.06L10 8.94 4.28 3.22Z"/></svg>
        </button>
    </div>

    <div class="relative bg-page">
        <video x-ref="video" playsinline preload="metadata" poster="{{ asset('videos/mitchell-brie-welcome.jpg') }}"
            x-bind:controls="started" x-on:play="started = true; ended = false" x-on:ended="ended = true" x-on:error="failed = true"
            aria-label="Welcome video from Mitchell Brie, with captions"
            src="{{ asset('videos/mitchell-brie-welcome.mp4') }}"
            class="mx-auto block aspect-video max-h-[calc(100dvh-10.5rem)] w-full object-contain"></video>
        <button type="button" x-show="!started && !failed" x-on:click="play()" aria-label="Play the welcome video" data-splash-play
            class="group absolute inset-0 flex w-full cursor-pointer items-center justify-center">
            <span class="flex h-12 w-12 sm:h-20 sm:w-20 items-center justify-center rounded-full bg-navy text-white shadow-xl transition-transform group-hover:scale-105">
                <svg class="ml-0.5 h-6 w-6 sm:ml-1 sm:h-9 sm:w-9" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5v14l11-7z"/></svg>
            </span>
        </button>
    </div>

    <div class="flex items-center justify-between gap-3 px-4 py-3 sm:px-6 sm:py-4">
        <p x-show="failed" x-cloak role="status" class="text-sm text-empower-muted">The video can't be played right now.</p>
        <button type="button" x-on:click="$root.close()" data-splash-skip
            class="ml-auto rounded-lg bg-navy px-5 py-2 text-sm font-bold text-white hover:opacity-90 transition-opacity"
            x-text="ended || failed ? 'Continue to the Marketplace' : 'Skip and continue'">Skip and continue</button>
    </div>
</dialog>
@endif
