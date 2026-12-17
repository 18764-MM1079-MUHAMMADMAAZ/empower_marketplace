<?php

use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    /**
     * The header's "Go to LMS" button lives in the layout, outside <livewire:portal />, so a
     * purchase or a linked partner subscription made on the page never reached it (it stayed
     * locked until a reload). The portal dispatches this event once LMS access exists; the
     * re-render reads the user's access fresh.
     */
    #[On('lms-access-changed')]
    #[On('user-logged-in')]
    public function refreshAccess(): void
    {
        //
    }
};
?>

<div class="contents">
    @auth
    @if(! auth()->user()->isAdmin())
    {{-- Empower LMS single sign-on (Marketplace → Moodle via OpenID Connect). Paid clients
    get the filled button; everyone else sees it greyed out, linking to the packages. --}}
    @if(auth()->user()->hasLmsAccess())
    <a href="{{ route('lms.launch') }}" target="_blank" rel="noopener" data-lms-button
        class="inline-flex h-[34px] items-center gap-1.5 whitespace-nowrap rounded-[9px] bg-[#12385c] px-3.5 text-xs font-semibold text-white hover:opacity-90 transition-opacity">
        Go to LMS
        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3h7v7M10 14L21 3M21 14v7H3V3h7" /></svg>
    </a>
    @else
    @php($lmsLocked = auth()->user()->lmsLockedMessage())
    {{-- Greyed out and inert: no link, so clicking it goes nowhere (the title says why). --}}
    <button type="button" aria-disabled="true" title="{{ $lmsLocked }}" aria-label="Go to LMS ({{ Str::lower($lmsLocked) }})" data-lms-button-locked
        class="inline-flex h-[34px] cursor-not-allowed items-center gap-1.5 whitespace-nowrap rounded-[9px] border border-[#cbd5e1] bg-page px-3.5 text-xs font-semibold text-empower-muted opacity-70">
        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" /></svg>
        Go to LMS
    </button>
    @endif
    @endif
    @endauth
</div>
