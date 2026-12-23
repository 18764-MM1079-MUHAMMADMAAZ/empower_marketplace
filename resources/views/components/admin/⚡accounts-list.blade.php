<?php

use App\Enums\AccountIntakeStatus;
use App\Enums\BillingCycle;
use App\Enums\ReminderCategory;
use App\Exports\AccountsExport;
use App\Models\Account;
use App\Models\ReminderSetting;
use App\Services\AccountIntake;
use App\Services\AccountMetrics;
use App\Services\IntakeReminders;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Accounts & Users > Accounts: every account with its plan, people and intake status. Search, plan
 * and intake-status filters, grouping by plan or domain, column sorting and an Excel export.
 */
new class extends Component
{
    public const PLANS = [
        'Essential Compliance' => '#8da2b5', 'Professional Compliance' => '#2299dd',
        'Advanced Compliance' => '#1a9a68', 'Complete Compliance' => '#0e3a61',
    ];

    /** Status filter key => [intake status or special, label]. */
    public const STATUSES = [
        'draft' => 'Incomplete', 'sub' => 'Review pending', 'reo' => 'Sent back for resubmission',
        'lock' => 'Approved', 'rej' => 'Rejected', 'overdue' => 'Reminder due',
    ];

    private const BY_KEY = [
        'draft' => AccountIntakeStatus::Incomplete,
        'sub' => AccountIntakeStatus::ReviewPending, 'reo' => AccountIntakeStatus::SentBack,
        'lock' => AccountIntakeStatus::Approved, 'rej' => AccountIntakeStatus::Rejected,
    ];

    #[Url(as: 'domain')]
    public string $domain = 'all';

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'plan')]
    public string $plan = 'all';

    /** Comma separated status keys (draft, sub, reo, lock, rej, overdue). */
    #[Url(as: 'status')]
    public string $status = '';

    #[Url(as: 'group')]
    public string $group = 'plan';

    /** Only accounts with a package change request waiting. */
    #[Url(as: 'pkgreq')]
    public bool $pkgReq = false;

    public string $sortKey = 'name';

    public int $sortDir = 1;

    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        if ($this->domain !== 'all' && ! array_key_exists($this->domain, Account::DOMAINS)) {
            $this->domain = 'all';
        }
        if ($this->plan !== 'all' && ! array_key_exists($this->plan, self::PLANS)) {
            $this->plan = 'all';
        }
        if (! in_array($this->group, ['plan', 'domain', 'none'], true)) {
            $this->group = 'plan';
        }
    }

    /** @return list<string> */
    public function statusKeys(): array
    {
        // "ns" (not started) is now part of Incomplete: an old bookmarked link still works.
        return array_values(array_unique(array_filter(array_map(fn ($k) => $k === 'ns' ? 'draft' : $k, explode(',', $this->status)), fn ($k) => isset(self::BY_KEY[$k]) || $k === 'overdue')));
    }

    public function toggleStatus(string $key): void
    {
        $keys = $this->statusKeys();
        $keys = in_array($key, $keys, true) ? array_values(array_diff($keys, [$key])) : [...$keys, $key];
        $this->status = implode(',', $keys);
    }

    public function clearStatus(): void
    {
        $this->status = '';
    }

    public function sort(string $key): void
    {
        $this->sortDir = $this->sortKey === $key ? -$this->sortDir : 1;
        $this->sortKey = $key;
    }

    #[Computed]
    public function everyone(): Collection
    {
        return app(AccountMetrics::class)->rows();
    }

    /** The accounts after the domain, search, plan and status filters. */
    #[Computed]
    public function accounts(): Collection
    {
        $q = mb_strtolower(trim($this->search));
        $keys = $this->statusKeys();

        $rows = $this->everyone->filter(function (array $r) use ($q, $keys) {
            if ($this->domain !== 'all' && $r['source'] !== $this->domain) {
                return false;
            }
            if ($this->plan !== 'all' && $r['plan'] !== $this->plan) {
                return false;
            }
            if ($this->pkgReq && ! $r['pkgRequest']) {
                return false;
            }
            if ($q !== '') {
                $p = $r['account']->practices->first();
                $hay = mb_strtolower($r['account']->pid.' '.$r['account']->displayPid().' '.$r['account']->displayName().' '.($p?->address).' '.($p?->specialty));
                if (! str_contains($hay, $q)) {
                    return false;
                }
            }
            if ($keys) {
                return (bool) array_filter($keys, fn ($k) => $k === 'overdue' ? $r['state']->due : $r['intake'] === self::BY_KEY[$k]);
            }

            return true;
        });

        return $this->sorted($rows);
    }

    private function sorted(Collection $rows): Collection
    {
        $get = match ($this->sortKey) {
            'pid' => fn ($r) => $r['account']->displayPid(),
            'dom' => fn ($r) => $r['account']->domainLabel(),
            'pkg' => fn ($r) => array_search($r['plan'], array_keys(self::PLANS), true) === false ? 9 : array_search($r['plan'], array_keys(self::PLANS), true),
            'users' => fn ($r) => $r['users'],
            'prov' => fn ($r) => $r['providers'],
            'stage' => fn ($r) => $this->rank($r),
            'last' => fn ($r) => $r['state']->daysSinceLastEmail ?? 9999,
            'ast' => fn ($r) => ['active' => 0, 'suspended' => 1, 'inactive' => 2][$r['account']->status->value],
            default => fn ($r) => mb_strtolower($r['account']->displayName()),
        };

        $sorted = $rows->sort(function ($a, $b) use ($get) {
            return (($get($a) <=> $get($b)) * $this->sortDir) ?: strcasecmp($a['account']->displayName(), $b['account']->displayName());
        });

        return $sorted->values();
    }

    private function rank(array $r): int
    {
        return match ($r['intake']) {
            AccountIntakeStatus::Incomplete => 1 + (int) $r['step'],
            AccountIntakeStatus::SentBack => 4,
            AccountIntakeStatus::ReviewPending => 5,
            default => 6,
        };
    }

    public function export()
    {
        $intake = app(AccountIntake::class);
        $reminders = app(IntakeReminders::class);

        $rows = $this->accounts->map(function (array $r) use ($intake, $reminders) {
            /** @var Account $a */
            $a = $r['account'];
            $p = $a->practices->first();
            $adm = $r['admin'];
            $e = $r['lastEmail'];
            $order = $a->orders()->latest('orders.id')->first();
            $approvedOn = $r['intake'] === AccountIntakeStatus::Approved ? $intake->submission($a)?->reviewed_at : null;
            $category = $r['state']->category ? ReminderCategory::from($r['state']->category) : null;
            $schedule = $category ? $reminders->scheduleFor($a, ReminderSetting::for($category)) : null;
            $every = fn ($n) => $n === 7 ? 'week' : ($n === 30 ? 'month' : ($n === 1 ? 'day' : $n.' days'));

            return [
                $a->displayPid(), $p?->legal_practice_name ?: $a->displayName(), $p?->dba_name, $p?->practice_type, $p?->specialty,
                $a->domainLabel(), $r['plan'], $order?->billing_cycle ? 'Yearly' : null,
                $order?->billing_cycle ? ($order->billing_cycle === BillingCycle::Annual ? 'Yearly' : 'Monthly') : null,
                $order?->next_bill_date?->format('Y-m-d'),
                $a->isPartner() ? 'Billed with the '.$a->domainLabel().' plan' : 'Card on file, billed by the Marketplace',
                $r['providers'], $r['users'], $r['admins'], $r['users'] - $r['admins'], $adm?->name, $adm?->email,
                $r['intake']->label(), $approvedOn?->format('Y-m-d'), $approvedOn?->copy()->addYear()->format('Y-m-d'),
                $r['state']->due ? 'Yes' : 'No', $e?->kind, $e?->sent_at?->format('Y-m-d'), $r['sent'],
                $schedule ? 'Every '.$every($schedule->every).' for the first '.$schedule->window.' days, then '.($schedule->after ? 'every '.$every($schedule->after) : 'no more reminders') : 'None',
                ($p?->complianceTeamCount() ?? 0).'/5',
                $p?->compliance_hotline_number, $p?->npi_number, $p?->tax_id, $p?->partner_plan,
                $p?->main_phone ?: $p?->phone, $p?->main_email, $p?->address, implode('; ', $p?->locationsList() ?? []),
                $a->status->label(), $a->created_at?->format('Y-m-d'),
            ];
        });

        return Excel::download(new AccountsExport($rows), 'accounts-'.now()->format('Y-m-d').'.xlsx');
    }
};
?>

