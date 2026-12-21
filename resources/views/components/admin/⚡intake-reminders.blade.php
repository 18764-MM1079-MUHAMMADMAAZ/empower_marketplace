<?php

use App\Enums\ReminderCategory;
use App\Exports\IntakeReminderLogExport;
use App\Models\Account;
use App\Models\IntakeEmail;
use App\Models\ReminderSetting;
use App\Services\AccountIntake;
use App\Services\AccountMetrics;
use App\Services\AccountRecipients;
use App\Services\IntakeReminderEmail;
use App\Services\IntakeReminderSchedule;
use App\Services\IntakeReminderSender;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Accounts & Users > Intake Reminders: the schedule and email draft for each category (Incomplete,
 * Sent back), a live preview, who is due, and the log of every reminder sent.
 */
new class extends Component
{
    #[Url(as: 'tab')]
    public string $category = 'draft';

    #[Url(as: 'domain')]
    public string $domain = 'all';

    /** Unsaved edits per category: on, win, e1, e2, subj, body. */
    public array $drafts = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        if (! ReminderCategory::tryFrom($this->category)) {
            $this->category = 'draft';
        }
        if ($this->domain !== 'all' && ! array_key_exists($this->domain, Account::DOMAINS)) {
            $this->domain = 'all';
        }
        foreach (ReminderCategory::cases() as $c) {
            $this->drafts[$c->value] = $this->saved($c->value);
        }
    }

    /** @return array{on: bool, win: int, e1: int, e2: int, subj: string, body: string} */
    private function saved(string $category): array
    {
        $s = ReminderSetting::for(ReminderCategory::from($category));

        return ['on' => $s->enabled, 'win' => $s->window_days, 'e1' => $s->every_days, 'e2' => $s->after_every_days, 'subj' => $s->subject, 'body' => $s->body];
    }

    public function cat(): ReminderCategory
    {
        return ReminderCategory::from($this->category);
    }

    /** The draft on screen differs from what is saved. */
    public function isDirty(string $category): bool
    {
        $d = $this->drafts[$category];

        return [(bool) $d['on'], (int) $d['win'], (int) $d['e1'], (int) $d['e2'], trim((string) $d['subj']), trim((string) $d['body'])]
            !== array_values($this->saved($category));
    }

    public function pick(string $field, int $value): void
    {
        if (in_array($field, ['win', 'e1', 'e2'], true)) {
            $this->drafts[$this->category][$field] = $value;
        }
    }

    public function discard(): void
    {
        $this->drafts[$this->category] = $this->saved($this->category);
        $this->resetErrorBag();
    }

    public function useOriginal(): void
    {
        $o = ReminderSetting::DEFAULTS[$this->category];
        $this->drafts[$this->category]['subj'] = $o['subject'];
        $this->drafts[$this->category]['body'] = $o['body'];
        $this->resetErrorBag();
    }

    public function save(IntakeReminderEmail $email): void
    {
        $d = $this->drafts[$this->category];
        $label = $this->cat()->label();

        if (! $this->isDirty($this->category)) {
            $this->dispatch('toast', message: 'No changes to the '.strtolower($label).' reminders.', type: 'success');

            return;
        }

        $this->resetErrorBag();
        $ok = true;
        foreach ([['win', 7, 365], ['e1', 1, 90], ['e2', 0, 180]] as [$k, $min, $max]) {
            $v = $d[$k];
            if (! is_numeric($v) || (string) (int) $v !== (string) $v || $v < $min || $v > $max) {
                $this->addError("drafts.{$this->category}.{$k}", "Use a whole number of days from {$min} to {$max}.");
                $ok = false;
            }
        }
        foreach ($email->problems($this->cat(), (string) $d['subj'], (string) $d['body']) as $field => $message) {
            $this->addError("drafts.{$this->category}.".($field === 'subject' ? 'subj' : 'body'), $message);
            $ok = false;
        }
        if (! $ok) {
            return;
        }

        $was = ReminderSetting::for($this->cat())->enabled;
        ReminderSetting::for($this->cat())->update([
            'enabled' => (bool) $d['on'], 'window_days' => (int) $d['win'], 'every_days' => (int) $d['e1'], 'after_every_days' => (int) $d['e2'],
            'subject' => trim($d['subj']), 'body' => trim($d['body']),
        ]);
        $this->drafts[$this->category] = $this->saved($this->category);

        $this->dispatch('toast', message: "{$label} reminders saved".($d['on'] !== $was ? ($d['on'] ? ', and turned on' : ', and turned off') : '').'.', type: 'success');
    }

    public function remind(int $accountId, IntakeReminderSender $sender): void
    {
        $account = Account::findOrFail($accountId);
        $sent = $sender->send($account);

        $this->dispatch('toast', message: $sent ? "Reminder sent to {$sent} ".($sent === 1 ? 'person' : 'people').' at '.$account->displayName().'.' : 'Nothing to send: the intake is not with the practice, or no one active can be emailed.', type: $sent ? 'success' : 'error');
    }

    public function sendDue(IntakeReminderSender $sender): void
    {
        $r = $sender->sendDue($this->cat());

        $this->dispatch('toast', message: $r['emails'] ? "Sent {$r['emails']} reminders to {$r['accounts']} accounts." : 'Nothing was due.', type: $r['emails'] ? 'success' : 'error');
    }

    public function sendTest(IntakeReminderSender $sender): void
    {
        $d = $this->drafts[$this->category];
        $sender->sendTest(auth()->user(), $this->cat(), (string) $d['subj'], (string) $d['body'], $this->sample()[0]);

        $this->dispatch('toast', message: 'Test email sent to '.auth()->user()->email.'.', type: 'success');
    }

    /** @return Collection<int, array<string, mixed>> the accounts in scope */
    #[Computed]
    public function rows(): Collection
    {
        return app(AccountMetrics::class)->rows($this->domain === 'all' ? null : $this->domain);
    }

    #[Computed]
    public function everyone(): Collection
    {
        return app(AccountMetrics::class)->rows();
    }

    /** Accounts in the category, due first. */
    #[Computed]
    public function inCategory(): Collection
    {
        return $this->rows->filter(fn ($r) => $r['state']->category === $this->category)
            ->sortBy(fn ($r) => [$r['state']->due ? -1 : ($r['state']->nextInDays ?? 9999), mb_strtolower($r['account']->displayName())])
            ->values();
    }

    /** @return array{0: ?Account, 1: ?\App\Models\User} a due practice (else any with someone to email) for the preview */
    public function sample(): array
    {
        $list = $this->inCategory->filter(fn ($r) => $r['state']->canRemind);
        $row = $list->first(fn ($r) => $r['state']->due) ?? $list->first();
        $account = $row['account'] ?? null;

        return [$account, $account ? app(AccountRecipients::class)->targets($account)->first() : null];
    }

    /**
     * Every reminder of the category, one row per practice per day, newest first.
     *
     * @return Collection<int, array{date: \Carbon\CarbonInterface, account: Account, to: Collection, subject: string}>
     */
    #[Computed]
    public function log(): Collection
    {
        $inScope = $this->rows->map(fn ($r) => $r['account']->id);

        return IntakeEmail::with(['user', 'account'])
            ->where('kind', IntakeEmail::REMINDER)->where('category', $this->category)
            ->whereIn('account_id', $inScope)
            ->orderByDesc('sent_at')->get()
            ->groupBy(fn ($e) => $e->account_id.'|'.$e->sent_at->toDateString())
            ->map(fn ($g) => ['date' => $g->first()->sent_at, 'account' => $g->first()->account, 'to' => $g->pluck('user')->filter(), 'subject' => (string) $g->first()->subject])
            ->values();
    }

    public function exportLog()
    {
        $roles = app(AccountRecipients::class);
        $rows = $this->log->reverse()->flatMap(fn ($x) => $x['to']->map(fn ($u) => [
            $x['date']->format('Y-m-d'), $this->cat()->label(), $x['account']->pid, $x['account']->displayName(), $x['account']->status->label(),
            $x['account']->domainLabel(), $u->name, $roles->roleLabel($x['account'], $u), $u->email, $x['subject'],
        ]))->values();

        return Excel::download(new IntakeReminderLogExport($rows), 'intake-reminders-'.str($this->cat()->label())->slug().'-'.now()->format('Y-m-d').'.xlsx');
    }

    /** The "Reminders on day 7, 14, … " line under the schedule fields. */
    public function previewLine(array $d): string
    {
        $win = (int) $d['win'];
        $e1 = (int) $d['e1'];
        if ($e1 < 1 || $win < 1) {
            return 'Enter the days to see the reminder dates.';
        }
        $days = (new IntakeReminderSchedule($win, $e1, max(0, (int) $d['e2'])))->days(365);
        $first = array_values(array_filter($days, fn ($x) => $x <= $win));
        $after = array_values(array_filter($days, fn ($x) => $x > $win));
        $list = fn (array $l) => count($l) > 8 ? implode(', ', array_slice($l, 0, 4)).', … '.end($l) : implode(', ', $l);

        return 'Reminders on day '.($list($first) ?: '—').($after ? ', then day '.$list($after) : '').'. That is '.count(array_filter($days, fn ($x) => $x <= 90)).' in the first 90 days and '.count($days).' in a year, while the submission stays open.';
    }
};
?>

