<?php

use App\Models\Practice;
use App\Services\ClientAccount;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;

/** My Account › What's next: the post-approval checklist (download, share, sign-offs, annual
 *  review). Ticking an item, or using its button, is saved on the practice (dashboard_next_steps). */
new class extends Component
{
    #[Computed]
    public function account(): ClientAccount
    {
        return ClientAccount::for(auth()->user());
    }

    #[Computed]
    public function practice(): ?Practice
    {
        return auth()->user()->practice;
    }

    /** Clicking an item's circle marks it done; clicking again un-marks it. */
    public function toggleNextStep(string $key): void
    {
        $practice = $this->practice;

        if (! $practice) {
            return;
        }

        $steps = $practice->dashboard_next_steps ?? [];
        $steps = in_array($key, $steps, true) ? array_values(array_diff($steps, [$key])) : [...$steps, $key];
        $practice->update(['dashboard_next_steps' => $steps]);
        unset($this->practice);
    }

    /** An item's action button (download, copy, ...) only ever marks it done. */
    public function markNextStepDone(string $key): void
    {
        $practice = $this->practice;
        $steps = $practice?->dashboard_next_steps ?? [];

        if ($practice && ! in_array($key, $steps, true)) {
            $practice->update(['dashboard_next_steps' => [...$steps, $key]]);
            unset($this->practice);
        }
    }
};
?>

@php
$order = $this->account->primaryOrder();
$practice = $this->practice;
$user = auth()->user();
$reviewDate = ($order?->intakeSubmission?->reviewed_at ?? now())->copy()->addYear();
while ($reviewDate->isWeekend()) {
    $reviewDate->addDay();
}

$steps = [
    ['key' => 'dl', 'title' => 'Download your documents', 'desc' => 'Save a copy of each manual for your records.', 'action' => 'Download all'],
    ['key' => 'share', 'title' => 'Share the policies with your staff', 'desc' => 'We\'ve drafted a short email you can paste and send to everyone.', 'action' => 'Copy email'],
    ['key' => 'sign', 'title' => 'Collect staff sign-offs', 'desc' => 'Each staff member confirms they\'ve read and understood the policies.', 'action' => 'Download sign-off form'],
    ['key' => 'review', 'title' => 'Schedule your annual policy review', 'desc' => "Put {$reviewDate->format('D, M j')}, {$reviewDate->year} on your calendar to review and update your program.", 'action' => 'Add to calendar'],
];

$done = $practice?->dashboard_next_steps ?? [];
$doneCount = collect($steps)->pluck('key')->filter(fn ($k) => in_array($k, $done, true))->count();

$practiceName = $practice?->name ?: 'our practice';
$allDocuments = $this->account->documents();
$readyDocuments = $allDocuments->filter->isReady();
// Documents still waiting on something, by reason: outdated vs. not yet approved. "All set" needs none.
$outdatedDocs = $allDocuments->filter(fn ($d) => $d->is_stale);
$inReviewDocs = $allDocuments->reject(fn ($d) => $d->is_stale || $d->isReady());
$docsPending = $outdatedDocs->isNotEmpty() || $inReviewDocs->isNotEmpty() || $readyDocuments->isEmpty();
$pendingLines = collect([
    $inReviewDocs->isNotEmpty() ? $inReviewDocs->count().' '.Str::plural('document', $inReviewDocs->count()).' '.($inReviewDocs->count() === 1 ? 'is' : 'are').' in review – awaiting approval' : null,
    $outdatedDocs->isNotEmpty() ? $outdatedDocs->count().' '.Str::plural('document', $outdatedDocs->count()).' '.($outdatedDocs->count() === 1 ? 'is' : 'are').' outdated – request an update on the Documents tab' : null,
    $allDocuments->isEmpty() ? 'Your documents are being prepared – nothing to do until they are approved' : null,
])->filter()->values();
$docLabels = $readyDocuments->map(fn ($d) => $d->document_type->label())->unique()->values();
$readyUrls = $readyDocuments->map(fn ($d) => route('documents.download', $d))->values();

