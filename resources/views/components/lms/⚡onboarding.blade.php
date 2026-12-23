<?php

use App\Enums\LmsRole;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Services\LmsOnboarding;
use App\Services\MoodleClient;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * The first "Go to LMS" screen (v6 A1 "Set up practice" / B1 "Join your practice"): confirm the
 * practice, pick one role, and the courses are added at once. Admin and Office Manager reports
 * show when they need approval (BR-04/BR-05).
 */
new class extends Component
{
    public string $role = '';

    /** Setup couldn't reach the LMS: it is retrying in the background. */
    public bool $settingUp = false;

    public function mount(LmsOnboarding $onboarding): void
    {
        $user = auth()->user();

        if (! $user->hasLmsAccess()) {
            $this->redirect(route('home').'#pricing');

            return;
        }

        $membership = $this->membership;

        if ($membership?->joined_at !== null) {
            $this->redirect($this->continueUrl());

            return;
        }

        $this->settingUp = $membership !== null;
        $this->role = ($membership?->role ?? $this->suggestedRole())->value;

        if ($fixed = $this->fixedRole()) {
            $this->role = $fixed->value;
        } elseif ($this->mustBeAdmin()) {
            $this->role = LmsRole::Admin->value;
        }
    }

    /** A talkEHR / CareCloud user's LMS role follows their partner role and can't be changed. */
    public function fixedRole(): ?LmsRole
    {
        return app(LmsOnboarding::class)->fixedRole(auth()->user(), $this->practice);
    }

    /** The first person from a practice to open the LMS is its admin: no other role is offered. */
    public function mustBeAdmin(): bool
    {
        $practice = $this->practice;

        return $practice !== null
            && $this->existingMembers->where('user_id', '!=', auth()->id())->isEmpty()
            && app(LmsOnboarding::class)->canPickAdmin(auth()->user(), $practice);
    }

    #[Computed]
    public function practice(): ?LmsPractice
    {
        return app(LmsOnboarding::class)->practiceFor(auth()->user());
    }

    #[Computed]
    public function membership(): ?LmsMembership
    {
        return $this->practice ? app(LmsOnboarding::class)->membershipFor(auth()->user(), $this->practice) : null;
    }

    /** B1: colleagues already set the practice up; A1: this user is the first. */
    #[Computed]
    public function existingMembers(): \Illuminate\Support\Collection
    {
        return $this->practice?->memberships()->whereNotNull('joined_at')->with('user')->get() ?? collect();
    }

    #[Computed]
    public function practiceAdmin(): ?LmsMembership
    {
        return $this->existingMembers->first(fn (LmsMembership $m) => $m->isPracticeAdmin());
    }

    /** BR-03: the source role is pre-selected. */
    public function suggestedRole(): LmsRole
    {
        return app(LmsOnboarding::class)->suggestedRole(auth()->user(), $this->practice);
    }

    public function continue(LmsOnboarding $onboarding): void
    {
        $this->validate(['role' => ['required', Rule::enum(LmsRole::class)]], ['role.required' => 'Pick your role to continue.']);

        $practice = $this->practice;

        if ($practice === null || ! auth()->user()->hasLmsAccess()) {
            return;
        }

        if ($fixed = $this->fixedRole()) {
            $this->role = $fixed->value;
        } elseif ($this->mustBeAdmin()) {
            $this->role = LmsRole::Admin->value;
        }

        // Only the first person of a practice is its admin; the role isn't offered to anyone else.
        if ($this->role === LmsRole::Admin->value && ! $onboarding->canPickAdmin(auth()->user(), $practice)) {
            $this->role = $onboarding->suggestedRole(auth()->user(), $practice)->value;
            $this->addError('role', "{$practice->name} already has an admin. Pick one of the other roles.");

            return;
        }

        $membership = $onboarding->join(auth()->user(), $practice, LmsRole::from($this->role));

        if ($membership->joined_at !== null) {
            $this->redirect($this->continueUrl());

            return;
        }

        unset($this->membership);
        $this->settingUp = true;
    }

    /** "Try again" while setup is retrying in the background. */
    public function retry(LmsOnboarding $onboarding): void
    {
        $membership = $this->membership;

        if ($membership !== null && ($membership->joined_at !== null || $onboarding->setUp($membership))) {
            $this->redirect($this->continueUrl());

            return;
        }

        $this->dispatch('toast', message: 'The LMS is still not reachable. We\'ll keep trying, so you can also come back in a few minutes.', type: 'error');
    }

    /** Back to the LMS sign-in that sent them here, else into the LMS. */
    private function continueUrl(): string
    {
        return session()->pull('lms_setup_return_url') ?: route('lms.launch');
    }
};
?>