@php
    $A = $this->accounts;
    $all = $this->everyone;
    $plans = $this::PLANS;
    $keys = $this->statusKeys();
    $plural = fn ($n, $w) => $n.' '.$w.($n === 1 ? '' : 's');
    $showDom = $group !== 'domain';
    $accountUrl = fn ($r) => route('admin.accounts.show', $r['account']->id);
    $steps = AccountIntake::STEPS;
    $sortable = function (string $key, string $label, string $cls = '') {
        $on = $this->sortKey === $key;

        return '<th class="sortable '.$cls.'" wire:click="sort(\''.$key.'\')" aria-sort="'.($on ? ($this->sortDir > 0 ? 'ascending' : 'descending') : 'none').'">'.$label.'<span class="sa" aria-hidden="true">'.($on ? ($this->sortDir > 0 ? '↑' : '↓') : '').'</span></th>';
    };
    $statusLabel = fn ($k) => $this::STATUSES[$k] ?? 'Incomplete';
    $menu = array_keys($this::STATUSES) + [];
    foreach ($keys as $k) { if (! isset($this::STATUSES[$k])) { $menu[] = $k; } }
    $btnLabel = 'Practice Intake Status: '.(! $keys ? 'All' : (count($keys) === 1 ? $statusLabel($keys[0]) : count($keys).' selected'));
    $totals = ['prov' => $A->sum('providers'), 'users' => $A->sum('users')];
    $row = function (array $r) use ($showDom, $steps, $plans, $plural, $accountUrl) {
        $a = $r['account']; $e = $r['lastEmail'];
        [$bc, $bl] = match ($r['intake']) {
            AccountIntakeStatus::Incomplete => ['b-warn', 'Incomplete'],
            AccountIntakeStatus::ReviewPending => ['b-pri', 'Review pending'], AccountIntakeStatus::SentBack => ['b-warn', 'Sent back'],
            AccountIntakeStatus::Rejected => ['b-bad', 'Rejected'], AccountIntakeStatus::Approved => ['b-ok', 'Approved'],
        };
        return compact('r', 'a', 'e', 'bc', 'bl');
    };
