@php
$active ??= \Illuminate\Support\Str::before(\Illuminate\Support\Str::after(request()->route()?->getName() ?? '',
'admin.'), '.');
$mobile ??= false;
$routeName = request()->route()?->getName() ?? '';
// The Accounts & Users group: Dashboard, Accounts, Intake Reminders, Users (the prototype's sidebar).
$groupItems = [
    'admin.accounts.dashboard' => ['Dashboard', null],
    'admin.accounts' => ['Accounts', \App\Models\Account::count()],
    'admin.intake-reminders' => ['Intake Reminders', null],
    'admin.users' => ['Users', \App\Models\User::count()],
];
// The Settings group: Approvers (who decides on plan change requests).
$settingsItems = ['admin.settings.approvers' => ['Approvers', 'NEW']];
$inSettings = collect(array_keys($settingsItems))->contains(fn ($name) => $routeName === $name);
$inGroup = collect(array_keys($groupItems))->contains(fn ($name) => $routeName === $name || str_starts_with($routeName, $name.'.'))
    && $routeName !== 'admin.dashboard';
@endphp
<nav class="flex flex-col gap-1">
    @foreach([
    'dashboard' => ['admin.dashboard', 'Dashboard'],
    'submissions' => ['admin.submissions', 'Submissions'],
    'documents' => ['admin.documents', 'Documents'],
    'packages' => ['admin.packages', 'Packages'],
    'discount-codes' => ['admin.discount-codes', 'Discount Codes'],
    'intake-questions' => ['admin.intake-questions', 'Intake Questions'],
    'leads' => ['admin.leads', 'Leads'],
    'specialist-calls' => ['admin.specialist-calls', 'Specialist Calls'],
    'ACCOUNTS_GROUP' => null,
    'plan-changes' => ['admin.plan-changes', 'Plan Change Requests', 'NEW', \App\Models\PlanChangeRequest::whereNotNull('change_type')->whereIn('status', [\App\Models\PlanChangeRequest::PENDING, \App\Models\PlanChangeRequest::MORE_INFO])->count()],
    'orders' => ['admin.orders', 'Orders'],
    'payment-logs' => ['admin.payment-logs', 'Payment Logs'],
    'lms-requests' => ['admin.lms-requests', 'LMS Requests'],
    'activity-log' => ['admin.activity-log', 'Activity Log'],
    'SETTINGS_GROUP' => null,
    // 'questionnaires' => ['admin.questionnaires', 'Questionnaires'],
    ] as $key => $item)
    @if($key === 'SETTINGS_GROUP')
    <div x-data="{ open: {{ $inSettings ? 'true' : 'false' }} }" data-settings-menu>
        <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open"
            class="flex w-full items-center justify-between rounded-lg px-3.5 py-2 text-left text-sm font-semibold transition-colors {{ $inSettings ? 'text-navy' : 'text-empower-muted' }} hover:bg-page">
            <span>Settings</span>
            <svg class="h-4 w-4 transition-transform" x-bind:class="open ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5" /></svg>
        </button>
        <div x-show="open" x-cloak x-collapse class="mt-1 flex flex-col gap-0.5 pl-2">
            @foreach($settingsItems as $name => [$label, $badge])
            @php $on = $routeName === $name; @endphp
            <a href="{{ route($name) }}" wire:navigate @if($mobile) x-on:click="adminSidebarOpen = false" @endif
                class="flex items-center justify-between rounded-lg px-3.5 py-2 text-sm font-semibold transition-colors {{ $on ? 'bg-navy text-white' : 'text-empower-muted hover:bg-page' }}">
                <span>{{ $label }}</span>
                <span class="rounded-full bg-[#fdf1d6] px-2 py-0.5 text-[0.65rem] font-extrabold tracking-wide text-[#7a4d00]">{{ $badge }}</span>
            </a>
            @endforeach
        </div>
    </div>
    @elseif($key === 'ACCOUNTS_GROUP')
    <div x-data="{ open: {{ $inGroup ? 'true' : 'false' }} }" data-accounts-users-menu>
        <button type="button" x-on:click="open = ! open" x-bind:aria-expanded="open"
            class="flex w-full items-center justify-between rounded-lg px-3.5 py-2 text-left text-sm font-semibold transition-colors {{ $inGroup ? 'text-navy' : 'text-empower-muted' }} hover:bg-page">
            <span>Accounts &amp; Users</span>
            <svg class="h-4 w-4 transition-transform" x-bind:class="open ? 'rotate-180' : ''" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 8 5 5 5-5"/></svg>
        </button>
        <div x-show="open" x-cloak x-collapse class="mt-1 flex flex-col gap-0.5 pl-2">
            @foreach($groupItems as $name => [$label, $count])
            @php $on = $routeName === $name || ($name !== 'admin.accounts' && str_starts_with($routeName, $name.'.')) || ($name === 'admin.accounts' && $routeName === 'admin.accounts.show'); @endphp
            <a href="{{ route($name) }}" wire:navigate @if($mobile) x-on:click="adminSidebarOpen = false" @endif
                class="flex items-center justify-between rounded-lg px-3.5 py-2 text-sm font-semibold transition-colors {{ $on ? 'bg-navy text-white' : 'text-empower-muted hover:bg-page' }}">
                <span>{{ $label }}</span>
                @if($count !== null)
                <span class="rounded-full px-2 py-0.5 text-xs font-bold {{ $on ? 'bg-white/20 text-white' : 'bg-[#e6eef6] text-empower-muted' }}">{{ $count }}</span>
                @endif
            </a>
            @endforeach
        </div>
    </div>
    @else
    @php [$route, $label] = $item; $badge = $item[2] ?? null; $count = $item[3] ?? null; @endphp
    <a href="{{ route($route) }}" wire:navigate @if($mobile) x-on:click="adminSidebarOpen = false" @endif
        class="rounded-lg px-3.5 py-2 text-sm font-semibold transition-colors {{ $active === $key ? 'bg-navy text-white' : 'text-empower-muted hover:bg-page' }}">
        <span class="flex items-center justify-between gap-2"><span>{{ $label }}</span>@if($badge || $count)<span class="flex items-center gap-1.5">@if($badge)<span class="rounded-full bg-[#fdf1d6] px-2 py-0.5 text-[0.65rem] font-extrabold tracking-wide text-[#7a4d00]">{{ $badge }}</span>@endif @if($count)<span data-plan-change-count class="rounded-full px-2 py-0.5 text-xs font-bold {{ $active === $key ? 'bg-white/20 text-white' : 'bg-[#e6eef6] text-empower-muted' }}">{{ $count }}</span>@endif</span>@endif</span>
    </a>
    @endif
    @endforeach
</nav>
