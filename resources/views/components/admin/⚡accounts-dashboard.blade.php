<?php

use App\Enums\AccountIntakeStatus;
use App\Models\Account;
use App\Services\AccountMetrics;
use App\Services\AccountIntake;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Accounts & Users dashboard: the plan, domain and intake figures for every account (or one domain),
 * and the accounts still waiting on their practice. Figures come from AccountMetrics.
 */
new class extends Component
{
    /** all, talkehr, cch or marketplace; kept in the URL. */
    #[Url(as: 'domain')]
    public string $domain = 'all';

    public const PLANS = [
        'Essential Compliance' => ['#8da2b5', 'Screening and hotline'],
        'Professional Compliance' => ['#2299dd', 'Adds program, policies and training'],
        'Advanced Compliance' => ['#1a9a68', 'Adds audit, risk assessment and meetings'],
        'Complete Compliance' => ['#0e3a61', 'Custom program, officer support'],
    ];

    /** Intake status => [key, label, colour, text colour on the stacked bar]. */
    public const STATUS = [
        'not_started' => ['ns', 'Not started', 'var(--c-ns)', '#0e3a61'],
        'incomplete' => ['draft', 'Incomplete', 'var(--c-dr)', '#fff'],
        'sent_back' => ['reo', 'Sent back', 'var(--c-od)', '#fff'],
        'review_pending' => ['sub', 'Review pending', 'var(--c-sb)', '#fff'],
        'approved' => ['lock', 'Approved', 'var(--c-lk)', '#fff'],
        'rejected' => ['rej', 'Rejected', 'var(--c-rj)', '#fff'],
    ];

    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $this->normaliseDomain();
    }

    public function updatedDomain(): void
    {
        $this->normaliseDomain();
    }

    private function normaliseDomain(): void
    {
        if ($this->domain !== 'all' && ! array_key_exists($this->domain, Account::DOMAINS)) {
            $this->domain = 'all';
        }
    }

    public function remind(int $accountId, \App\Services\IntakeReminderSender $sender): void
    {
        $account = Account::findOrFail($accountId);
        $sent = $sender->send($account);

        $this->dispatch('toast', message: $sent ? "Reminder sent to {$sent} ".($sent === 1 ? 'person' : 'people').' at '.$account->displayName().'.' : 'Nothing to send: the intake is not with the practice, or no one active can be emailed.', type: $sent ? 'success' : 'error');
        unset($this->all, $this->scope);
    }

    public function sendDue(\App\Services\IntakeReminderSender $sender): void
    {
        $ids = $this->scope->filter(fn ($r) => $r['state']->due)->map(fn ($r) => $r['account']->id);
        $emails = 0;
        $accounts = 0;
        foreach (Account::whereIn('id', $ids)->get() as $account) {
            $n = $sender->send($account);
            $emails += $n;
            $accounts += $n > 0 ? 1 : 0;
        }

        $this->dispatch('toast', message: $emails ? "Sent {$emails} reminders to {$accounts} accounts." : 'Nothing was due.', type: $emails ? 'success' : 'error');
        unset($this->all, $this->scope);
    }

    /** Every account (all domains), so the domain switch and the domain summary always show the whole picture. */
    #[Computed]
    public function all(): Collection
    {
        return app(AccountMetrics::class)->rows();
    }

    /** The accounts the dashboard is scoped to. */
    #[Computed]
    public function scope(): Collection
    {
        return $this->domain === 'all' ? $this->all : $this->all->where('source', $this->domain)->values();
    }
};
?>