@php
    $cat = $this->cat();
    $k = $category;
    $d = $drafts[$k];
    $dirty = $this->isDirty($k);
    $L = $this->inCategory;
    $log = $this->log;
    $dueL = $L->filter(fn ($r) => $r['state']->due);
    $paused = $L->filter(fn ($r) => ! $r['state']->canRemind)->count();
    $n30 = $log->filter(fn ($x) => $x['date']->diffInDays(now()) <= 30)->count();
    [$sa, $su] = $this->sample();
    $email = app(IntakeReminderEmail::class);
    $recip = app(AccountRecipients::class);
    $plural = fn ($n, $w) => $n.' '.$w.($n === 1 ? '' : 's');
    $scopeLabel = $domain === 'all' ? 'all domains' : (Account::DOMAINS[$domain] ?? $domain);
    $values = $email->values($sa, $su);
    $steps = AccountIntake::STEPS;
    $err = fn ($f) => $errors->first("drafts.{$k}.{$f}");
    $tok = fn ($text) => preg_replace_callback('/\{([^{}]+)\}/', fn ($m) => $m[1] === 'Intake link' ? '{Intake link}' : (array_key_exists($m[1], $values) && in_array($m[1], $email->allowed($cat), true) ? '<b>'.e($values[$m[1]]).'</b>' : '<mark title="Not a placeholder">'.e($m[0]).'</mark>'), e($text));
    $stBadge = fn ($a) => '<span class="bdg '.['active' => 'b-ok', 'suspended' => 'b-bad', 'inactive' => 'b-neu'][$a->status->value].'">'.$a->status->label().'</span>';
    $recips = fn ($users, $account) => $users->isEmpty() ? '<span class="m">No one active</span>' : $users->map(fn ($u) => '<div class="rcp">'.e($u->name).'<span class="m">, '.e($recip->roleLabel($account, $u)).'</span></div>')->implode('');