@php
$practice = $this->practice;
$user = auth()->user();
$firstName = str($user->name)->before(' ')->value() ?: $user->name;
$partner = match ($practice?->source) {
    'talkehr' => 'talkEHR',
    'cch' => 'CareCloud',
    default => null,
};
$stateNames = ['TX' => 'Texas', 'NC' => 'North Carolina', 'NY' => 'New York', 'IL' => 'Illinois', 'CO' => 'Colorado'];
$isJoining = $this->existingMembers->isNotEmpty();
$admin = $this->practiceAdmin;
$approver = $admin?->user?->name ?? 'The Empower team';
$picked = LmsRole::tryFrom($role);
$onboarding = app(LmsOnboarding::class);
$courseCount = $picked ? count(app(MoodleClient::class)->courseIdsForRole($picked, $practice?->state)) : 0;
$stateCourse = $practice?->state && isset($stateNames[$practice->state]) && array_key_exists($practice->state, config('services.moodle.state_course_ids'))
    ? $stateNames[$practice->state].' PHI and PII'
    : null;
@endphp

<div class="max-w-3xl mx-auto px-4 sm:px-6 py-8 sm:py-10">
    @if($practice === null)
    <div class="rounded-2xl border border-empower-border bg-white p-6">
        <h1 class="text-xl font-bold text-navy">We couldn't find your practice</h1>
        <p class="mt-2 text-sm text-empower-muted">Your Empower LMS account is set up for your practice, and we don't have a practice on record for you yet. Please contact <a href="mailto:support@empowerhci.com" class="underline">Empower support</a> and we'll sort it out.</p>
    </div>
    @elseif($settingUp)
    <div class="rounded-2xl border border-empower-border bg-white p-6" data-lms-setting-up>
        <h1 class="text-xl font-bold text-navy">We're finishing your setup</h1>
        <p class="mt-2 text-sm text-empower-muted">Your role is saved, but the Empower LMS didn't answer just now. We'll keep trying in the background. Try again in a minute, or come back later: your courses will be waiting.</p>
        <button type="button" wire:click="retry" wire:loading.attr="disabled"
            class="mt-5 inline-flex items-center gap-2 rounded-lg bg-navy px-5 py-2.5 text-sm font-bold text-white hover:opacity-90 disabled:opacity-60">
            <span wire:loading.remove wire:target="retry">Try again</span>
            <span wire:loading wire:target="retry">Checking&hellip;</span>
        </button>
    </div>
    @else
    @if($isJoining)
    <div class="mb-6 flex gap-3 rounded-xl border border-[#cfe2f3] bg-[#eaf3fb] px-4 py-3.5 text-sm text-empower-text" data-lms-existing-practice>
        <svg class="h-5 w-5 shrink-0 text-accent-dark mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke-width="2"/><path d="M12 11v5M12 8h.01" stroke-width="2" stroke-linecap="round"/></svg>
        <p><strong>{{ $practice->name }} already has an account on Empower LMS.</strong> You'll join it below. A second account can't be created for the same practice.</p>
    </div>
    @endif

    <p class="text-xs font-bold uppercase tracking-[0.12em] text-accent-dark">One step to start</p>
    <h1 class="mt-2 text-2xl sm:text-3xl font-bold text-navy">
        {{ $isJoining ? "Welcome, {$firstName}" : "Set up {$practice->name} on Empower LMS" }}
    </h1>
    <p class="mt-2 text-[15px] text-empower-muted">
        @if($isJoining)
        We matched you to your practice{{ $partner ? " using your {$partner} practice ID" : '' }}. {{ $this->fixedRole() || $this->mustBeAdmin() ? 'Your role is set below and your courses are ready.' : 'Pick your role and your courses are ready.' }}
        @else
        Welcome, {{ $firstName }}. Your practice isn't on the LMS yet. Check the details, {{ $this->fixedRole() || $this->mustBeAdmin() ? 'confirm your role' : 'pick your role' }} and you're in. Colleagues from {{ $practice->name }} will join this same account.
        @endif
    </p>

    {{-- Your practice (A1) / Your practice account (B1) --}}
    <section class="mt-6 rounded-2xl border border-empower-border bg-white p-5 sm:p-6">
        <div class="flex items-start justify-between gap-3">
            <h2 class="text-lg font-bold text-navy">{{ $isJoining ? 'Your practice account' : 'Your practice' }}</h2>
            @if($partner && ! $isJoining)
            <span class="rounded-full bg-[#eaf3fb] px-3 py-1 text-xs font-semibold text-accent-dark">Synced from {{ $partner }}</span>
            @endif
        </div>

        @if($isJoining)
        <div class="mt-3 rounded-xl border-2 border-navy bg-[#f2f8fd] px-4 py-3.5">
            <p class="font-bold text-navy">{{ $practice->name }}
                @if($partner)<span class="ml-1.5 rounded-full bg-white px-2 py-0.5 text-xs font-semibold text-empower-text">{{ $partner }}</span>@endif
            </p>
            <p class="mt-1 text-sm text-empower-muted">
                {{ collect([
                    $partner ? 'Practice ID '.$practice->external_practice_id : null,
                    $admin ? 'Practice admin: '.$admin->user->name : null,
                    'On Empower LMS since '.$this->existingMembers->min('joined_at')->format('M j, Y'),
                ])->filter()->implode(' · ') }}
            </p>
        </div>
        @else
        <dl class="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-x-6 gap-y-4 text-sm">
            <div><dt class="text-empower-muted">Practice name</dt><dd class="mt-1 font-semibold text-navy">{{ $practice->name }}</dd></div>
            <div><dt class="text-empower-muted">Source</dt><dd class="mt-1 font-semibold text-navy">{{ $partner ?? 'Empower Marketplace' }}</dd></div>
            @if($partner)
            <div><dt class="text-empower-muted">{{ $partner }} practice ID</dt><dd class="mt-1 font-semibold text-navy">{{ $practice->external_practice_id }}</dd></div>
            @endif
            <div><dt class="text-empower-muted">State</dt><dd class="mt-1 font-semibold text-navy">{{ $stateNames[$practice->state] ?? ($practice->state ?? 'Not set') }}</dd></div>
        </dl>
        @endif

        <p class="mt-4 text-sm text-empower-muted">
            {{ $partner && ! $isJoining ? "These details come from {$partner}. " : '' }}Not your practice? <a href="mailto:support@empowerhci.com" class="underline text-empower-text">Contact Empower support</a>
        </p>
    </section>

    {{-- Your role --}}
    <section class="mt-5 rounded-2xl border border-empower-border bg-white p-5 sm:p-6">
        <h2 class="text-lg font-bold text-navy">Your role at {{ $practice->name }}</h2>
        @if($this->fixedRole())
        <p class="mt-1 text-sm text-empower-muted" data-lms-role-fixed>Your role comes from {{ $partner ?: 'your practice system' }} and can't be changed here.</p>
        @elseif($this->mustBeAdmin())
        <p class="mt-1 text-sm text-empower-muted" data-lms-role-fixed>You're the first person from {{ $practice->name }} on the LMS, so you're the practice admin. This can't be changed.</p>
        @else
        <p class="mt-1 text-sm text-empower-muted">Pick the one that fits you best. Your training starts straight away, whichever you pick.</p>
        @endif

        <div class="mt-4 grid sm:grid-cols-2 gap-3" role="radiogroup" aria-label="Your role">
            @foreach(array_filter(LmsRole::cases(), fn (LmsRole $o) => $this->fixedRole() ? $o === $this->fixedRole() : ($this->mustBeAdmin() ? $o === LmsRole::Admin : ($o !== LmsRole::Admin || $onboarding->canPickAdmin($user, $practice)))) as $option)
            @php
                $needsApproval = $onboarding->needsApproval($user, $practice, $option);
                $badge = match (true) {
                    $option === LmsRole::Admin && $needsApproval => 'Needs approval',
                    $option === LmsRole::OfficeManager => 'Reports need approval',
                    default => null,
                };
                $selected = $role === $option->value;
            @endphp
            <label wire:key="role-{{ $option->value }}" data-lms-role="{{ $option->value }}"
                class="flex cursor-pointer gap-3 rounded-xl border-2 px-4 py-3.5 transition-colors {{ $selected ? 'border-navy bg-[#f2f8fd]' : 'border-empower-border hover:border-[#9fc3df]' }}">
                <input type="radio" wire:model.live="role" value="{{ $option->value }}" class="mt-1 h-4 w-4 accent-[#0e3a61]" @disabled($this->fixedRole() !== null) @checked($selected)>
                <span>
                    <span class="flex flex-wrap items-center gap-2 font-bold text-navy">
                        {{ $option->label() }}
                        @if($badge)<span class="rounded-full bg-[#fdf1d6] px-2 py-0.5 text-xs font-semibold text-[#8a5a00]">{{ $badge }}</span>@endif
                    </span>
                    <span class="mt-1 block text-sm text-empower-muted">
                        {{ $option === LmsRole::Np ? 'Nurse practitioner. ' : '' }}{{ $option->description() }}
                        @if($option === LmsRole::Admin && $needsApproval) {{ $approver }} approves this.@endif
                    </span>
                </span>
            </label>
            @endforeach
        </div>
        @error('role')<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror

        @if($picked)
        <div class="mt-4 rounded-xl border border-[#cfe2f3] bg-[#eaf3fb] px-4 py-3 text-sm text-empower-text" data-lms-role-summary>
            @php($courses = $courseCount.' courses'.($stateCourse ? ", including {$stateCourse}," : '').' are added for you right away.')
            @if($picked === LmsRole::Admin && ! $onboarding->needsApproval($user, $practice, $picked))
            You'll be the practice admin, with no approval needed. {{ $courses }}
            @elseif($picked === LmsRole::Admin)
            {{ $courses }} {{ $approver }} will review your admin access.
            @elseif($picked === LmsRole::OfficeManager)
            {{ $courses }} {{ $approver }} will review your reports access.
            @else
            {{ $courses }}
            @endif
        </div>
        @endif
    </section>

    <div class="mt-6 flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-4">
        <p class="text-sm text-empower-muted">Signed in as {{ $user->name }} from Empower Marketplace.</p>
        <button type="button" wire:click="continue" wire:loading.attr="disabled" data-lms-continue
            class="inline-flex items-center justify-center gap-2 rounded-lg bg-navy px-6 py-3 text-sm font-bold text-white hover:opacity-90 disabled:opacity-60">
            <span wire:loading.remove wire:target="continue">Continue to my courses</span>
            <span wire:loading wire:target="continue">Setting up your courses&hellip;</span>
        </button>
    </div>
    @endif
</div>