@endphp

<div class="au" x-data="{ full: false }" x-on:keydown.escape.window="full = false" x-bind:class="full && 'au-full'">
<div class="pg">
    <div class="pghead">
        <div>
            <nav class="crumbs" aria-label="Breadcrumb"><span>Accounts &amp; Users</span><span aria-hidden="true">/</span><span>Accounts</span></nav>
            <h1>Accounts</h1>
        </div>
        <div class="pgact">
            <div data-tour="domain" class="seg" role="radiogroup" aria-label="Domain">
                @foreach (['all' => 'All domains', 'talkehr' => 'talkEHR', 'cch' => 'CareCloud', 'marketplace' => 'Marketplace'] as $id => $label)
                    <button type="button" role="radio" aria-checked="{{ $domain === $id ? 'true' : 'false' }}" wire:click="$set('domain', '{{ $id }}')">{{ $label }}<span class="n">{{ $id === 'all' ? $all->count() : $all->where('source', $id)->count() }}</span></button>
                @endforeach
            </div>
            <a class="btn" href="{{ route('admin.intake-reminders') }}">Intake Reminders</a>
            <button data-tour="export" type="button" class="btn xl" wire:click="export"><x-au.icon name="download" />Export to Excel</button>
            <button data-tour="new" type="button" class="btn pri" x-on:click="$dispatch('open-account-form', { domain: '{{ $domain === 'all' ? '' : $domain }}' })"><x-au.icon name="plus" />New account</button>
        </div>
    </div>

    <div class="fbar" data-tour="filter">
        <div class="search">
            <x-au.icon name="search" />
            <input class="inp" type="search" placeholder="Search practice ID, name, city or specialty" wire:model.live.debounce.300ms="search" aria-label="Search accounts" autocomplete="off">
        </div>
        <select class="sel" aria-label="Plan" wire:model.live="plan">
            <option value="all">All plans</option>
            @foreach ($plans as $name => $c)<option value="{{ $name }}">{{ $name }}</option>@endforeach
        </select>
        <div class="msel" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape="open = false">
            <button type="button" class="sel mbtn {{ $keys ? 'on' : '' }}" x-on:click="open = ! open" aria-haspopup="true" x-bind:aria-expanded="open" title="{{ $btnLabel }}">{{ $btnLabel }}</button>
            <div class="mpop" role="group" aria-label="Practice intake status" x-show="open" x-cloak>
                @foreach ($menu as $k)
                    <label><input type="checkbox" wire:click="toggleStatus('{{ $k }}')" @checked(in_array($k, $keys, true))><span>{{ $statusLabel($k) }}</span></label>
                @endforeach
                <div class="mpf"><button type="button" class="lnk" wire:click="clearStatus" @disabled(! $keys)>Clear</button><button type="button" class="btn sm pri" x-on:click="open = false">Done</button></div>
            </div>
        </div>
        @php $waiting = $all->filter(fn ($r) => $r['pkgRequest'])->count(); @endphp
        <button type="button" class="sel mbtn {{ $pkgReq ? 'on' : '' }}" style="max-width:none;width:auto" wire:click="$toggle('pkgReq')" aria-pressed="{{ $pkgReq ? 'true' : 'false' }}" title="Only accounts with a package change request waiting">Change requested<span class="n" style="margin-left:6px">{{ $waiting }}</span></button>
        <span class="sp"></span>
        <span class="flab" id="ag-l">Group by</span>
        <div class="seg" role="radiogroup" aria-labelledby="ag-l">
            @foreach (['plan' => 'Plan', 'domain' => 'Domain', 'none' => 'None'] as $k => $l)
                <button type="button" role="radio" aria-checked="{{ $group === $k ? 'true' : 'false' }}" wire:click="$set('group', '{{ $k }}')">{{ $l }}</button>
            @endforeach
        </div>
        <button type="button" class="btn sm xbtn" x-on:click="full = ! full" x-bind:aria-pressed="full" x-bind:title="full ? 'Exit full screen (Esc)' : 'Show the table on the whole screen'">
            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path x-show="! full" d="M2 6V2h4M14 6V2h-4M2 10v4h4M14 10v4h-4"/><path x-show="full" x-cloak d="M6 2v4H2M10 2v4h4M6 14v-4H2M10 14v-4h4"/></svg>
            <span x-text="full ? 'Exit full screen' : 'Full screen'"></span>
        </button>
    </div>

    <section class="card tcard" data-tour="table">
        @if ($A->isEmpty())
            <p class="empty">No accounts match these filters.</p>
        @else
            @php
                $groups = match ($group) {
                    'plan' => collect($plans)->map(fn ($c, $n) => ['label' => '<b style="display:inline-flex;align-items:center;gap:8px"><i class="pdot" style="background:'.$c.'"></i>'.e($n).'</b>', 'rows' => $A->where('plan', $n)])
                        ->merge($A->whereNull('plan')->isNotEmpty() ? ['none' => ['label' => '<b>No plan yet</b>', 'rows' => $A->whereNull('plan')]] : []),
                    'domain' => collect(Account::DOMAINS)->map(fn ($n, $id) => ['label' => '<b>'.e($n).'</b>', 'rows' => $A->where('source', $id)]),
                    default => collect(['all' => ['label' => '', 'rows' => $A]]),
                };
            @endphp
            <div class="tscroll au-tscroll"><table class="dt stack">
                <thead><tr>
                    {!! $sortable('pid', 'Practice ID') !!}{!! $sortable('name', 'Account') !!}@if ($showDom){!! $sortable('dom', 'Domain') !!}@endif{!! $sortable('pkg', 'Plan') !!}{!! $sortable('prov', 'Billable providers', 'num') !!}{!! $sortable('users', 'Users', 'num') !!}{!! $sortable('stage', 'Practice Intake Status') !!}{!! $sortable('last', 'Last email', 'hm') !!}{!! $sortable('ast', 'Account Status') !!}
                </tr></thead>
                <tbody>
                @foreach ($groups as $g)
                    @continue($g['rows']->isEmpty())
                    @if ($group !== 'none')
                        @php $gc = $g['rows']->filter(fn ($r) => $r['intake'] === AccountIntakeStatus::Approved)->count(); @endphp
                        <tr class="grp"><td colspan="{{ $showDom ? 9 : 8 }}">{!! $g['label'] !!}{{ $plural($g['rows']->count(), 'account') }}, {{ $plural($g['rows']->sum('providers'), 'billable provider') }}, {{ $plural($g['rows']->sum('users'), 'user') }}, intake approved {{ $gc }}/{{ $g['rows']->count() }}</td></tr>
                    @endif
                    @foreach ($g['rows'] as $r)
                        @php extract($row($r)); $adm = $r['admins']; $cl = $r['users'] - $adm; @endphp
                        <tr class="row" data-href="{{ $accountUrl($r) }}" data-href-enter tabindex="0" wire:key="acct-{{ $a->id }}">
                            <td class="pid">{{ $a->displayPid() }}</td>
                            <td class="w260"><div class="cell2"><b>{{ $a->displayName() }}</b></div></td>
                            @if ($showDom)<td><span class="bdg b-neu">{{ $a->domainLabel() }}</span></td>@endif
                            <td>@if ($r['plan'])<span class="bdg b-pri" title="{{ $r['plan'] }}"><i class="pdot" style="background:{{ $plans[$r['plan']] ?? 'var(--pri)' }};width:8px;height:8px"></i>{{ str_replace(' Compliance', '', $r['plan']) }}</span>@else<span class="m">No plan yet</span>@endif @if ($r['pkgRequest'])<span class="bdg b-warn" title="{{ $r['pkgRequest']->from?->name ?? 'No plan' }} → {{ $r['pkgRequest']->to->name }}, requested {{ $r['pkgRequest']->created_at->format('M j') }}">Change requested</span>@endif</td>
                            <td class="num"><b style="color:var(--navy)">{{ $r['providers'] }}</b></td>
                            <td class="num"><div class="cell2"><b>{{ $r['users'] }}</b><small>{{ $plural($adm, 'admin') }}, {{ $cl }} {{ $cl === 1 ? 'client' : 'clients' }}</small></div></td>
                            <td><div class="pst"><span class="bdg {{ $bc }}">{{ $bl }}</span>@if ($r['state']->due)<span class="bdg b-bad"><x-au.icon name="alert" />Reminder due</span>@endif</div></td>
                            <td class="nw hm">
                                @if ($r['intake']->isDone())<span class="m">Not needed</span>
                                @elseif ($e)<div class="cell2"><b style="font-weight:500">{{ $r['state']->daysSinceLastEmail <= 0 ? 'Today' : ($r['state']->daysSinceLastEmail === 1 ? 'Yesterday' : $r['state']->daysSinceLastEmail.' days ago') }}</b><small>{{ $e->kind }}</small></div>
                                @else<span class="m">Never</span>@endif
                            </td>
                            <td><span class="bdg {{ ['active' => 'b-ok', 'suspended' => 'b-bad', 'inactive' => 'b-neu'][$a->status->value] }}">{{ $a->status->label() }}</span></td>
                        </tr>
                    @endforeach
                @endforeach
                </tbody>
            </table></div>
        @endif
        <div class="tfoot"><span>Showing {{ $plural($A->count(), 'account') }} with {{ $plural($totals['prov'], 'billable provider') }} and {{ $plural($totals['users'], 'user') }} in {{ $domain === 'all' ? 'all domains' : (Account::DOMAINS[$domain] ?? $domain) }}</span><span>Click a column title to sort. Click a row to manage the account.</span></div>
    </section>
</div>
<livewire:admin.account-form />
</div>