// The checklist is for documents that exist and are approved. Before that, this section says where the
// intake stands and what (if anything) the client should do, instead of asking them to download,
// share and sign off on documents they don't have yet.
$tasksAvailable = $readyDocuments->isNotEmpty();
$intakeStatus = $order?->intakeSubmission?->status;
// A question from the reviewer that is still waiting on the client (never on an approved intake).
$openQuestions = $intakeStatus === \App\Enums\IntakeSubmissionStatus::Approved ? 0 : ($order?->intakeSubmission?->reviewerQuestions->filter->isOpen()->count() ?? 0);
[$waitTitle, $waitText, $waitAction] = match (true) {
    $intakeStatus === \App\Enums\IntakeSubmissionStatus::Rejected => ['Changes requested on your intake', 'Your reviewer sent your intake back with notes. Open My Portal to see them and resubmit.', 'Open My Portal'],
    $intakeStatus === \App\Enums\IntakeSubmissionStatus::Approved => ['Your documents are being prepared', 'Your intake is approved. Our compliance team is finishing your documents – nothing to do until they are approved.', null],
    $openQuestions > 0 => [$openQuestions === 1 ? 'Your reviewer has a question for you' : "Your reviewer has {$openQuestions} questions for you", 'Your review is paused until you answer. Open My Portal to read and reply.', 'Answer questions'],
    in_array($intakeStatus, [\App\Enums\IntakeSubmissionStatus::Submitted, \App\Enums\IntakeSubmissionStatus::Pending, \App\Enums\IntakeSubmissionStatus::UnderReview], true) => ['Your intake is with our compliance team', 'We will email you as soon as your documents are approved. Nothing to do for now.', null],
    default => ['Complete and submit your practice intake', 'Your compliance documents are prepared once your intake is submitted and reviewed. Finish your intake in My Portal to get started.', 'Continue practice intake'],
};

$contactName = $practice?->compliance_officer_name ?: $user->name;
$contactEmail = $practice?->compliance_officer_email ?: $user->email;
$shareBy = now()->addDays(14);
$shareEmail = "Subject: Our updated compliance and HIPAA policies\n\nHi team,\n\n{$practiceName} has updated its compliance program with Empower. Please read the attached documents:\n"
    .$docLabels->map(fn ($d) => "- {$d}")->implode("\n")
    ."\n\nBy {$shareBy->format('D, M j')}, please sign and return the acknowledgment form to confirm you've read them.\n\nQuestions? Contact {$contactName}".($contactEmail ? " ({$contactEmail})" : '').".\n\nThank you,\n".$user->name;

$signOffDocs = $docLabels->reject(fn ($d) => str_contains(strtolower($d), 'report'));
$hasHotline = (bool) ($practice?->compliance_hotline_number || $practice?->uses_ehcp_hotline);
$signOffText = "POLICY ACKNOWLEDGMENT — {$practiceName}\n\nI confirm that I have received, read and understood:\n"
    .$signOffDocs->map(fn ($d) => " [ ] {$d}")->implode("\n")
    ."\n\nI agree to follow these policies and to report compliance concerns to {$contactName}".($hasHotline ? ' or through the compliance hotline' : '').".\n\nName: ______________________ Title: ______________________\n\nSignature: __________________ Date: _______________\n";


$icsText = implode("\r\n", [
    'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Empower//Compliance//EN', 'BEGIN:VEVENT',
    'UID:'.(string) Str::ulid().'@empower',
    'DTSTAMP:'.now()->format('Ymd\THis\Z'),
    'DTSTART;VALUE=DATE:'.$reviewDate->format('Ymd'),
    'DTEND;VALUE=DATE:'.$reviewDate->copy()->addDay()->format('Ymd'),
    'SUMMARY:Annual compliance policy review — '.$practiceName,
    'DESCRIPTION:Review and update your Compliance & Ethics\, HIPAA Privacy and HIPAA Security documents with Empower.',
    'END:VEVENT', 'END:VCALENDAR',
]);
$actionBtn = 'flex-shrink-0 rounded border border-[#dbe4ee] px-3.5 py-1.5 text-xs font-bold text-[#173045] hover:bg-[#f4f7fb] transition-colors';
@endphp