@php
    $A = $this->scope;
    $all = $this->all;
    $plans = $this::PLANS;
    $statusMap = $this::STATUS;
    $key = fn ($row) => $statusMap[$row['intake']->value][0];
    $count = fn ($rows, $status) => $rows->filter(fn ($r) => $r['intake'] === $status)->count();
    $pc = fn ($n, $t) => $t ? (int) round($n / $t * 100) : 0;
    $plural = fn ($n, $w) => $n.' '.$w.($n === 1 ? '' : 's');
    $accountsUrl = fn (array $q = []) => route('admin.accounts', array_filter($q + ['domain' => $domain === 'all' ? null : $domain]));
    $accountUrl = fn ($row) => route('admin.accounts.show', $row['account']->id);
    $domains = [
        'talkehr' => ['talkEHR', 'SSO domain'],
        'cch' => ['CareCloud', 'SSO domain'],
        'marketplace' => ['Marketplace', 'Direct sign-up'],
    ];
    $stats = function ($rows) {
        return [
            'acc' => $rows->count(), 'usr' => $rows->sum('users'), 'adm' => $rows->sum('admins'), 'prov' => $rows->sum('providers'),
            'comp' => $rows->filter(fn ($r) => $r['intake'] === AccountIntakeStatus::Approved)->count(),
            'rev' => $rows->filter(fn ($r) => $r['intake'] === AccountIntakeStatus::ReviewPending)->count(),
            'pend' => $rows->filter(fn ($r) => ! $r['intake']->isDone())->count(),
            'due' => $rows->filter(fn ($r) => $r['state']->due)->count(),
        ];
    };

    $act = $A->filter(fn ($r) => $r['account']->isActive())->count();
    $sus = $A->filter(fn ($r) => $r['account']->status->value === 'suspended')->count();
    $ina = $A->filter(fn ($r) => $r['account']->status->value === 'inactive')->count();
    $users = $A->sum('users');
    $admins = $A->sum('admins');
    $clients = $users - $admins;
    $prov = $A->sum('providers');
    $provReady = $A->filter(fn ($r) => $r['intake'] === AccountIntakeStatus::Approved)->sum('providers');
    $pending = $A->filter(fn ($r) => ! $r['intake']->isDone());
    $dueCount = $A->filter(fn ($r) => $r['state']->due)->count();
    $waiting = $pending->sortByDesc(fn ($r) => $r['state']->daysSinceLastEmail ?? 9999)->take(40)->values();
    $top = $A->sortByDesc('providers')->take(7)->values();
    $topMax = max(1, (int) $top->max('providers'));
    $scopeLabel = $domain === 'all' ? 'all domains' : ($domains[$domain][0] ?? $domain);
    $tiles = [
        ['approved', 'Approved', 'var(--c-lk)'], ['review_pending', 'Review pending', 'var(--c-sb)'], ['rejected', 'Rejected', 'var(--c-rj)'],
        ['sent_back', 'Sent back for resubmission', 'var(--c-od)'], ['incomplete', 'Incomplete', 'var(--c-dr)'],
    ];
    $steps = \App\Services\AccountIntake::STEPS;
    $badge = function ($row) use ($steps) {
        $s = $row['intake'];
        return match ($s) {
            AccountIntakeStatus::NotStarted => ['b-neu', 'Not started', null],
            AccountIntakeStatus::Incomplete => ['b-warn', 'Incomplete', $row['step'] !== null ? $steps[$row['step']].', '.($row['step'] + 1).'/4' : null],
            AccountIntakeStatus::ReviewPending => ['b-pri', 'Review pending', null],
            AccountIntakeStatus::SentBack => ['b-warn', 'Sent back', 'for resubmission'],
            AccountIntakeStatus::Rejected => ['b-bad', 'Rejected', null],
            AccountIntakeStatus::Approved => ['b-ok', 'Approved', null],
        };
    };
    $progress = fn ($done, $total) => '<div class="mp"><div class="tr"><i class="ab" style="width:'.$pc($done, $total).'%"></i></div><span>'.$done.'/'.$total.'</span></div>';
@endphp