@endphp

<div class="au">
<div class="pg rcpage">
    <div class="pghead">
        <div>
            <nav class="crumbs" aria-label="Breadcrumb"><span>Accounts &amp; Users</span><span aria-hidden="true">/</span><span>Intake Reminders</span></nav>
            <h1>Intake Reminders</h1>
            <p class="psub">Emails to practices whose intake is still with them, sent to each practice's admins and office manager. Set the schedule and the email for each category. Not started submissions get the invitation only, no reminders.</p>
        </div>
    </div>
    <div class="pgact" style="justify-content:flex-start;margin-bottom:10px">
        <div class="seg" role="radiogroup" aria-label="Domain">
            @foreach (['all' => 'All domains', 'talkehr' => 'talkEHR', 'cch' => 'CareCloud', 'marketplace' => 'Marketplace'] as $id => $label)
                <button type="button" role="radio" aria-checked="{{ $domain === $id ? 'true' : 'false' }}" wire:click="$set('domain', '{{ $id }}')">{{ $label }}<span class="n">{{ $id === 'all' ? $this->everyone->count() : $this->everyone->where('source', $id)->count() }}</span></button>
            @endforeach
        </div>
    </div>
    <div data-tour="category" class="seg rtabs" role="radiogroup" aria-label="Category" style="margin-bottom:12px">
        @foreach (\App\Enums\ReminderCategory::cases() as $c)
            <button type="button" role="radio" aria-checked="{{ $k === $c->value ? 'true' : 'false' }}" wire:click="$set('category', '{{ $c->value }}')">{{ $c->label() }}<span class="n">{{ $this->rows->filter(fn ($r) => $r['state']->category === $c->value)->count() }}</span>@unless ($drafts[$c->value]['on'])<span class="toff">Off</span>@endunless @if ($this->isDirty($c->value))<i class="udot" title="Unsaved changes"></i>@endif</button>
        @endforeach
    </div>

    <section class="kpis k4 sm" aria-label="{{ $cat->label() }} figures">
        <div class="kpi"><div class="kl">{{ $cat->label() }}</div><div class="kvr"><span class="ki"><x-au.icon name="building" /></span><span class="kv">{{ $L->count() }}</span></div><div class="ks">{{ $plural($L->count(), 'account') }} in {{ $scopeLabel }}</div></div>
        <div class="kpi"><div class="kl">Due today</div><div class="kvr"><span class="ki"><x-au.icon name="alert" /></span><span class="kv">{{ $dueL->count() }}</span></div><div class="ks">{{ ! $drafts[$k]['on'] ? 'This category is off' : ($dueL->count() ? 'Ready to send' : 'Nothing due') }}</div></div>
        <div class="kpi"><div class="kl">Sent, last 30 days</div><div class="kvr"><span class="ki"><x-au.icon name="send" /></span><span class="kv">{{ $n30 }}</span></div><div class="ks">{{ $plural($log->count(), 'reminder') }} logged in all</div></div>
        <div class="kpi"><div class="kl">Paused</div><div class="kvr"><span class="ki"><x-au.icon name="clock" /></span><span class="kv">{{ $paused }}</span></div><div class="ks">Account suspended or inactive, or no one active to email</div></div>
    </section>

    <div class="rcgrid" x-data="{
        last: 'body',
        insert(t) {
            const el = this.$refs[this.last]; if (! el) return;
            const s = el.selectionStart ?? el.value.length, e = el.selectionEnd ?? s, v = '{' + t + '}';
            el.value = el.value.slice(0, s) + v + el.value.slice(e);
            el.focus(); el.setSelectionRange(s + v.length, s + v.length);
            el.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }">
        <form data-tour="schedule" class="fcard" wire:submit="save" novalidate wire:key="form-{{ $k }}">
            <div class="mhead"><h2>{{ $cat->label() }} reminders</h2>@if ($dirty)<span class="bdg b-warn">Unsaved changes</span>@endif</div>
            <p class="fsub">{{ $k === 'draft' ? 'For practices that started the intake but have not submitted it.' : 'For practices whose intake was sent back for corrections and not resubmitted yet.' }} Each reminder goes to the practice's admins and office manager, and is logged with its date.</p>
            <div class="fbody">
                <label class="lmssw"><input type="checkbox" role="switch" wire:model.live="drafts.{{ $k }}.on"><span class="sw-ui" aria-hidden="true"><i></i></span><span>{{ $d['on'] ? 'On, reminders go out on this schedule' : 'Off, no reminders for this category' }}</span></label>
                <h3 class="ush">Schedule</h3>

                @php
                    $field = function (string $key, string $label, int $min, int $max, array $picks, string $hint) use ($d, $k, $err) {
                        $chips = collect($picks)->map(fn ($p) => '<button type="button" class="chipb'.(is_numeric($d[$key]) && (int) $d[$key] === $p[0] ? ' on' : '').'" wire:click="pick(\''.$key.'\', '.$p[0].')">'.$p[1].'</button>')->implode('');
                        $e = $err($key);

                        return '<div class="fg"><label for="rm-'.$key.'">'.$label.'</label><div class="qp">'.$chips.'</div><div class="rmrow"><input id="rm-'.$key.'" class="inp" type="number" inputmode="numeric" min="'.$min.'" max="'.$max.'" wire:model.live.debounce.400ms="drafts.'.$k.'.'.$key.'"'.($e ? ' aria-invalid="true"' : '').'><span class="m">days</span></div><p class="hint" style="margin:2px 0 0">'.$hint.'</p>'.($e ? '<p class="err">'.e($e).'</p>' : '').'</div>';
                    };
                @endphp
                {!! $field('win', $k === 'reo' ? 'First period, counted from the day it was sent back' : 'First period, counted from the invitation', 7, 365, [[60, '60 days'], [90, '90 days']], 'Pick 60 or 90, or type any number of days.') !!}
                <div class="f2">
                    {!! $field('e1', 'During the first period, send every', 1, 90, [[7, 'Week'], [15, '15 days'], [30, 'Month']], 'Or type a custom number of days.') !!}
                    {!! $field('e2', 'After the first period, send every', 0, 180, [[15, '15 days'], [30, 'Month'], [0, 'Stop']], '0 stops the reminders.') !!}
                </div>
                <p class="rmprev" aria-live="polite">{{ $this->previewLine($d) }}</p>
                <p class="hint" style="margin:6px 0 0">The default for every account. An account can have its own schedule on its page.</p>

                <h3 class="ush">Email draft</h3>
                <div class="fg"><label for="rc-subj">Subject</label><input id="rc-subj" class="inp" maxlength="150" x-ref="subj" x-on:focus="last = 'subj'" wire:model.live.debounce.400ms="drafts.{{ $k }}.subj" @if ($err('subj')) aria-invalid="true" @endif>@if ($err('subj'))<p class="err">{{ $err('subj') }}</p>@endif</div>
                <div class="fg"><label for="rc-body">Message</label><textarea id="rc-body" class="inp ta rcta" rows="12" x-ref="body" x-on:focus="last = 'body'" wire:model.live.debounce.400ms="drafts.{{ $k }}.body" @if ($err('body')) aria-invalid="true" @endif></textarea>@if ($err('body'))<p class="err">{{ $err('body') }}</p>@endif</div>
                <div class="fg"><span class="lbl">Insert a placeholder</span><div class="qp">
                    @foreach ($email->allowed($cat) as $t)<button type="button" class="chipb" x-on:click="insert('{{ $t }}')" @if (\App\Services\IntakeReminderEmail::TOKENS[$t]) title="{{ \App\Services\IntakeReminderEmail::TOKENS[$t] }}" @endif>{{ '{'.$t.'}' }}</button>@endforeach
                </div><p class="hint" style="margin:2px 0 0">Click in the subject or the message, then pick a placeholder. Each one is filled in for the practice and the person when the email goes out.</p></div>
            </div>
            <div class="ffoot">
                <button type="button" class="lnk" wire:click="useOriginal">Use the original draft</button>
                <span style="display:flex;gap:8px">
                    @if ($dirty)<button type="button" class="btn" wire:click="discard">Discard changes</button>@endif
                    <button type="submit" class="btn pri lg">Save {{ strtolower($cat->label()) }} reminders &rarr;</button>
                </span>
            </div>
        </form>

        <section data-tour="preview" class="card rcprev">
            <div class="ch"><div><h2>Preview</h2><p>{{ $sa && $su ? 'As '.$su->name.' at '.$sa->displayName().' would get it' : 'With sample practice details' }}</p></div><button type="button" class="btn sm" wire:click="sendTest" wire:loading.attr="disabled"><x-au.icon name="send" />Send test email</button></div>
            <div class="cb"><div class="email">
                <div class="emh">
                    <div><span>From</span>Empower Marketplace</div>
                    <div><span>To</span>{{ $su ? $su->name.', '.strtolower($recip->roleLabel($sa, $su)) : 'The practice admins and office manager' }}</div>
                    <div><span>Subject</span><b>{!! trim($d['subj']) !== '' ? $tok($d['subj']) : '<i class="m">No subject</i>' !!}</b></div>
                </div>
                <div class="emb">
                    @if (trim($d['body']) === '')<p class="m">No message yet.</p>
                    @else
                        @foreach (preg_split('/\n{2,}/', trim($d['body'])) as $para)
                            @if (trim($para) === '{Intake link}')<p><span class="ebtn">Continue the practice intake</span></p>
                            @else<p>{!! nl2br(str_replace('{Intake link}', '<span class="ebtn">Continue the practice intake</span>', $tok($para))) !!}</p>@endif
                        @endforeach
                    @endif
                </div>
            </div><p class="hint" style="margin-top:10px">The preview shows your unsaved changes. A test email goes only to you.</p></div>
        </section>
    </div>

    <section data-tour="due" class="card">
        <div class="ch"><div><h2>{{ $cat->label() }} submissions</h2><p>{{ $plural($L->count(), 'account') }} in {{ $scopeLabel }}, due first. Click a row to open the account.</p></div>
            <div class="ca"><button type="button" class="btn sm pri" wire:click="sendDue" wire:confirm="Send {{ $plural($dueL->count(), 'reminder') }} now?" @disabled(! $dueL->count())><x-au.icon name="send" />Send {{ $dueL->count() }} due {{ $dueL->count() === 1 ? 'reminder' : 'reminders' }}</button></div></div>
        @if ($L->isEmpty())
            <p class="empty">No {{ strtolower($cat->label()) }} submissions in {{ $scopeLabel }}.</p>
        @else
            <div class="tscroll h340"><table class="dt stack">
                <thead><tr><th>Practice ID</th><th>Account</th><th>Account Status</th><th>Sent to</th><th class="num">Days open</th><th>Last reminder</th><th>Next reminder</th><th class="hm">Schedule</th><th class="num"><span class="vh">Action</span></th></tr></thead>
                <tbody>
                @foreach ($L as $r)
                    @php
                        $a = $r['account']; $st = $r['state'];
                        $lastReminder = \App\Models\IntakeEmail::where('account_id', $a->id)->where('kind', \App\Models\IntakeEmail::REMINDER)->latest('sent_at')->first();
                        $custom = $a->reminder_window_days !== null || $a->reminder_every_days !== null || $a->reminder_after_every_days !== null;
                    @endphp
                    <tr class="row" data-href="{{ route('admin.accounts.show', $a->id) }}" data-href-enter tabindex="0" wire:key="rc-{{ $a->id }}">
                        <td class="pid">{{ $a->pid }}</td>
                        <td class="w180"><div class="cell2"><b>{{ $a->displayName() }}</b><small>{{ $k === 'draft' && $r['step'] !== null ? 'Stopped at '.$steps[$r['step']].', '.($r['step'] + 1).'/4' : $a->domainLabel() }}</small></div></td>
                        <td>{!! $stBadge($a) !!}</td>
                        <td>{!! $recips($recip->targets($a), $a) !!}</td>
                        <td class="num">{{ $st->ageDays }}</td>
                        <td class="nw">{{ $lastReminder ? $lastReminder->sent_at->format('M j') : '' }}@unless ($lastReminder)<span class="m">None yet</span>@endunless</td>
                        <td class="nw">
                            @if ($st->nextInDays === null)<span class="m">{{ ! $st->canRemind ? 'Paused' : (! $drafts[$k]['on'] ? 'Off' : 'Schedule ended') }}</span>
                            @elseif ($st->nextInDays === 0)<span class="bdg b-bad">Due today</span>
                            @else<div class="cell2"><b style="font-weight:500">{{ now()->addDays($st->nextInDays)->format('M j') }}</b><small>in {{ $plural($st->nextInDays, 'day') }}{{ $custom ? ', custom' : '' }}</small></div>@endif
                        </td>
                        <td class="hm"><span class="bdg {{ $custom ? 'b-pri' : 'b-neu' }}">{{ $custom ? 'Custom' : 'Default' }}</span></td>
                        <td class="num" data-row-stop>@if ($st->canRemind)<button type="button" class="btn sm" wire:click="remind({{ $a->id }})" wire:confirm="Send the reminder to {{ $a->displayName() }} now?"><x-au.icon name="send" />Remind</button>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>

    <section data-tour="log" class="card">
        <div class="ch"><div><h2>Reminder log</h2><p>Every {{ strtolower($cat->label()) }} reminder sent, with who got it: {{ $plural($n30, 'reminder') }} in the last 30 days. Use it as the record if a practice disputes its charges.</p></div>
            <div class="ca"><button type="button" class="btn sm" wire:click="exportLog" @disabled($log->isEmpty())><x-au.icon name="download" />Export</button></div></div>
        @if ($log->isEmpty())
            <p class="empty">No reminders sent in this category yet.</p>
        @else
            <div class="tscroll h340"><table class="dt">
                <thead><tr><th>Date</th><th>Practice ID</th><th>Account</th><th>Account Status</th><th>Sent to</th><th class="hm">Subject</th></tr></thead>
                <tbody>
                @foreach ($log as $x)
                    <tr>
                        <td class="nw">{{ $x['date']->format('M j') }}</td>
                        <td class="pid">{{ $x['account']->pid }}</td>
                        <td><a class="lk" href="{{ route('admin.accounts.show', $x['account']->id) }}">{{ $x['account']->displayName() }}</a></td>
                        <td>{!! $stBadge($x['account']) !!}</td>
                        <td>{!! $recips($x['to'], $x['account']) !!}</td>
                        <td class="hm">{{ $x['subject'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
</div>
</div>