<section id="next-steps" data-account-section aria-labelledby="h-next-steps"
    class="scroll-mt-32 lg:scroll-mt-24 bg-white border border-[#dbe4ee] rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5 sm:p-6">
    <div class="flex justify-between items-start gap-3">
        <div>
            <h2 id="h-next-steps" class="text-lg font-semibold text-[#12304f]">What's next</h2>
            <p class="text-sm text-[#5d6e7f] mt-0.5">{{ $tasksAvailable ? 'Put your new compliance program to work.' : 'Where your intake stands and what to do next.' }}</p>
        </div>
        @if($tasksAvailable)
        <span class="inline-flex items-center rounded-full bg-[#e6f6ef] px-2.5 py-1 text-xs font-bold text-[#1f9d6b] whitespace-nowrap">{{ $doneCount }} of {{ count($steps) }} done</span>
        @endif
    </div>

    @unless($tasksAvailable)
    <div class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[#dbe4ee] bg-[#f8fafc] px-4 py-3.5" data-next-steps-waiting>
        <div class="min-w-0">
            <p class="text-sm font-bold text-[#173045]">{{ $waitTitle }}</p>
            <p class="mt-0.5 text-xs text-[#5d6e7f]">{{ $waitText }}</p>
        </div>
        @if($waitAction)
        <a href="{{ route('portal') }}" class="{{ $actionBtn }}" data-next-steps-intake-link>{{ $waitAction }}</a>
        @endif
    </div>
    @else
    <div class="h-1.5 rounded-full bg-[#e3eef6] mt-3 mb-1.5 overflow-hidden">
        <div class="h-full rounded-full bg-[#1f9d6b] transition-all duration-500" style="width: {{ $doneCount / count($steps) * 100 }}%"></div>
    </div>
    @endunless

    @if($docsPending && ($tasksAvailable || $allDocuments->isNotEmpty()))
    <div class="mt-3 rounded-lg border border-[#f3d9a4] bg-[#fff8eb] px-3.5 py-2.5 text-sm text-[#5c3a00]" data-next-steps-pending>
        <p class="font-semibold">Not finished yet – your documents are not all approved.</p>
        <ul class="mt-1 list-disc pl-5 text-[13px]">
            @foreach($pendingLines as $line)<li>{{ $line }}</li>@endforeach
        </ul>
    </div>
    @endif

    @if(! $tasksAvailable)
    {{-- Nothing approved yet: the checklist stays out of sight. --}}
    @elseif($doneCount === count($steps) && ! $docsPending)
    <p class="flex items-center gap-2 text-sm text-[#135f41] mt-2.5">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" class="text-[#1f9d6b] flex-shrink-0" aria-hidden="true"><path d="M5 13l4 4 10-10" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" /></svg>
        You're all set for this year. We'll remind you before your annual review.
    </p>
    @else
    <ul class="divide-y divide-[#eef2f6]">
        @foreach($steps as $step)
        @php $stepDone = in_array($step['key'], $done, true); @endphp
        <li class="flex items-center gap-3 py-3">
            <button type="button" wire:click="toggleNextStep('{{ $step['key'] }}')"
                aria-pressed="{{ $stepDone ? 'true' : 'false' }}"
                aria-label="{{ $stepDone ? 'Mark as not done' : 'Mark as done' }}: {{ $step['title'] }}"
                class="h-6 w-6 flex-shrink-0 rounded-full border-2 flex items-center justify-center transition-colors {{ $stepDone ? 'bg-[#1f9d6b] border-[#1f9d6b] text-white' : 'border-[#cfdbe6] text-transparent hover:border-[#1f9d6b]' }}">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 13l4 4 10-10" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" /></svg>
            </button>
            <div class="flex-1 min-w-0">
                <span class="block text-sm font-bold {{ $stepDone ? 'text-[#5d6e7f] line-through decoration-[#9fb3c4]' : 'text-[#173045]' }}">{{ $step['title'] }}</span>
                <span class="block text-xs text-[#5d6e7f] mt-0.5">{{ $step['desc'] }}</span>
            </div>

            @if($step['key'] === 'dl')
            <button type="button" x-data="{ urls: @js($readyUrls) }"
                x-on:click="urls.forEach(u => window.open(u, '_blank')); $wire.markNextStepDone('dl')"
                class="{{ $actionBtn }}">Download all</button>
            @elseif($step['key'] === 'share')
            <button type="button"
                x-on:click="navigator.clipboard.writeText(@js($shareEmail)); $dispatch('toast', { message: 'Email copied. Paste it into a new message to your staff.', type: 'success' }); $wire.markNextStepDone('share')"
                class="{{ $actionBtn }}">Copy email</button>
            @elseif($step['key'] === 'sign')
            <button type="button"
                x-on:click="window.empowerDownloadText(@js(Str::slug($practiceName.' policy acknowledgment form').'.txt'), @js($signOffText)); $wire.markNextStepDone('sign')"
                class="{{ $actionBtn }}">Download sign-off form</button>
            @elseif($step['key'] === 'review')
            <button type="button"
                x-on:click="window.empowerDownloadText('Annual_compliance_review.ics', @js($icsText), 'text/calendar'); $wire.markNextStepDone('review')"
                class="{{ $actionBtn }}">Add to calendar</button>
            @endif
        </li>
        @endforeach
    </ul>
    @endif
</section>