<div class="au">
<div class="pg">
    <div class="pghead">
        <div>
            <h1>Dashboard</h1>
            <p class="psub">Plans, accounts and practice intake for {{ $scopeLabel }}, as of {{ now()->format('M j') }}.</p>
        </div>
        <div class="pgact">
            <div data-tour="domain" class="seg" role="radiogroup" aria-label="Domain">
                @foreach (['all' => 'All domains', 'talkehr' => 'talkEHR', 'cch' => 'CareCloud', 'marketplace' => 'Marketplace'] as $id => $label)
                    <button type="button" role="radio" aria-checked="{{ $domain === $id ? 'true' : 'false' }}" wire:click="$set('domain', '{{ $id }}')">{{ $label }}<span class="n">{{ $id === 'all' ? $all->count() : $all->where('source', $id)->count() }}</span></button>
                @endforeach
            </div>
        </div>
    </div>

    <section data-tour="stats" class="kpis top" aria-label="Key figures">
        <div class="kpi">
            <div class="kl">Accounts</div>
            <div class="kvr"><span class="ki"><x-au.icon name="building" /></span><span class="kv">{{ number_format($A->count()) }}</span></div>
            <div class="kbar"><i class="ab" style="width:{{ $pc($act, $A->count()) }}%"></i></div>
            <div class="ks">{{ $act }} active, {{ $sus }} suspended, {{ $ina }} inactive</div>
        </div>
        <div class="kpi">
            <div class="kl">Users</div>
            <div class="kvr"><span class="ki"><x-au.icon name="users" /></span><span class="kv">{{ number_format($users) }}</span></div>
            <div class="kbar split">
                <i class="ab" style="width:{{ $pc($admins, $users) }}%;background:var(--navy)"></i><i class="ab" style="width:{{ $users ? 100 - $pc($admins, $users) : 0 }}%;background:var(--pri)"></i>
            </div>
            <div class="ks kleg"><span><i style="background:var(--navy)"></i>{{ $plural($admins, 'admin') }}</span><span><i style="background:var(--pri)"></i>{{ $plural($clients, 'client') }}</span></div>
        </div>
        <div class="kpi">
            <div class="kl">Billable providers</div>
            <div class="kvr"><span class="ki"><x-au.icon name="card" /></span><span class="kv">{{ number_format($prov) }}</span></div>
            <div class="kbar"><i class="ab" style="width:{{ $pc($provReady, $prov) }}%"></i></div>
            <div class="ks">{{ number_format($provReady) }} in accounts with intake approved</div>
        </div>
        @php $waitingRows = $A->filter(fn ($r) => $r['pkgRequest']); @endphp
        <a class="kpi" href="{{ route('admin.plan-changes') }}" wire:navigate style="text-decoration:none" aria-label="Package changes waiting: {{ $plural($waitingRows->count(), 'account') }}">
            <div class="kl">Package changes waiting</div>
            <div class="kvr"><span class="ki"><x-au.icon name="layers" /></span><span class="kv">{{ $waitingRows->count() }}</span></div>
            <div class="ks">{{ $waitingRows->count() ? 'Requested, not done yet. Click to see the accounts' : 'No requests waiting' }}</div>
        </a>
        <div class="kpi wide">
            <div class="kl">Practice Intake Submissions</div>
            <div class="kint">
                @foreach ($tiles as [$st, $label, $colour])
                    {{-- Incomplete covers every practice that has not finished its intake: not started and started. --}}
                    @php
                        $n = $count($A, AccountIntakeStatus::from($st)) + ($st === 'incomplete' ? $count($A, AccountIntakeStatus::NotStarted) : 0);
                        $tileFilter = $st === 'incomplete' ? $statusMap['incomplete'][0].','.$statusMap['not_started'][0] : $statusMap[$st][0];
                    @endphp
                    <a class="kit" href="{{ $accountsUrl(['status' => $tileFilter]) }}" aria-label="{{ $label }}: {{ $plural($n, 'account') }}" title="{{ $label }}"><span><i style="background:{{ $colour }}"></i>{{ $label }}</span><b>{{ $n }}</b></a>
                @endforeach
            </div>
        </div>
    </section>

    <div class="dgrid">
        <section data-tour="plans" class="card c12">
            <div class="ch">
                <div><h2>Plan summary</h2><p>Each account is on one of the four Marketplace plans, billed per billable provider. Click a plan to see its accounts.</p></div>
                <a class="lnk" href="{{ $accountsUrl() }}">All accounts by plan</a>
            </div>
            <div class="tscroll"><table class="dt stack">
                <thead><tr><th>Plan</th><th class="num">Accounts</th><th>Share of accounts</th><th class="num">Billable providers</th><th class="num">Users</th><th class="num hm">Review pending</th><th>Intake approved</th></tr></thead>
                <tbody>
                @foreach ($plans as $name => [$colour, $desc])
                    @php $l = $A->where('plan', $name); $s = $stats($l); @endphp
                    <tr class="row" data-href="{{ $accountsUrl(['plan' => $name]) }}">
                        <td><div class="cell2"><b style="display:flex;align-items:center;gap:8px"><i class="pdot" style="background:{{ $colour }}"></i>{{ $name }}</b><small>{{ $desc }}</small></div></td>
                        <td class="num">{{ $s['acc'] }}</td>
                        <td><div class="mp"><div class="tr"><i class="ab" style="width:{{ $pc($s['acc'], $A->count()) }}%;background:{{ $colour }}"></i></div><span>{{ $pc($s['acc'], $A->count()) }}%</span></div></td>
                        <td class="num"><b style="color:var(--navy)">{{ number_format($s['prov']) }}</b></td>
                        <td class="num">{{ $s['usr'] }}</td>
                        <td class="num hm">{{ $s['rev'] }}</td>
                        <td>{!! $progress($s['comp'], $s['acc']) !!}</td>
                    </tr>
                @endforeach
                @php $noPlan = $A->whereNull('plan'); @endphp
                @if ($noPlan->isNotEmpty())
                    @php $s = $stats($noPlan); @endphp
                    <tr class="row">
                        <td><div class="cell2"><b style="display:flex;align-items:center;gap:8px"><i class="pdot" style="background:var(--line)"></i>No plan yet</b><small>No paid order</small></div></td>
                        <td class="num">{{ $s['acc'] }}</td>
                        <td><div class="mp"><div class="tr"><i class="ab" style="width:{{ $pc($s['acc'], $A->count()) }}%;background:var(--line)"></i></div><span>{{ $pc($s['acc'], $A->count()) }}%</span></div></td>
                        <td class="num"><b style="color:var(--navy)">{{ number_format($s['prov']) }}</b></td>
                        <td class="num">{{ $s['usr'] }}</td>
                        <td class="num hm">{{ $s['rev'] }}</td>
                        <td>{!! $progress($s['comp'], $s['acc']) !!}</td>
                    </tr>
                @endif
                @php $t = $stats($A); @endphp
                <tr class="tot">
                    <td>All plans</td><td class="num">{{ $t['acc'] }}</td><td><span class="m">100%</span></td><td class="num">{{ number_format($t['prov']) }}</td><td class="num">{{ $t['usr'] }}</td><td class="num hm">{{ $t['rev'] }}</td><td>{!! $progress($t['comp'], $t['acc']) !!}</td>
                </tr>
                </tbody>
            </table></div>
        </section>

        <section class="card c8 l12">
            <div class="ch"><div><h2>Domain summary</h2><p>Accounts arrive by SSO from talkEHR and CareCloud, or sign up on the Marketplace. Click a row to filter the dashboard.</p></div></div>
            <div class="tscroll"><table class="dt stack">
                <thead><tr><th>Domain</th><th class="num">Accounts</th><th class="num">Users</th><th class="num">Billable providers</th><th>Intake approved</th><th class="num">Review pending</th><th class="num">With the practice</th><th class="num">Reminder due</th></tr></thead>
                <tbody>
                @foreach ($domains as $id => [$name, $sub])
                    @php $s = $stats($all->where('source', $id)); @endphp
                    <tr class="row{{ $domain === $id ? ' sel' : '' }}" wire:click="$set('domain', '{{ $id }}')" tabindex="0">
                        <td><div class="cell2"><b>{{ $name }}</b><small>{{ $sub }}</small></div></td>
                        <td class="num">{{ $s['acc'] }}</td>
                        <td class="num"><div class="cell2"><b>{{ $s['usr'] }}</b><small>{{ $s['adm'] }} admins</small></div></td>
                        <td class="num">{{ $s['prov'] }}</td>
                        <td>{!! $progress($s['comp'], $s['acc']) !!}</td>
                        <td class="num">{{ $s['rev'] }}</td>
                        <td class="num">{{ $s['pend'] }}</td>
                        <td class="num{{ $s['due'] ? ' od' : '' }}">{{ $s['due'] }}</td>
                    </tr>
                @endforeach
                @php $s = $stats($all); @endphp
                <tr class="tot{{ $domain === 'all' ? '' : ' row' }}" @if ($domain !== 'all') wire:click="$set('domain', 'all')" tabindex="0" @endif>
                    <td><div class="cell2"><b>All domains</b></div></td>
                    <td class="num">{{ $s['acc'] }}</td>
                    <td class="num"><div class="cell2"><b>{{ $s['usr'] }}</b><small>{{ $s['adm'] }} admins</small></div></td>
                    <td class="num">{{ $s['prov'] }}</td>
                    <td>{!! $progress($s['comp'], $s['acc']) !!}</td>
                    <td class="num">{{ $s['rev'] }}</td><td class="num">{{ $s['pend'] }}</td><td class="num{{ $s['due'] ? ' od' : '' }}">{{ $s['due'] }}</td>
                </tr>
                </tbody>
            </table></div>
        </section>

        <section class="card c4 l12">
            @php
                $byPlan = $domain !== 'all';
                $groups = $byPlan
                    ? collect($plans)->map(fn ($p, $n) => ['name' => str_replace(' Compliance', '', $n), 'rows' => $A->where('plan', $n)])->filter(fn ($g) => $g['rows']->isNotEmpty())
                    : collect($domains)->map(fn ($d, $id) => ['name' => $d[0], 'rows' => $all->where('source', $id)]);
            @endphp
            <div class="ch"><div><h2>Intake status by {{ $byPlan ? 'plan' : 'domain' }}</h2><p>{{ $byPlan ? 'Accounts on each plan in '.$scopeLabel : 'Accounts in each domain, by practice intake status' }}</p></div></div>
            <div class="cb">
                <div class="sbars">
                    @foreach ($groups as $g)
                        @php $total = $g['rows']->count(); @endphp
                        <span class="l" title="{{ $g['name'] }}">{{ $g['name'] }}</span>
                        <div class="stk">
                            @foreach ($statusMap as $sv => [$k2, $n2, $colour, $tc])
                                @php $v = $g['rows']->filter(fn ($r) => $r['intake']->value === $sv)->count(); $w = $total ? $v / $total * 100 : 0; @endphp
                                @if ($v)<i class="ab" style="width:{{ round($w, 2) }}%;background:{{ $colour }};color:{{ $tc }}" data-tip="{{ $g['name'] }}&#10;{{ $n2 }}: {{ $v }} of {{ $plural($total, 'account') }}">{{ $w >= 9 ? $v : '' }}</i>@endif
                            @endforeach
                        </div>
                        <span class="v">{{ $total }}</span>
                    @endforeach
                </div>
                <div class="lgd">@foreach ($statusMap as [$k2, $n2, $colour])<span><i style="background:{{ $colour }}"></i>{{ $n2 }}</span>@endforeach</div>
            </div>
        </section>

        <section class="card c12">
            <div class="ch"><div><h2>Top accounts by billable providers</h2><p>{{ number_format($prov) }} billable providers across {{ $plural($A->count(), 'account') }}</p></div><a class="lnk" href="{{ $accountsUrl() }}">All accounts</a></div>
            <div class="cb">
                @if ($top->isEmpty())
                    <p class="empty">No accounts.</p>
                @else
                    <div class="hb">
                        @foreach ($top as $r)
                            <a class="l lk" href="{{ $accountUrl($r) }}" title="{{ $r['account']->displayName() }}" style="font-weight:500;color:var(--text)">{{ $r['account']->displayName() }}</a>
                            <div class="t"><i class="ab" style="width:{{ round($r['providers'] / $topMax * 100, 2) }}%;background:{{ $plans[$r['plan']][0] ?? 'var(--c-ns)' }}" data-tip="{{ $r['account']->displayName() }}&#10;{{ $r['providers'] }} billable providers, {{ str_replace(' Compliance', '', $r['plan'] ?? 'no plan') }}"></i></div>
                            <span class="v">{{ $r['providers'] }}</span>
                        @endforeach
                    </div>
                @endif
            </div>
        </section>

        <section data-tour="waiting" class="card c12">
            <div class="ch">
                <div><h2>Submissions waiting on the practice</h2><p>{{ $plural($pending->count(), 'account') }} not started, incomplete or sent back for resubmission. Reminders go to each practice's admins and office manager, on the schedule and email draft set for its category on Intake Reminders. Not started submissions get the invitation only.</p></div>
                <div class="ca">
                    <a class="btn sm" href="{{ route('admin.intake-reminders') }}">Intake Reminders</a>
                    <button type="button" class="btn sm pri" wire:click="sendDue" wire:confirm="Send {{ $plural($dueCount, 'reminder') }} now?" @disabled(! $dueCount)><x-au.icon name="send" />Send {{ $dueCount }} due {{ $dueCount === 1 ? 'reminder' : 'reminders' }}</button>
                    <a class="lnk" href="{{ $accountsUrl(['status' => 'ns,draft,reo']) }}">View all</a>
                </div>
            </div>
            @if ($waiting->isEmpty())
                <p class="empty">No intake is waiting on a practice.</p>
            @else
                <div class="tscroll h340"><table class="dt stack">
                    <thead><tr><th>Account</th><th class="hm">Plan</th><th>Practice Intake Status</th><th class="hs">Admin</th><th class="hs">Last email</th><th class="num">Days</th><th class="hm">Next reminder</th><th class="num hs">Sent</th><th class="num"><span class="vh">Action</span></th></tr></thead>
                    <tbody>
                    @foreach ($waiting as $r)
                        @php
                            [$bc, $bl, $bx] = $badge($r);
                            $st = $r['state']; $ad = $r['admin']; $e = $r['lastEmail']; $acc = $r['account'];
                            $custom = $acc->reminder_window_days !== null || $acc->reminder_every_days !== null || $acc->reminder_after_every_days !== null;
                        @endphp
                        <tr class="row" data-href="{{ $accountUrl($r) }}" data-href-enter tabindex="0">
                            <td class="w180"><div class="cell2"><b>{{ $acc->displayName() }}</b><small>{{ $acc->domainLabel() }}, {{ $plural($r['providers'], 'provider') }}</small></div></td>
                            <td class="hm">@if ($r['plan'])<span class="bdg b-pri" title="{{ $r['plan'] }}"><i class="pdot" style="background:{{ $plans[$r['plan']][0] ?? 'var(--pri)' }};width:8px;height:8px"></i>{{ $r['plan'] }}</span>@else<span class="m">No plan yet</span>@endif</td>
                            <td><span class="pst"><span class="bdg {{ $bc }}">{{ $bl }}</span>@if ($bx)<span class="stepx">{{ $bx }}</span>@endif</span></td>
                            <td class="hs w180">@if ($ad)<div class="cell2"><b style="font-weight:500">{{ $ad->name }}</b><small>{{ $ad->email }}</small></div>@else<span class="m">No admin</span>@endif</td>
                            <td class="nw hs"><div class="cell2"><b style="font-weight:500">{{ $e ? $e->sent_at->format('M j') : 'Never' }}</b><small>{{ $e?->kind }}</small></div></td>
                            <td class="num">@if ($st->daysSinceLastEmail === null)—@else<span class="bdg {{ $st->due ? 'b-bad' : 'b-neu' }}">{{ $st->daysSinceLastEmail }}d</span>@endif</td>
                            <td class="nw hm">
                                @if ($st->category === null)
                                    <span class="m" title="Not started submissions get no reminders, only the invitation">No reminders</span>
                                @elseif ($st->nextInDays === null)
                                    <span class="m">{{ ! $st->canRemind ? 'Paused' : 'Schedule ended' }}</span>
                                @elseif ($st->nextInDays === 0)
                                    <span class="bdg b-bad">Due today</span>
                                @else
                                    <div class="cell2"><b style="font-weight:500">{{ now()->addDays($st->nextInDays)->format('M j') }}</b><small>in {{ $plural($st->nextInDays, 'day') }}{{ $custom ? ', custom' : '' }}</small></div>
                                @endif
                            </td>
                            <td class="num hs">{{ $r['sent'] }}</td>
                            <td class="num">@if ($st->category !== null && $st->canRemind)<button type="button" class="btn sm" data-row-stop wire:click="remind({{ $acc->id }})" wire:confirm="Send the reminder to {{ $acc->displayName() }} now?"><x-au.icon name="send" />Remind</button>@else<span class="m">{{ $st->category === null ? 'No reminders' : 'Paused' }}</span>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </section>
    </div>
</div>
</div>
