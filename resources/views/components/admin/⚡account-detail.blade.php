<?php

use App\Enums\AccountIntakeStatus;
use App\Enums\AccountStatus;
use App\Enums\BillingCycle;
use App\Enums\OrderStatus;
use App\Exports\RowsExport;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\IntakeEmail;
use App\Models\LmsMembership;
use App\Models\Order;
use App\Models\User;
use App\Services\AccountIntake;
use App\Services\AccountRecipients;
use App\Services\AccountStatusService;
use App\Services\AccountUsers;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\PlanChangeRequest;
use App\Services\AccountPlanChange;
use App\Services\PackageChangeOrders;
use App\Services\PlanChangeRequests;
use App\Services\IntakeReminderSender;
use App\Services\IntakeReview;
use App\Services\IntakeReminderSchedule;
use App\Models\ActivityLog as Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use App\Services\IntakeReminders;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Accounts & Users > one account: overview, people, intake, reminder schedule, compliance team,
 * practice information, plan and the activity log. Read-only for now; the actions come next.
 */
new class extends Component
{
    #[Locked]
    public int $accountId;

    /** Activity log filter: all, acct (account changes) or email (emails and intake). */
    public string $actf = 'all';

    /** The open dialog: status, schedule or user. */
    public string $modal = '';

    public string $statusTo = '';

    /** The answer being given to a client's plan change request: approve, more_info or reject. */
    public string $decisionType = '';

    public string $decisionComment = '';

    public string $reason = '';

    public string $notes = '';

    public string $sMode = 'default';

    public string $sWin = '60';

    public string $sE1 = '7';

    public string $sE2 = '30';

    public string $pkgTo = '';

    public string $pkgCycle = '';

    public string $pkgWhen = 'now';

    public int $pkgProviders = 1;

    /** The waiting package request this plan change answers; it is marked done when the change is saved. */
    public bool $answersRequest = false;

    public string $uName = '';

    public string $uEmail = '';

    public string $uRole = 'client';

    /** The compliance team form: officers, IT vendor, hotline, committee and board. */
    public array $ct = [];

    public function mount(Account $account): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $this->accountId = $account->id;
        $this->loadTeam();
    }

    #[On('account-updated')]
    public function refreshData(): void
    {
        foreach (['account', 'practice', 'order', 'people', 'submission', 'emails', 'lmsRoles', 'activity'] as $k) {
            unset($this->$k);
        }
        $this->loadTeam();
    }

    private const OFFICERS = ['compliance_officer', 'hipaa_privacy_officer', 'hipaa_security_officer', 'release_of_info_officer'];

    private function loadTeam(): void
    {
        $p = $this->practice;
        $this->ct = [
            'off' => collect(self::OFFICERS)->map(fn ($k) => ['name' => (string) $p?->{$k.'_name'}, 'phone' => (string) $p?->{$k.'_phone'}, 'email' => (string) $p?->{$k.'_email'}])->all(),
            'it' => (string) $p?->it_vendor_name, 'posters' => (string) $p?->hotline_poster_count, 'shared' => (bool) $p?->uses_ehcp_hotline,
            'hnum' => (string) $p?->compliance_hotline_number, 'hemail' => (string) $p?->compliance_hotline_email,
            'committee' => collect($p?->compliance_committee_members ?? [])->map(fn ($m) => ['name' => (string) ($m['name'] ?? ''), 'title' => (string) ($m['title'] ?? '')])->all(),
            'board' => collect($p?->compliance_governing_board_members ?? [])->map(fn ($m) => ['name' => (string) ($m['name'] ?? ''), 'title' => (string) ($m['title'] ?? '')])->all(),
        ];
    }

    public function closeModal(): void
    {
        $this->modal = '';
        $this->resetErrorBag();
    }

    public function openStatus(string $to): void
    {
        if (in_array($to, ['suspended', 'inactive', 'active'], true)) {
            $this->reset(['reason', 'notes']);
            $this->resetErrorBag();
            $this->statusTo = $to;
            $this->modal = 'status';
        }
    }

    public function saveStatus(AccountStatusService $service): void
    {
        $this->resetErrorBag();

        try {
            $service->change($this->account, AccountStatus::from($this->statusTo), $this->reason, $this->notes, auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'status' ? 'reason' : $field, $messages[0]);
            }

            return;
        }

        $this->modal = '';
        $this->refreshData();
        $this->dispatch('toast', message: 'Account '.strtolower($this->account->status->label()).'.', type: 'success');
    }

    public function remind(IntakeReminderSender $sender): void
    {
        $sent = $sender->send($this->account);

        $this->dispatch('toast', message: $sent ? "Reminder sent to {$sent} ".($sent === 1 ? 'person' : 'people').'.' : 'Nothing to send: the intake is not with the practice, or no one active can be emailed.', type: $sent ? 'success' : 'error');
        $this->refreshData();
    }

    public function openSchedule(): void
    {
        $a = $this->account;
        $custom = $a->reminder_window_days !== null || $a->reminder_every_days !== null || $a->reminder_after_every_days !== null;
        $this->resetErrorBag();
        $this->sMode = $custom ? 'custom' : 'default';
        $this->sWin = (string) ($a->reminder_window_days ?? 60);
        $this->sE1 = (string) ($a->reminder_every_days ?? 7);
        $this->sE2 = (string) ($a->reminder_after_every_days ?? 30);
        $this->modal = 'schedule';
    }

    public function pickSchedule(string $field, int $value): void
    {
        if (in_array($field, ['sWin', 'sE1', 'sE2'], true)) {
            $this->$field = (string) $value;
        }
    }

    public function saveSchedule(): void
    {
        $a = $this->account;

        if ($this->sMode === 'default') {
            $a->update(['reminder_window_days' => null, 'reminder_every_days' => null, 'reminder_after_every_days' => null]);
            Log::record('account.reminder_schedule', 'Reminder schedule set to the default.', user: auth()->user(), subject: $a, metadata: ['account_id' => $a->id, 'reason' => 'Changed on the account page']);
        } else {
            $this->resetErrorBag();
            $ok = true;
            foreach ([['sWin', 7, 365], ['sE1', 1, 90], ['sE2', 0, 180]] as [$k, $min, $max]) {
                $v = $this->$k;
                if (! is_numeric($v) || (string) (int) $v !== (string) $v || $v < $min || $v > $max) {
                    $this->addError($k, "Use a whole number of days from {$min} to {$max}.");
                    $ok = false;
                }
            }
            if (! $ok) {
                return;
            }
            $a->update(['reminder_window_days' => (int) $this->sWin, 'reminder_every_days' => (int) $this->sE1, 'reminder_after_every_days' => (int) $this->sE2]);
            Log::record('account.reminder_schedule', "Reminder schedule set to every {$this->sE1} days for the first {$this->sWin} days, then ".((int) $this->sE2 ? "every {$this->sE2} days" : 'stop').'.', user: auth()->user(), subject: $a, metadata: ['account_id' => $a->id, 'reason' => 'Changed on the account page']);
        }

        $this->modal = '';
        $this->refreshData();
        $this->dispatch('toast', message: 'Reminder schedule saved.', type: 'success');
    }

    public function scheduleLine(): string
    {
        $win = (int) $this->sWin;
        $e1 = (int) $this->sE1;
        if ($e1 < 1 || $win < 1) {
            return 'Enter the days to see the reminder dates.';
        }
        $days = (new IntakeReminderSchedule($win, $e1, max(0, (int) $this->sE2)))->days(365);
        $first = array_values(array_filter($days, fn ($x) => $x <= $win));
        $after = array_values(array_filter($days, fn ($x) => $x > $win));
        $list = fn (array $l) => count($l) > 8 ? implode(', ', array_slice($l, 0, 4)).', … '.end($l) : implode(', ', $l);

        return 'Reminders on day '.($list($first) ?: '—').($after ? ', then day '.$list($after) : '').'.';
    }

    public function openAddUser(): void
    {
        $this->reset(['uName', 'uEmail']);
        $this->uRole = 'client';
        $this->resetErrorBag();
        $this->modal = 'user';
    }

    public function saveUser(AccountUsers $users): void
    {
        $this->validate([
            'uName' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\s.\'-]+$/u'],
            'uEmail' => ['required', 'email:rfc,filter', 'max:255', 'unique:users,email'],
            'uRole' => ['required', 'in:admin,client'],
        ], [
            'uName.required' => 'Enter a name.', 'uName.regex' => 'Please enter a valid name using letters only.',
            'uEmail.required' => 'Email is required.', 'uEmail.email' => 'Please enter a valid email address.', 'uEmail.unique' => 'A user with this email already exists.',
        ]);

        $user = $users->add($this->account, $this->uName, $this->uEmail, $this->uRole === 'admin', auth()->user());

        $this->modal = '';
        $this->refreshData();
        $this->dispatch('toast', message: "{$user->name} added, and an invitation sent.", type: 'success');
    }

    public function setRole(int $userId, string $role, AccountUsers $users): void
    {
        $users->setRole($this->account->users()->findOrFail($userId), $role === 'admin', auth()->user());
        $this->refreshData();
    }

    public function toggleActive(int $userId, AccountUsers $users): void
    {
        $user = $this->account->users()->findOrFail($userId);
        $users->setActive($user, ! $user->is_active, auth()->user());
        $this->refreshData();
        $this->dispatch('toast', message: "Login ".($user->fresh()->is_active ? 'turned on' : 'turned off')." for {$user->name}.", type: 'success');
    }

    public function addMember(string $kind): void
    {
        if (in_array($kind, ['committee', 'board'], true)) {
            $this->ct[$kind][] = ['name' => '', 'title' => ''];
        }
    }

    public function removeMember(string $kind, int $i): void
    {
        if (in_array($kind, ['committee', 'board'], true)) {
            unset($this->ct[$kind][$i]);
            $this->ct[$kind] = array_values($this->ct[$kind]);
        }
    }

    public function saveTeam(): void
    {
        $this->resetErrorBag();
        $ok = true;
        foreach ($this->ct['off'] as $i => $o) {
            if (filled($o['email']) && ! filter_var($o['email'], FILTER_VALIDATE_EMAIL)) {
                $this->addError("ct.off.{$i}.email", 'Please enter a valid email address.');
                $ok = false;
            }
        }
        if (filled($this->ct['hemail']) && ! filter_var($this->ct['hemail'], FILTER_VALIDATE_EMAIL)) {
            $this->addError('ct.hemail', 'Please enter a valid email address.');
            $ok = false;
        }
        if (! $ok || ! $this->practice) {
            return;
        }

        $before = $this->teamCount();
        $ct = $this->ct;
        $members = fn (array $l) => collect($l)->filter(fn ($m) => filled(trim($m['name'])))->map(fn ($m) => ['name' => trim($m['name']), 'title' => trim($m['title'])])->values()->all();
        $data = ['it_vendor_name' => trim($ct['it']) ?: null, 'hotline_poster_count' => is_numeric($ct['posters']) ? (int) $ct['posters'] : null, 'uses_ehcp_hotline' => (bool) $ct['shared'],
            'compliance_hotline_number' => $ct['shared'] ? null : (trim($ct['hnum']) ?: null), 'compliance_hotline_email' => $ct['shared'] ? null : (trim($ct['hemail']) ?: null),
            'compliance_committee_members' => $members($ct['committee']), 'compliance_governing_board_members' => $members($ct['board'])];
        foreach (self::OFFICERS as $i => $k) {
            $data[$k.'_name'] = trim($ct['off'][$i]['name']) ?: null;
            $data[$k.'_phone'] = trim($ct['off'][$i]['phone']) ?: null;
            $data[$k.'_email'] = trim($ct['off'][$i]['email']) ?: null;
        }
        $this->practice->update($data);
        $this->refreshData();

        Log::record('account.compliance_team_updated', "Compliance team updated: {$before}/5 → {$this->teamCount()}/5 roles.", user: auth()->user(), subject: $this->account, metadata: ['account_id' => $this->account->id, 'reason' => 'Edited on the account page']);
        $this->dispatch('toast', message: 'Compliance team saved for '.$this->account->displayName().'.', type: 'success');
    }

    private function teamCount(): int
    {
        $p = $this->practice;

        return collect(self::OFFICERS)->filter(fn ($k) => filled($p?->{$k.'_name'}))->count() + (filled($p?->it_vendor_name) ? 1 : 0);
    }

    #[Computed]
    public function account(): Account
    {
        return Account::with('practices')->findOrFail($this->accountId);
    }

    /** The practice row that holds the details (the oldest one). */
    #[Computed]
    public function practice()
    {
        return $this->account->practices->sortBy('id')->first();
    }

    /** The newest live order, which sets the plan and billing. */
    #[Computed]
    public function order(): ?Order
    {
        return $this->account->orders()
            ->whereIn('payment_status', Order::PAID_STATUSES)
            ->where('status', '!=', OrderStatus::Cancelled)->whereNull('cancelled_at')
            ->with('package')->latest('orders.id')->first();
    }

    /** @return Collection<int, User> admins first, then by name */
    #[Computed]
    public function people(): Collection
    {
        return $this->account->users()->get()
            ->sortBy(fn (User $u) => [$u->is_practice_admin ? 0 : 1, mb_strtolower($u->name)])->values();
    }

    #[Computed]
    public function submission()
    {
        return app(AccountIntake::class)->submission($this->account);
    }

    /** Emails to the account's people, newest first. */
    #[Computed]
    public function emails(): Collection
    {
        return IntakeEmail::with('user')->where('account_id', $this->account->id)->orderByDesc('sent_at')->orderByDesc('id')->get();
    }

    #[Computed]
    public function lmsRoles(): Collection
    {
        return LmsMembership::whereIn('user_id', $this->people->modelKeys())->get()->keyBy('user_id');
    }

    /**
     * Everything that happened to the practice, newest first: emails (one row per send per day), plan,
     * billing and status changes.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function activity(): Collection
    {
        $orderIds = $this->account->orders()->pluck('orders.id');
        $logs = ActivityLog::with('user')
            ->where(fn ($q) => $q->where(fn ($s) => $s->where('subject_type', Account::class)->where('subject_id', $this->account->id))
                ->orWhereIn('order_id', $orderIds))
            ->get()
            ->map(fn (ActivityLog $l) => [
                'date' => $l->created_at, 'type' => match (true) {
                    str_starts_with($l->event_type, 'plan.') => 'Plan',
                    in_array($l->event_type, ['account.suspended', 'account.inactive', 'account.reactivated'], true) => 'Status',
                    default => 'Account',
                },
                'what' => str($l->event_type)->after('.')->replace('_', ' ')->headline()->toString(),
                'details' => $l->description, 'reason' => (string) ($l->metadata['reason'] ?? ''), 'by' => $l->user?->name ?? 'System', 'order' => 0,
            ]);

        $mails = $this->emails->groupBy(fn ($e) => $e->sent_at->toDateString().'|'.$e->kind)->map(fn ($g) => [
            'date' => $g->first()->sent_at, 'type' => str_starts_with($g->first()->kind, 'Intake') ? 'Intake' : 'Email', 'what' => $g->first()->kind,
            'details' => 'To '.$g->map(fn ($e) => $e->user?->name)->filter()->implode(', '), 'reason' => '',
            'by' => str_starts_with($g->first()->kind, 'Intake sent back') ? 'Admin' : 'System', 'order' => 1,
        ]);

        return $logs->concat($mails)->sort(fn ($a, $b) => [$b['date']->timestamp, $a['order']] <=> [$a['date']->timestamp, $b['order']])->values();
    }

    public function exportLog()
    {
        $a = $this->account;
        $rows = $this->activity->map(fn ($x) => [
            $x['date']->format('Y-m-d'), $x['type'], $x['what'], $x['details'], $x['reason'], $x['by'], $a->pid, $a->displayName(), $a->domainLabel(),
        ]);

        return Excel::download(new RowsExport(['Date', 'Type', 'Activity', 'Details', 'Reason', 'By', 'Practice ID', 'Account', 'Domain'], $rows), "activity-log-{$a->pid}-".now()->format('Y-m-d').'.xlsx');
    }

    /** Approve the practice's intake (the same approval as on the submission review page). */
    public function approveIntake(IntakeReview $review): void
    {
        $submission = $this->submission;

        if (! $submission || ! in_array($this->intakeStatus(), [AccountIntakeStatus::ReviewPending], true)) {
            return;
        }

        $notice = $review->approve($submission, auth()->user());
        $this->afterIntake();
        $this->dispatch('toast', message: $notice ?? 'Intake approved and the practice notified.', type: $notice ? 'error' : 'success');
    }

    /** Send the intake back to the practice with notes, or reject it as not genuine. */
    public function openIntake(string $kind): void
    {
        if (in_array($kind, ['sendback', 'reject'], true)) {
            $this->reset(['reason', 'notes']);
            $this->resetErrorBag();
            $this->statusTo = $kind;
            $this->modal = 'intake';
        }
    }

    public function saveIntake(IntakeReview $review): void
    {
        $this->resetErrorBag();
        $note = trim($this->notes);

        if ($note === '') {
            $this->addError('note', $this->statusTo === 'reject' ? 'Say why the details are not genuine.' : 'Explain what the practice needs to fix.');

            return;
        }

        if ($this->statusTo === 'reject') {
            $review->close($this->account, $note, auth()->user());
            $toast = 'Intake rejected. No more reminders will go out.';
        } else {
            $submission = $this->submission;

            if (! $submission) {
                return;
            }

            $notice = $review->sendBack($submission, $note, auth()->user());
            $toast = $notice ?? 'Sent back for resubmission. The practice has been emailed.';
        }

        $this->modal = '';
        $this->afterIntake();
        $this->dispatch('toast', message: $toast, type: 'success');
    }

    /** From Approved: put the intake back to a draft the practice certifies again. */
    public function resubmitIntake(IntakeReview $review): void
    {
        $submission = $this->submission;

        if (! $submission || $this->intakeStatus() !== AccountIntakeStatus::Approved) {
            return;
        }

        $notice = $review->sendBackToDraft($submission, auth()->user());
        $this->afterIntake();
        $this->dispatch('toast', message: $notice ?? 'Sent back for resubmission. The practice has been emailed.', type: $notice ? 'error' : 'success');
    }

    /** From Rejected (closed as not genuine): reopen the intake. */
    public function reopenIntake(IntakeReview $review): void
    {
        if ($this->account->intake_closed_at === null) {
            return;
        }

        $review->reopen($this->account, auth()->user());
        $this->afterIntake();
        $this->dispatch('toast', message: 'Intake reopened.', type: 'success');
    }

    private function intakeStatus(): AccountIntakeStatus
    {
        return app(AccountIntake::class)->status($this->account, $this->submission);
    }

    private function afterIntake(): void
    {
        unset($this->account, $this->submission, $this->activity, $this->emails);
    }

    /** @return Collection<int, Package> active packages, cheapest first */
    #[Computed]
    public function packages(): Collection
    {
        // A package with no list price ("contact us") ranks above the priced ones.
        return Package::where('is_active', true)->get()->sortBy(fn (Package $p) => [(float) $p->annual_price > 0 ? (float) $p->annual_price : INF, $p->sort_order])->values();
    }

    #[Computed]
    public function packageRequest(): ?PlanChangeRequest
    {
        return app(PlanChangeRequests::class)->open($this->account);
    }

    public function openPackage(): void
    {
        $this->reset(['reason', 'notes', 'pkgTo']);
        $this->resetErrorBag();
        $this->pkgWhen = 'now';
        $this->pkgCycle = $this->order?->billing_cycle?->value ?? 'annual';
        $this->modal = 'package';
    }

    /** Change the plan now (or on the next billed date): package, billing period and billable providers. */
    public function openPlan(bool $fromRequest = false): void
    {
        $order = $this->order;
        abort_unless($order, 404);

        $this->reset(['reason', 'notes']);
        $this->resetErrorBag();
        $req = $fromRequest ? $this->packageRequest : null;
        $this->answersRequest = (bool) $req;
        $this->pkgTo = (string) ($req?->to_package_id ?? $order->package_id);
        $this->pkgCycle = $req?->billing_cycle ?: ($order->billing_cycle?->value ?? 'annual');
        $this->pkgProviders = max(1, (int) $this->account->practices->max('billable_providers_count'));
        $this->pkgWhen = $req && $req->effective === 'next' && $order->next_bill_date ? 'next' : 'now';
        $this->reason = $req?->reason ?? '';
        $this->notes = (string) $req?->note;
        $this->modal = 'plan';
    }

    public function stepProviders(int $by): void
    {
        $this->pkgProviders = max(1, min(999, $this->pkgProviders + $by));
    }

    public function savePlan(AccountPlanChange $changes): void
    {
        $this->resetErrorBag();
        $order = $this->order;
        $package = Package::find((int) $this->pkgTo);

        if (! $order || ! $package) {
            $this->addError('pkg', 'Pick a package.');

            return;
        }

        try {
            $when = $changes->apply($this->account, $order, $package, BillingCycle::from($this->pkgCycle ?: 'annual'), $this->pkgProviders, $this->pkgWhen, $this->reason, $this->notes, auth()->user(), $this->answersRequest ? $this->packageRequest : null);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $this->modal = '';
        $this->refreshData();
        unset($this->packageRequest);
        $this->dispatch('toast', message: $when === 'now' ? 'Plan changed. Nothing was charged; the new price applies from the next renewal.' : 'Plan change scheduled for the next billed date.', type: 'success');
    }

    public function cancelScheduledPlan(AccountPlanChange $changes): void
    {
        if ($order = $this->order) {
            $changes->cancelScheduled($this->account, $order, auth()->user());
        }

        $this->refreshData();
        $this->dispatch('toast', message: 'Scheduled plan change cancelled.', type: 'success');
    }

    public function requestPackage(PlanChangeRequests $requests): void
    {
        $this->resetErrorBag();

        try {
            $requests->request($this->account, $this->order?->package, (int) $this->pkgTo, $this->pkgCycle, $this->pkgWhen, $this->reason, $this->notes, auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return;
        }

        $this->modal = '';
        unset($this->packageRequest, $this->activity);
        $this->dispatch('toast', message: 'Package change requested. The Empower team has been notified.', type: 'success');
    }

    /** Approves the client's package change: a new order for the package, with the client's data carried over. */
    public function openDecision(string $type): void
    {
        abort_unless($this->packageRequest?->change_type && in_array($type, ['approve', 'more_info', 'reject'], true), 404);

        $this->resetErrorBag();
        $this->decisionType = $type;
        $this->decisionComment = '';
        $this->modal = 'decision';
    }

    /** Approve (it starts on its date), ask for more information, or reject the client's request. */
    public function decide(PlanChangeRequests $requests): void
    {
        $this->resetErrorBag();
        $request = $this->packageRequest;
        abort_unless($request, 404);

        try {
            $requests->decide($request, $this->decisionType, $this->decisionComment, auth()->user());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field === 'pkg' || $field === 'decision' ? 'comment' : $field, $messages[0]);
            }

            return;
        }

        $this->modal = '';
        unset($this->packageRequest, $this->activity);
        $this->dispatch('toast', message: ['approve' => 'Approved. It starts on its date and the client was told.', 'more_info' => 'The client was asked for more information.', 'reject' => 'Rejected. The client was told why.'][$this->decisionType] ?? 'Done.', type: 'success');
    }

    public function approvePackageChange(PackageChangeOrders $orders): void
    {
        $request = $this->packageRequest;
        abort_unless($request, 404);

        try {
            $orders->approve($request, auth()->user());
        } catch (ValidationException $e) {
            $this->dispatch('toast', message: collect($e->errors())->flatten()->first(), type: 'error');

            return;
        }

        $this->refreshData();
        unset($this->packageRequest, $this->accountOrders);
        $this->dispatch('toast', message: 'Package change approved. A new order was created and the client\'s data was carried over; nothing was charged.', type: 'success');
    }

    public function resolveRequest(string $status, PlanChangeRequests $requests): void
    {
        if ($request = $this->packageRequest) {
            $requests->resolve($request, $status, auth()->user());
        }

        unset($this->packageRequest, $this->activity);
        $this->dispatch('toast', message: $status === 'done' ? 'Marked as done.' : 'Request cancelled.', type: 'success');
    }
    public function openPayments(): void
    {
        $this->modal = 'pay';
    }

    public function openOrders(): void
    {
        $this->modal = 'orders';
    }

    /** @return Collection<int, Order> */
    #[Computed]
    public function accountOrders(): Collection
    {
        return $this->account->orders()->with('package:id,name')->latest('orders.id')->get();
    }

    /** @return Collection<int, PaymentLog> */
    #[Computed]
    public function payments(): Collection
    {
        return PaymentLog::whereIn('order_id', $this->accountOrders->modelKeys())->with('package:id,name')->latest('id')->get();
    }

    public function exportPayments()
    {
        $rows = $this->payments->map(fn ($p) => [$p->created_at->format('Y-m-d'), $p->package?->name, (float) $p->amount, $p->success ? 'Paid' : 'Failed', $p->transaction_id, $p->message, $p->order_id]);

        return Excel::download(new RowsExport(['Date', 'Plan', 'Amount', 'Result', 'Transaction', 'Message', 'Order'], $rows), "payment-history-{$this->account->pid}-".now()->format('Y-m-d').'.xlsx');
    }

    public function exportOrders()
    {
        $rows = $this->accountOrders->map(fn ($o) => [$o->id, $o->package?->name, $o->billing_cycle?->label(), $o->status->value, $o->payment_status->value, (float) $o->amount_paid, $o->paid_at?->format('Y-m-d'), $o->next_bill_date?->format('Y-m-d'), $o->created_at->format('Y-m-d')]);

        return Excel::download(new RowsExport(['Order', 'Plan', 'Billing', 'Status', 'Payment', 'Amount paid', 'Paid on', 'Next bill date', 'Created'], $rows), "orders-{$this->account->pid}-".now()->format('Y-m-d').'.xlsx');
    }
    public function exportEmails()
    {
        $a = $this->account;
        $rows = $this->emails->reverse()->map(fn ($e) => [$e->sent_at->format('Y-m-d'), $e->kind, $e->subject, $e->user?->name, $e->user?->email]);

        return Excel::download(new RowsExport(['Date', 'Kind', 'Subject', 'Sent to', 'Email address'], $rows->values()), "intake-emails-{$a->pid}-".now()->format('Y-m-d').'.xlsx');
    }
};
?>

@php
    $a = $this->account;
    $p = $this->practice;
    $order = $this->order;
    $users = $this->people;
    $sub = $this->submission;
    $intakeSvc = app(AccountIntake::class);
    $status = $intakeSvc->status($a, $sub);
    $state = app(IntakeReminders::class)->state($a);
    $recipients = app(AccountRecipients::class);
    $targets = $recipients->targets($a);
    $mails = $this->emails;
    $lastEmail = $mails->first();
    $steps = AccountIntake::STEPS;
    $planName = $order?->package?->name;
    $planShort = $planName ? str_replace(' Compliance', '', $planName) : null;
    $plans = ['Essential Compliance' => '#8da2b5', 'Professional Compliance' => '#2299dd', 'Advanced Compliance' => '#1a9a68', 'Complete Compliance' => '#0e3a61'];
    $plural = fn ($n, $w, $pl = null) => $n.' '.($n === 1 ? $w : ($pl ?? $w.'s'));
    $fmt = fn ($d) => $d ? $d->format('M j') : '';
    $fmtY = fn ($d) => $d ? $d->format('M j, Y') : '';
    $money = fn ($n) => '$'.number_format($n, floor($n) == $n ? 0 : 2);
    $domainKey = ['talkehr' => 'talkehr', 'cch' => 'carecloud', 'marketplace' => 'marketplace'][$a->source] ?? 'marketplace';
    $ext = $a->isPartner() ? $a->domainLabel() : null;
    $domainLabel = $a->isPartner() ? $a->domainLabel().' SSO' : 'Marketplace';
    $admins = $users->where('is_practice_admin', true)->count();
    $cycle = $order?->billing_cycle;
    $cycleLabel = $cycle === BillingCycle::Annual ? 'Annually' : ($cycle ? 'Monthly' : null);
    $providers = (int) ($p?->billable_providers_count ?? 0);
    $monthPrice = $order?->package ? ($order->package->monthly_price !== null ? (float) $order->package->monthly_price : ((float) $order->package->annual_price / 12)) : 0;
    $perMonth = $providers * $monthPrice;
    $perCycle = $providers * ($cycle && $order?->package ? ($order->package->priceForCycle($cycle) ?? 0) : 0);
    $billVia = $a->isPartner() ? "Billed with your {$a->domainLabel()} plan" : 'Card on file, billed by the Marketplace';
    $nextBill = $order?->next_bill_date;
    $statusTone = ['active' => 'b-ok', 'suspended' => 'b-bad', 'inactive' => 'b-neu'][$a->status->value];
    $intakeTone = ['not_started' => 'neu', 'incomplete' => 'warn', 'review_pending' => 'pri', 'sent_back' => 'warn', 'approved' => 'ok', 'rejected' => 'bad'][$status->value];
    $intakeBadge = ['not_started' => 'b-neu', 'incomplete' => 'b-warn', 'review_pending' => 'b-pri', 'sent_back' => 'b-warn', 'approved' => 'b-ok', 'rejected' => 'b-bad'][$status->value];
    $step = $sub && $status === AccountIntakeStatus::Incomplete ? $intakeSvc->step($sub) : 0;
    $reviewedAt = $sub?->reviewed_at;
    $approvedOn = $status === AccountIntakeStatus::Approved ? $reviewedAt : null;
    $policyReview = $approvedOn?->copy()->addYear();
    $rank = match ($status) { AccountIntakeStatus::NotStarted => 0, AccountIntakeStatus::Incomplete => 1 + $step, AccountIntakeStatus::SentBack => 4, AccountIntakeStatus::ReviewPending => 5, default => 6 };
    $idx = $rank === 0 ? 1 : $rank;
    $firstInvite = $mails->where('kind', IntakeEmail::INVITATION)->last();
    $stepRows = [['Invited', $fmt($firstInvite?->sent_at)], ['Practice', ''], ['Team', ''], ['Documents', ''], ['Review', ''], ['Submitted for review', $fmt($sub?->submitted_at)],
        $status === AccountIntakeStatus::Rejected ? ['Rejected', $fmt($a->intake_closed_at)] : ['Approved', $fmt($approvedOn)]];
    $curNote = ['not_started' => 'Not started', 'sent_back' => 'Sent back'][$status->value] ?? 'Incomplete';
    $say = match ($status) {
        AccountIntakeStatus::NotStarted => 'Invited, but nobody has opened the practice intake yet.',
        AccountIntakeStatus::Incomplete => 'Started but incomplete, on the '.$steps[$step].' screen.',
        AccountIntakeStatus::ReviewPending => 'Submitted and waiting for review. Approve it to lock the intake, or send it back to the practice for resubmission.',
        AccountIntakeStatus::Approved => 'Approved and locked. The practice can no longer edit its intake.',
        AccountIntakeStatus::SentBack => 'Sent back for resubmission'.($reviewedAt ? ' on '.$fmt($reviewedAt) : '').'. Waiting for the practice to update the form and submit it again.',
        AccountIntakeStatus::Rejected => 'Rejected'.($a->intake_closed_at ? ' on '.$fmt($a->intake_closed_at) : '').': the details were not genuine. The submission is closed, and no reminders go out.',
    };
    $ovNote = match ($status) {
        AccountIntakeStatus::Approved => 'Approved'.($approvedOn ? ' on '.$fmt($approvedOn) : '').' by the Empower compliance team',
        AccountIntakeStatus::ReviewPending => 'Submitted'.($sub?->submitted_at ? ' on '.$fmt($sub->submitted_at) : '').', waiting for review',
        AccountIntakeStatus::SentBack => 'Sent back'.($reviewedAt ? ' on '.$fmt($reviewedAt) : '').' for corrections',
        AccountIntakeStatus::Rejected => 'Rejected, details not genuine',
        AccountIntakeStatus::Incomplete => 'Practice intake started, on the '.$steps[$step].' screen',
        AccountIntakeStatus::NotStarted => 'Invited, practice intake not started',
    };
    $statusLabel = $status === AccountIntakeStatus::SentBack ? 'Sent back' : $status->label();
    $banner = $a->status !== AccountStatus::Active;
    $reminderText = match (true) {
        $status->isDone() => 'Not needed, the intake is '.($status === AccountIntakeStatus::ReviewPending ? 'with Empower for review' : ($status === AccountIntakeStatus::Rejected ? 'rejected' : 'approved')),
        $state->category === null => 'None, not started submissions get no reminders',
        $a->status !== AccountStatus::Active => 'Paused, the account is '.$a->status->value,
        $targets->isEmpty() => 'Paused, no active admin or office manager to email',
        ! $state->scheduled => 'Off or ended, see Intake Reminders',
        $state->nextInDays === 0 => 'DUE',
        default => $fmt(now()->addDays($state->nextInDays)).', in '.$plural($state->nextInDays, 'day'),
    };
    $reminderDates = $mails->where('kind', IntakeEmail::REMINDER)->map(fn ($e) => $e->sent_at->startOfDay())->unique()->values();
    $custom = $a->reminder_window_days !== null || $a->reminder_every_days !== null || $a->reminder_after_every_days !== null;
    $setting = $state->category ? \App\Models\ReminderSetting::for(\App\Enums\ReminderCategory::from($state->category)) : null;
    $sched = $setting ? app(IntakeReminders::class)->scheduleFor($a, $setting) : null;
    $fq = fn ($n) => $n === 7 ? 'week' : ($n === 30 ? 'month' : ($n === 1 ? 'day' : $n.' days'));
    $polText = $sched ? 'Every '.$fq($sched->every).' for the first '.$sched->window.' days, then '.($sched->after ? 'every '.$fq($sched->after) : 'no more reminders') : null;
    $rel = fn ($d) => ($n = (int) abs(now()->startOfDay()->diffInDays($d->copy()->startOfDay()))) <= 0 ? 'Today' : ($n === 1 ? 'Yesterday' : $n.' days ago');
    $roleLabels = ['draft' => 'Incomplete', 'reo' => 'Sent back'];
    $teamRoles = [
        ['Compliance Officer', 'compliance_officer'], ['HIPAA Privacy Officer', 'hipaa_privacy_officer'],
        ['HIPAA Security Officer', 'hipaa_security_officer'], ['Release of Information Officer', 'release_of_info_officer'],
    ];
    $teamFilled = collect($teamRoles)->filter(fn ($r) => filled($p?->{$r[1].'_name'}))->count() + (filled($p?->it_vendor_name) ? 1 : 0);
    $sharedHotline = (bool) $p?->uses_ehcp_hotline;
    $members = fn ($list) => collect($list ?? [])->filter(fn ($m) => filled($m['name'] ?? null));
    $log = $this->activity->filter(fn ($x) => $actf === 'all' || ($actf === 'email' ? in_array($x['type'], ['Email', 'Intake'], true) : ! in_array($x['type'], ['Email', 'Intake'], true)));
    $kindTone = ['Invitation' => 'b-pri', 'Reminder' => 'b-warn', 'Intake submitted' => 'b-pri', 'Intake approved' => 'b-ok', 'Intake sent back' => 'b-warn', 'Intake rejected' => 'b-bad'];
    $typeTone = ['Email' => 'b-neu', 'Intake' => 'b-pri', 'Plan' => 'b-ok', 'Status' => 'b-bad', 'Billing' => 'b-warn', 'Account' => 'b-neu'];
    $v = fn ($x) => filled($x) ? e($x) : '<span class="m">—</span>';
    $item = fn ($label, $x) => '<div><dt>'.$label.'</dt><dd>'.$v($x).'</dd></div>';
@endphp

<div class="au">
<div class="pg">
    <nav class="crumbs" aria-label="Breadcrumb"><span>Accounts &amp; Users</span><span aria-hidden="true">/</span><a href="{{ route('admin.accounts') }}" wire:navigate>Accounts</a><span aria-hidden="true">/</span><a href="{{ route('admin.accounts', ['domain' => $a->source]) }}" wire:navigate>{{ $a->domainLabel() }}</a><span aria-hidden="true">/</span><span>{{ $a->displayName() }}</span></nav>
    <div class="pghead">
        <div>
            <h1>{{ $a->displayName() }} <span class="bdg up {{ $statusTone }}">{{ $a->status->label() }}</span><span class="bdg dombdg dm-{{ $domainKey }}">{{ $domainLabel }}</span></h1>
            <p class="psub">{{ $p?->specialty ?: 'Practice' }}{{ $p?->specialty ? ' practice' : '' }}. {{ $a->domainLabel() }} {{ $a->isPartner() ? 'SSO' : 'sign-up' }}{{ $planName ? ', '.$planName : '' }}, created {{ $fmt($a->created_at) }}.</p>
        </div>
        <div class="pgact" data-tour="account-actions">
            <button type="button" class="btn" x-on:click="$dispatch('edit-account-form', { accountId: {{ $a->id }} })"><x-au.icon name="edit" />Edit account</button>
            @if ($a->status === AccountStatus::Active)<button type="button" class="btn" wire:click="openStatus('suspended')">Suspend</button>@else<button type="button" class="btn" wire:click="openStatus('active')">Reactivate</button>@endif
            @if ($a->status !== AccountStatus::Inactive)<button type="button" class="btn" wire:click="openStatus('inactive')">Set inactive</button>@endif
        </div>
    </div>

    @if ($banner)
        <div class="banner"><span>This account is {{ $a->status->value }}{{ $a->status_reason ? ': '.$a->status_reason : '' }}. Its users can't sign in, and reminders are paused.</span><button type="button" class="btn sm" wire:click="openStatus('active')">Reactivate account</button></div>
    @endif

    <section data-tour="overview" class="card ovw">
        <div class="ch"><div><h2>Overview</h2><p>What the practice sees on its My Account overview</p></div><span class="m ovid">Domain <b class="dm-t-{{ $domainKey }}">{{ $domainLabel }}</b><span aria-hidden="true">·</span>Practice ID <b style="color:var(--navy)">{{ $a->pid }}</b></span></div>
        <div class="ocards">
            <div class="oc oc-st"><div class="oh"><span class="oi"><x-au.icon name="users" /></span>Account status</div><span class="opill {{ $intakeTone }}"><i></i>{{ $statusLabel }}</span><p>{{ $ovNote }}</p></div>
            <div class="oc oc-bl"><div class="oh"><span class="oi"><x-au.icon name="clock" /></span>Next billed date</div><b class="ov">{{ $nextBill ? $fmtY($nextBill) : '—' }}</b><p>{{ $billVia }}{{ $nextBill ? ', estimated' : '' }}</p></div>
            <div class="oc oc-pl"><div class="oh"><span class="oi"><x-au.icon name="card" /></span>Plan</div><b class="ov">{{ $planShort ?? 'No plan yet' }}</b><p>Plan subscription type: <b style="color:var(--navy)">{{ $cycleLabel ?? '—' }}</b></p></div>
            <div class="oc oc-py"><div class="oh"><span class="oi"><x-au.icon name="layers" /></span>Payment type</div><span class="opill navy">{{ $cycleLabel ?? '—' }}</span><p class="olg"><span><i style="background:var(--navy)"></i>Monthly</span><span><i style="background:#8a63d2"></i>Annually</span></p></div>
        </div>
        <div class="ofoot"><x-au.icon name="clock" /><span>Next annual policy review: <b>{{ $policyReview ? $fmtY($policyReview) : 'set once the intake is approved' }}</b></span></div>
    </section>

    <section data-tour="stats" class="kpis k4 sm" aria-label="Account figures">
        <div class="kpi"><div class="kl">Billable providers</div><div class="kvr"><span class="ki"><x-au.icon name="card" /></span><span class="kv">{{ $providers }}</span></div><div class="ks">{{ $planShort ? 'Charged on the '.$planShort.' plan' : 'No plan yet' }}</div></div>
        <div class="kpi"><div class="kl">Users</div><div class="kvr"><span class="ki"><x-au.icon name="users" /></span><span class="kv">{{ $users->count() }}</span></div><div class="ks">{{ $plural($admins, 'admin') }}, {{ $plural($users->count() - $admins, 'client') }}</div></div>
        <div class="kpi"><div class="kl">Last email</div><div class="kvr"><span class="ki"><x-au.icon name="mail" /></span><span class="kv">{{ $lastEmail ? $fmt($lastEmail->sent_at) : '—' }}</span></div><div class="ks">{{ $lastEmail ? $lastEmail->kind.', '.strtolower($rel($lastEmail->sent_at)) : 'None yet' }}</div></div>
        <div class="kpi"><div class="kl">Compliance team</div><div class="kvr"><span class="ki"><x-au.icon name="shield" /></span><span class="kv">{{ $teamFilled }}/5</span></div><div class="ks">{{ $sharedHotline ? 'Shared compliance hotline' : 'Own hotline' }}</div></div>
    </section>

    <div class="dgrid">
        <div class="c8 l12 stackcol">
            <section data-tour="users" class="card">
                <div class="ch"><div><h2>Users in this account</h2><p>Users can join the practice any time. Change role or login here, or open a user's settings.</p></div><button type="button" class="btn sm" wire:click="openAddUser"><x-au.icon name="plus" />Add user</button></div>
                @if ($users->isEmpty())
                    <p class="empty">No users yet. Add the practice admin first.</p>
                @else
                    <div class="tscroll"><table class="dt stack">
                        <thead><tr><th>User</th><th>Role</th><th class="hs">LMS</th><th class="hs">Last email</th><th class="hm">Last sign-in</th><th>Login</th></tr></thead>
                        <tbody>
                        @foreach ($users as $u)
                            @php
                                $m = $mails->firstWhere('user_id', $u->id);
                                $lms = $this->lmsRoles->get($u->id);
                                $lmsOn = $lms && ! $lms->suspended_at && ! $u->lms_suspended_at;
                            @endphp
                            <tr class="row" tabindex="0" wire:key="u-{{ $u->id }}">
                                <td class="w180"><div class="cell2"><b>{{ $u->name }}@if ($u->user_type === 'dummy') <span class="bdg b-neu">Dummy</span>@endif</b><small>{{ $u->email }}</small></div></td>
                                <td><select class="sel sm" aria-label="Role for {{ $u->name }}" wire:change="setRole({{ $u->id }}, $event.target.value)"><option value="admin" @selected($u->is_practice_admin)>Admin</option><option value="client" @selected(! $u->is_practice_admin)>Client</option></select></td>
                                <td class="hs nw">{!! $lmsOn ? e($lms->role->label()) : '<span class="m">Disabled</span>' !!}</td>
                                <td class="hs">@if ($m)<div class="cell2"><b style="font-weight:500">{{ $rel($m->sent_at) }}</b><small>{{ $m->kind }}</small></div>@else<span class="m">Never</span>@endif</td>
                                <td class="nw hm">@if ($u->last_login_at)<span title="{{ $u->last_login_at->format('M j, Y g:i A') }}">{{ $rel($u->last_login_at) }}</span>@else<span class="m">Never</span>@endif</td>
                                <td><button type="button" role="switch" class="sw" aria-checked="{{ $u->is_active ? 'true' : 'false' }}" aria-label="Login for {{ $u->name }}" wire:click="toggleActive({{ $u->id }})"><i></i></button></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </section>

            <section data-tour="team" class="card ctcard">
                <div class="ch"><div><h2>Compliance team</h2><p>One team for the whole practice, from the intake's Team screen. {{ $teamFilled }} of 5 roles filled.</p></div></div>
                <div class="cb">
                    @foreach ($teamRoles as $i => [$role, $key])
                        <div class="tm"><h3>{{ $role }}</h3><div class="f3">
                            <input class="inp" aria-label="{{ $role }} name" placeholder="Name" autocomplete="off" wire:model="ct.off.{{ $i }}.name">
                            <input class="inp" type="tel" aria-label="{{ $role }} phone" placeholder="Phone" autocomplete="off" wire:model="ct.off.{{ $i }}.phone">
                            <div><input class="inp" type="email" aria-label="{{ $role }} email" placeholder="Email" autocomplete="off" wire:model="ct.off.{{ $i }}.email" @error('ct.off.'.$i.'.email') aria-invalid="true" @enderror>@error('ct.off.'.$i.'.email')<p class="err">{{ $message }}</p>@enderror</div>
                        </div></div>
                    @endforeach
                    <div class="tm"><div class="f2">
                        <div class="fg" style="margin:0"><label>IT Vendor</label><input class="inp" autocomplete="off" wire:model="ct.it"></div>
                        <div class="fg" style="margin:0"><label>Hotline posters needed</label><input class="inp" inputmode="numeric" autocomplete="off" wire:model="ct.posters"></div>
                    </div></div>
                    <div class="tm">
                        <label class="ckrow" style="margin-bottom:10px"><input type="checkbox" wire:model.live="ct.shared">Uses Empower's shared compliance hotline instead of their own</label>
                        <div class="f2">
                            <div class="fg" style="margin:0"><label>Compliance hotline number</label><input class="inp" type="tel" autocomplete="off" wire:model="ct.hnum" @disabled($ct['shared'])></div>
                            <div class="fg" style="margin:0"><label>Compliance hotline email</label><input class="inp" type="email" autocomplete="off" wire:model="ct.hemail" @disabled($ct['shared'])>@error('ct.hemail')<p class="err">{{ $message }}</p>@enderror</div>
                        </div>
                    </div>
                    @foreach ([['committee', 'Compliance committee members'], ['board', 'Governing board members']] as [$kind, $title])
                        <div class="tm"><div class="mhead"><h3 class="tmh">{{ $title }}</h3><button type="button" class="lnk" wire:click="addMember('{{ $kind }}')">+ Add member</button></div>
                            @foreach ($ct[$kind] as $mi => $mem)
                                <div class="f3" style="grid-template-columns:minmax(0,1fr) minmax(0,1fr) 34px;margin-bottom:6px" wire:key="{{ $kind }}-{{ $mi }}">
                                    <input class="inp" placeholder="Name" aria-label="Member name" wire:model="ct.{{ $kind }}.{{ $mi }}.name">
                                    <input class="inp" placeholder="Title" aria-label="Member title" wire:model="ct.{{ $kind }}.{{ $mi }}.title">
                                    <button type="button" class="ia del" aria-label="Remove member" wire:click="removeMember('{{ $kind }}', {{ $mi }})"><x-au.icon name="x" /></button>
                                </div>
                            @endforeach
                        </div>
                    @endforeach
                    <div class="ffoot" style="justify-content:flex-end"><button type="button" class="btn pri" wire:click="saveTeam">Save team</button></div>
                </div>
            </section>
        </div>

        <div class="c4 l12 stackcol">
            <section class="card"><div class="ch"><div><h2>Practice intake</h2><p>One intake per practice, filled by its team</p></div></div><div class="cb">
                <ol class="steps">
                    @foreach ($stepRows as $i => [$n, $dt])
                        @php $st = $i < $idx || ($i === $idx && $i >= 5) ? 'done' : ($i === $idx ? 'cur' : ''); @endphp
                        <li class="{{ $st }}"><span class="si">@if ($st === 'done')<x-au.icon name="check" />@elseif ($st === 'cur')<x-au.icon name="edit" />@else<x-au.icon name="dash" />@endif</span><span>{{ $n }}</span><span class="sd">{{ $dt ?: ($st === 'cur' ? $curNote : '') }}</span></li>
                    @endforeach
                </ol>
                <p class="m" style="margin-top:10px;font-size:13px">{{ $say }}</p>
                @if ($status === AccountIntakeStatus::ReviewPending)
                    <div class="dr-act"><button type="button" class="btn sm pri" wire:click="approveIntake" wire:confirm="Approve this intake? Every document with a file ready is approved and the practice is emailed."><x-au.icon name="check" />Approve</button><button type="button" class="btn sm" wire:click="openIntake('sendback')">Send back for resubmission</button><button type="button" class="btn sm redt" wire:click="openIntake('reject')">Reject</button></div>
                @elseif ($status === AccountIntakeStatus::Approved)
                    <div class="dr-act"><button type="button" class="btn sm" wire:click="resubmitIntake" wire:confirm="Send the intake back to the practice to certify and submit again?">Send back for resubmission</button></div>
                @elseif ($status === AccountIntakeStatus::Rejected && $a->intake_closed_at)
                    <div class="dr-act"><button type="button" class="btn sm" wire:click="reopenIntake">Reopen intake</button></div>
                @endif
            </div></section>

            <section class="card"><div class="ch"><div><h2>Reminder schedule</h2><p>Kept as a record of every reminder sent</p></div></div><div class="cb">
                <dl class="dl">
                    <dt>Practice intake</dt><dd><span class="bdg {{ $intakeBadge }}">{{ $statusLabel }}</span></dd>
                    <dt>Account status</dt><dd><span class="bdg {{ $statusTone }}">{{ $a->status->label() }}</span></dd>
                    <dt>Last email</dt><dd>@if ($lastEmail){{ $fmt($lastEmail->sent_at) }}<small class="m" style="display:block;font-weight:500">{{ $lastEmail->kind }}, {{ strtolower($rel($lastEmail->sent_at)) }}</small>@else None yet @endif</dd>
                    <dt>Sent to</dt><dd>@forelse ($targets as $t)<span style="display:block">{{ $t->name }}<small class="m" style="font-weight:500">, {{ $recipients->roleLabel($a, $t) }}</small></span>@empty<span class="m">No active admin or office manager</span>@endforelse</dd>
                    <dt>Schedule</dt><dd>@if ($sched)<span class="bdg {{ $custom ? 'b-pri' : 'b-neu' }}">{{ $custom ? 'Custom' : 'Default' }}</span> {{ $polText }}@else<span class="m">None for {{ strtolower($status->label()) }}</span>@endif</dd>
                    @if ($state->category)<dt>Counted from</dt><dd>{{ $fmt($state->startedAt) }}, {{ $state->category === 'reo' ? 'sent back' : 'invitation' }} (day {{ $state->ageDays }})</dd>@endif
                    <dt>Next reminder</dt><dd>@if ($reminderText === 'DUE')<span class="bdg b-bad">Due today</span>@else{{ $reminderText }}@endif</dd>
                    <dt>Reminders sent</dt><dd>{{ $reminderDates->count() }}{{ $reminderDates->isNotEmpty() ? ', last on '.$fmt($reminderDates->first()) : '' }}</dd>
                </dl>
                @if ($reminderDates->isNotEmpty())
                    <ol class="hist">@foreach ($reminderDates->take(6) as $d)<li><span><span class="bdg b-warn">Reminder</span></span><span>{{ $fmt($d) }}</span></li>@endforeach</ol>
                    @if ($reminderDates->count() > 6)<p class="m" style="font-size:12px;margin-top:4px">and {{ $reminderDates->count() - 6 }} earlier</p>@endif
                @endif
                <div class="dr-act">
                    <button type="button" class="btn sm pri" wire:click="remind" wire:confirm="Send the intake reminder now, outside the schedule?" @disabled(! $state->canRemind) title="{{ $state->canRemind ? 'Send the intake reminder now, outside the schedule' : 'Only while the intake is with the practice, and the account is active with an active admin or office manager' }}"><x-au.icon name="send" />Send reminder now</button>
                    <button type="button" class="btn sm" wire:click="openSchedule">Change schedule</button>
                    <button type="button" class="btn sm" wire:click="exportEmails" @disabled($mails->isEmpty())>Export email log</button>
                </div>
            </div></section>
        </div>

        <section class="card c7 l12 pinfo">
            <div class="ch"><div><h2>Practice Information</h2><p>{{ $ext ? "Synced from {$ext} and shown in the practice's compliance manuals." : "Entered at Marketplace sign-up and shown in the practice's compliance manuals." }}</p></div><div class="ca">@if ($ext)<span class="bdg b-pri">Synced from {{ $ext }}</span>@endif<button type="button" class="btn sm" x-on:click="$dispatch('edit-account-form', { accountId: {{ $a->id }} })"><x-au.icon name="edit" />Edit</button></div></div>
            <div class="cb">
                <h3>Practice details</h3><dl class="pig c2">{!! $item('Legal name', $p?->legal_practice_name ?: $p?->name ?: $a->name) !!}{!! $item('DBA', $p?->dba_name) !!}{!! $item('Practice type', $p?->practice_type) !!}{!! $item('Number of providers', $plural($providers, 'billable provider')) !!}</dl>
                <h3>Identifiers</h3><dl class="pig c3">{!! $item('Group NPI', $p?->npi_number) !!}{!! $item('Tax ID (EIN)', $p?->tax_id) !!}{!! $item(($ext ?? 'Marketplace').' practice ID', $a->pid) !!}@if (filled($p?->provider_code)){!! $item('Provider code', $p->provider_code) !!}@endif @if ($p?->be_id !== null){!! $item('Practice code (BE ID)',(string) $p->be_id) !!}{!! $item('Parent entity ID', $p->be_parent_id !== null ? (string) $p->be_parent_id : null) !!}{!! $item('Entity type', $p->be_is_child === null && $p->be_has_child === null ? null : ($p->be_is_child ? 'Child' : 'Parent').($p->be_has_child ? ' (has child entities)' : '')) !!}@endif</dl>
                <h3>Contact</h3><dl class="pig c2">{!! $item('Main phone', $p?->main_phone ?: $p?->phone) !!}{!! $item('Main email', $p?->main_email) !!}</dl>
                <h3>Locations</h3><dl class="pig c2">{!! $item('Primary address', $p?->address) !!}@if (filled($p?->billing_address)){!! $item('Billing address', collect([$p->billing_address['address1'] ?? null, $p->billing_address['city'] ?? null, $p->billing_address['state'] ?? null, $p->billing_address['zip'] ?? null])->filter()->implode(', ')) !!}@endif{!! $item('Other locations', implode('; ', $p?->locationsList() ?? [])) !!}</dl>
                <h3>Account</h3><dl class="pig c2">{!! $item('Admin name', $users->firstWhere('is_practice_admin', true)?->name) !!}{!! $item('Plan', $p?->partnerPlanLabel()) !!}</dl>
            </div>
        </section>

        <section class="card c5 l12" id="plan-change" style="scroll-margin-top:90px">
            <div class="ch"><div><h2>Plan</h2><p>Billed per billable provider.</p></div></div>
            <div class="cb">
                <div class="pcharge"><div><span class="m">Charged per month</span><b>{{ $planName ? $money($perMonth) : '—' }}</b></div><div class="pcr"><span class="m">{{ $cycle === BillingCycle::Annual ? 'Billed yearly' : 'Next charge' }}</span><b>{{ $planName ? $money($perCycle) : '—' }}</b>@if ($nextBill)<small>on {{ $fmtY($nextBill) }}</small>@endif</div></div>
                <dl class="dl">
                    <dt>Plan</dt><dd>@if ($planName)<span class="bdg b-pri" title="{{ $planName }}"><i class="pdot" style="background:{{ $plans[$planName] ?? 'var(--pri)' }};width:8px;height:8px"></i>{{ $planName }}</span>@else<span class="m">No plan yet</span>@endif</dd>
                    <dt>Plan subscription type</dt><dd>{{ $cycleLabel ?? '—' }}</dd>
                    <dt>Payment type</dt><dd>{{ $cycleLabel ?? '—' }}</dd>
                    <dt>Billable providers</dt><dd>{{ $providers }} × {{ $money($monthPrice) }} a month</dd>
                    <dt>Billed via</dt><dd>{{ $billVia }}</dd>
                </dl>
                @if ($req = $this->packageRequest)
                    <div class="banner" style="margin:12px 0 0;background:var(--pri-l);color:var(--pri-t)" role="status"><span><b>{{ ['approved' => 'Package change approved', 'more_info' => 'Waiting for the client (information requested)'][$req->status] ?? 'Package change requested' }}:</b> {{ $req->from?->name ?? 'No plan' }} → {{ $req->to->name }}, {{ $req->effective_on ? 'from '.$req->effective_on->format('M j, Y').' ('.$req->change_type.')' : ($req->effective === 'next' ? 'on the next billed date' : 'now') }}. {{ $req->reason }}{{ $req->note ? ': '.$req->note : '' }}. Asked by {{ $req->requestedBy?->name ?? 'an admin' }} on {{ $req->created_at->format('M j') }}. {{ $req->isApproved() ? 'It becomes a new order on its start date; nothing is charged.' : 'Nothing has been charged or changed yet.' }}@if($req->admin_comment) <span data-plan-admin-comment>Your comment: {{ $req->admin_comment }}</span>@endif@if($req->terms_accepted_at) <span data-plan-agreement>Agreed to the {{ $req->change_type }} terms ({{ $req->terms_version }}) on {{ $req->terms_accepted_at->timezone(config('app.timezone'))->format('M j, Y g:i A T') }}, IP {{ $req->terms_accepted_ip }}, {{ \App\Services\ClientActivity::device($req->terms_accepted_user_agent) }}.</span>@endif</span>
                        @if ($req->change_type)
                            @if ($req->isOpen())<button type="button" class="btn sm pri" data-decide="approve" wire:click="openDecision('approve')">Approve</button><button type="button" class="btn sm" data-decide="more_info" wire:click="openDecision('more_info')">Request info</button><button type="button" class="btn sm" data-decide="reject" wire:click="openDecision('reject')">Reject</button>@endif
                            <button type="button" class="btn sm" wire:click="resolveRequest('cancelled')" wire:confirm="Cancel this request? The client can then send a new one.">Cancel request</button>
                        @else
                        @if ($order)<button type="button" class="btn sm pri" data-approve-package-change wire:click="approvePackageChange" wire:confirm="Approve this change? A new order is created for {{ $req->to->name }} with the client's intake data carried over (they fill in nothing again), the current order is closed, and nothing is charged now.">Approve &amp; create order</button><button type="button" class="btn sm" wire:click="openPlan(true)">Apply to current order</button>@endif<button type="button" class="btn sm" wire:click="resolveRequest('done')" wire:confirm="Mark this package change as done without changing the plan here? Use this only if you already changed the order.">Mark done</button><button type="button" class="btn sm" wire:click="resolveRequest('cancelled')">Cancel request</button>@endif</div>
                @endif
                @php
                    $schedProviders = $a->practices->max('scheduled_billable_providers');
                    $hasSched = $order && app(\App\Services\AccountPlanChange::class)->hasScheduled($order, $schedProviders);
                @endphp
                @if ($hasSched)
                    <div class="banner" style="margin:12px 0 0;background:var(--warn-l, #fff3d6);color:var(--warn, #8a5a00)" role="status"><span><b>Scheduled for {{ $nextBill ? $fmtY($nextBill) : 'the next billed date' }}:</b> @php $parts = array_filter([$order->scheduledPackage ? 'package '.$order->scheduledPackage->name : null, $order->scheduled_billing_cycle ? 'billing '.strtolower($order->scheduled_billing_cycle->label()) : null, $schedProviders ? $plural((int) $schedProviders, 'billable provider') : null]); @endphp{{ implode(', ', $parts) }}. Nothing is charged by the change itself.</span>
                        <button type="button" class="btn sm" wire:click="cancelScheduledPlan" wire:confirm="Cancel the scheduled plan change?">Cancel scheduled change</button></div>
                @endif
                <div class="dr-act">
                    @if ($order)<button type="button" class="btn sm pri" wire:click="openPlan">Change plan</button>@endif
                    <button type="button" class="btn sm" wire:click="openPackage" @disabled($req ?? false) title="{{ ($req ?? false) ? 'A request is already waiting' : 'Ask for a different package' }}">Request package change</button>
                    <button type="button" class="btn sm" wire:click="openPayments">Payment history</button>
                    <button type="button" class="btn sm" wire:click="openOrders">Orders<span class="m" style="font-weight:600">{{ $a->orders()->count() }}</span></button>
                </div>
            </div>
        </section>

        <section class="card c12">
            <div class="ch"><div><h2>Activity log</h2><p>Everything for this practice, newest first: emails, intake reviews, plan, billing and status changes</p></div>
                <div class="ca">
                    <div class="seg" role="radiogroup" aria-label="Show">
                        @foreach ([['all', 'All'], ['acct', 'Account changes'], ['email', 'Emails and intake']] as [$k, $t])
                            <button type="button" role="radio" aria-checked="{{ $actf === $k ? 'true' : 'false' }}" wire:click="$set('actf', '{{ $k }}')">{{ $t }}</button>
                        @endforeach
                    </div>
                    <button type="button" class="btn sm" wire:click="exportLog" @disabled($this->activity->isEmpty())>Export log</button>
                </div>
            </div>
            @if ($log->isEmpty())
                <p class="empty">Nothing logged yet.</p>
            @else
                <div class="tscroll h420"><table class="dt stack">
                    <thead><tr><th>Date</th><th>Type</th><th>Activity</th><th>Details</th><th class="hm">Reason</th><th class="hs">By</th></tr></thead>
                    <tbody>
                    @foreach ($log as $x)
                        <tr>
                            <td class="nw">{{ $fmt($x['date']) }}</td>
                            <td><span class="bdg {{ $typeTone[$x['type']] }}">{{ $x['type'] }}</span></td>
                            <td>@if (in_array($x['type'], ['Email', 'Intake'], true))<span class="bdg {{ $kindTone[$x['what']] ?? 'b-neu' }}">{{ $x['what'] }}</span>@else<b style="color:var(--navy);font-weight:600">{{ $x['what'] }}</b>@endif</td>
                            <td class="adet">{!! $v($x['details']) !!}</td>
                            <td class="hm">{!! $v($x['reason']) !!}</td>
                            <td class="hs">{{ $x['by'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
            <div class="tfoot"><span>{{ $plural($log->count(), 'entry', 'entries') }}{{ $actf === 'all' ? '' : ' of '.$this->activity->count() }}</span><span>Kept as the practice's record, including every reminder sent.</span></div>
        </section>
    </div>
</div>

@if ($modal !== '')
    <div class="scrim" wire:click="closeModal"></div>
    @if ($modal === 'status')
        @php
            $t = ['suspended' => ['Suspend', "Its users can't sign in and reminders pause, until you reactivate it."], 'inactive' => ['Set inactive', "Use this when the practice has closed or cancelled. Users can't sign in, reminders stop, and billing stops."], 'active' => ['Reactivate', 'Its users can sign in again, and reminders resume on the schedule.']][$statusTo];
        @endphp
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="saveStatus" novalidate x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">{{ $t[0] }} {{ $a->displayName() }}?</h2>
                <p class="hint">{{ $t[1] }} Now {{ strtolower($a->status->label()) }}. The change and its reason go into the account log.</p>
                <div class="fg"><label for="as-r">Reason</label><select id="as-r" class="sel" wire:model="reason"><option value="">Pick a reason</option>@foreach (\App\Services\AccountStatusService::REASONS[$statusTo] as $r)<option>{{ $r }}</option>@endforeach</select>@error('reason')<p class="err">{{ $message }}</p>@enderror</div>
                <div class="fg"><label for="as-n">Notes</label><textarea id="as-n" class="inp ta" rows="3" wire:model="notes" placeholder="What happened, and who asked for it. Required when the reason is Other."></textarea>@error('note')<p class="err">{{ $message }}</p>@enderror</div>
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn {{ $statusTo === 'active' ? 'pri' : 'dfill' }}">{{ $t[0] }} account</button></div>
        </form>
    @elseif ($modal === 'schedule')
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="saveSchedule" novalidate x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">Reminder schedule, {{ $a->displayName() }}</h2>
                <p class="hint">Reminders go to this practice's admins and office manager while its submission is with the practice. A custom schedule is used for every category. The email drafts, and turning a category on or off, stay on Intake Reminders.</p>
                <div class="rads" role="radiogroup" aria-label="Which schedule"><label><input type="radio" value="default" wire:model.live="sMode"><span>Use the default</span></label><label><input type="radio" value="custom" wire:model.live="sMode"><span>Custom for this account</span></label></div>
                <fieldset class="fs" @disabled($sMode === 'default')><legend>Schedule</legend>
                    @foreach ([['sWin', 'First period, counted from the invitation (or from the day it was sent back)', 7, 365, [[60, '60 days'], [90, '90 days']]], ['sE1', 'During the first period, send every', 1, 90, [[7, 'Week'], [15, '15 days'], [30, 'Month']]], ['sE2', 'After the first period, send every', 0, 180, [[15, '15 days'], [30, 'Month'], [0, 'Stop']]]] as [$k, $label, $min, $max, $picks])
                        <div class="fg"><label for="rm-{{ $k }}">{{ $label }}</label>
                            <div class="qp">@foreach ($picks as $pk)<button type="button" class="chipb {{ (string) $this->$k === (string) $pk[0] ? 'on' : '' }}" wire:click="pickSchedule('{{ $k }}', {{ $pk[0] }})">{{ $pk[1] }}</button>@endforeach</div>
                            <div class="rmrow"><input id="rm-{{ $k }}" class="inp" type="number" inputmode="numeric" min="{{ $min }}" max="{{ $max }}" wire:model.live.debounce.400ms="{{ $k }}"><span class="m">days</span></div>
                            @error($k)<p class="err">{{ $message }}</p>@enderror</div>
                    @endforeach
                    <p class="rmprev" aria-live="polite">{{ $this->scheduleLine() }}</p>
                </fieldset>
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn pri">Save schedule</button></div>
        </form>
    @elseif ($modal === 'intake')
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="saveIntake" novalidate x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">{{ $statusTo === 'reject' ? 'Reject' : 'Send back' }} the intake of {{ $a->displayName() }}?</h2>
                <p class="hint">{{ $statusTo === 'reject' ? 'Use this when the details are not genuine. The intake is closed, reminders stop, and it shows as Rejected until you reopen it.' : 'The practice gets your notes by email and fills the intake in again. Its answers and uploads are kept, and reminders start from today.' }}</p>
                <div class="fg"><label for="ik-n">{{ $statusTo === 'reject' ? 'Why are the details not genuine?' : 'What needs to be fixed?' }}</label><textarea id="ik-n" class="inp ta" rows="4" wire:model="notes"></textarea>@error('note')<p class="err">{{ $message }}</p>@enderror</div>
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn {{ $statusTo === 'reject' ? 'dfill' : 'pri' }}">{{ $statusTo === 'reject' ? 'Reject intake' : 'Send back' }}</button></div>
        </form>
    @elseif ($modal === 'pay')
        <div class="modal wide" role="dialog" aria-modal="true" aria-labelledby="md-t" x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><div class="mhead"><h2 id="md-t">Payment history, {{ $a->displayName() }}</h2><button type="button" class="btn sm" wire:click="exportPayments" @disabled($this->payments->isEmpty())>Export</button></div>
                @if ($this->payments->isEmpty())<p class="empty">No payments yet.</p>@else
                    <div class="tscroll h340"><table class="dt"><thead><tr><th>Date</th><th>Plan</th><th class="num">Amount</th><th>Result</th><th class="hm">Transaction</th></tr></thead><tbody>
                        @foreach ($this->payments as $pm)<tr><td class="nw">{{ $pm->created_at->format('M j, Y') }}</td><td>{{ $pm->package?->name ?? '—' }}</td><td class="num">${{ number_format((float) $pm->amount, 2) }}</td><td><span class="bdg {{ $pm->success ? 'b-ok' : 'b-bad' }}" title="{{ $pm->message }}">{{ $pm->success ? 'Paid' : 'Failed' }}</span></td><td class="hm nw">{{ $pm->transaction_id ?: '—' }}</td></tr>@endforeach
                    </tbody></table></div>
                @endif
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Close</button></div>
        </div>
    @elseif ($modal === 'orders')
        <div class="modal wide" role="dialog" aria-modal="true" aria-labelledby="md-t" x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><div class="mhead"><h2 id="md-t">Orders, {{ $a->displayName() }}</h2><button type="button" class="btn sm" wire:click="exportOrders" @disabled($this->accountOrders->isEmpty())>Export</button></div>
                @if ($this->accountOrders->isEmpty())<p class="empty">No orders yet.</p>@else
                    <div class="tscroll h340"><table class="dt"><thead><tr><th>Order</th><th>Plan</th><th>Billing</th><th>Payment</th><th class="num">Paid</th><th class="hm">Next bill date</th></tr></thead><tbody>
                        @foreach ($this->accountOrders as $o)<tr><td class="nw"><a class="lnk" href="{{ route('admin.orders.edit', $o) }}">#{{ $o->id }}</a><small class="m" style="display:block">{{ $o->created_at->format('M j, Y') }}</small></td><td>{{ $o->package?->name ?? '—' }}</td><td>{{ $o->billing_cycle?->label() ?? '—' }}</td><td><span class="bdg b-neu">{{ str($o->payment_status->value)->replace('_', ' ')->title() }}</span></td><td class="num">${{ number_format((float) $o->amount_paid, 2) }}</td><td class="hm nw">{{ $o->next_bill_date?->format('M j, Y') ?? '—' }}</td></tr>@endforeach
                    </tbody></table></div>
                @endif
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Close</button></div>
        </div>
    @elseif ($modal === 'plan')
        @php
            $curPkg = $this->order?->package; $rank = fn (?Package $p) => $p === null ? 0 : ((float) $p->annual_price > 0 ? (float) $p->annual_price : INF); $curPrice = $rank($curPkg);
            $newPkg = Package::find((int) $pkgTo); $cyc = BillingCycle::tryFrom($pkgCycle) ?? BillingCycle::Annual;
            $unit = $newPkg?->priceForCycle($cyc); $perCycle = $unit !== null ? $unit * $pkgProviders : null;
            $perMonth = $unit !== null ? ($cyc === BillingCycle::Annual ? $unit / 12 : $unit) * $pkgProviders : null;
            $nb = $this->order?->next_bill_date;
        @endphp
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="savePlan" novalidate x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">Change plan, {{ $a->displayName() }}</h2>
                <p class="hint">{{ $curPkg ? 'Now on the '.$curPkg->name.' plan.' : 'No plan yet.' }} This changes the order's package, billing period and billable providers. <b>Nothing is charged</b>: with "Now" the order changes at once and the new price applies from the next renewal. The change and its reason go into the account log.</p>
                <fieldset class="fs"><legend>Package</legend><div class="plist">
                    @foreach ($this->packages as $pk)
                        @php $cur = $curPkg && $curPkg->id === $pk->id; $tag = $cur ? ['b-neu', 'Current'] : ($rank($pk) > $curPrice ? ['b-ok', 'Upgrade'] : ['b-warn', 'Downgrade']); @endphp
                        <label class="{{ $cur ? 'cur' : '' }}"><input type="radio" value="{{ $pk->id }}" wire:model.live="pkgTo"><i class="pdot" style="background:{{ $plans[$pk->name] ?? 'var(--pri)' }}"></i><span><b>{{ $pk->name }}</b><small>{{ $pk->tagline }}</small></span><em class="bdg {{ $tag[0] }}">{{ $tag[1] }}</em></label>
                    @endforeach
                </div>@error('pkg')<p class="err">{{ $message }}</p>@enderror</fieldset>
                <div class="f2"><div class="fg"><label for="pl-c">Billing</label><select id="pl-c" class="sel" wire:model.live="pkgCycle"><option value="monthly">Monthly</option><option value="annual">Annually</option></select>@error('cycle')<p class="err">{{ $message }}</p>@enderror</div>
                    <div class="fg"><span class="lbl" id="pl-p-l">Billable providers</span><div class="step" role="group" aria-labelledby="pl-p-l"><button type="button" class="btn sm" aria-label="One fewer provider" wire:click="stepProviders(-1)" @disabled($pkgProviders <= 1)>−</button><b aria-live="polite" style="min-width:36px;text-align:center">{{ $pkgProviders }}</b><button type="button" class="btn sm" aria-label="One more provider" wire:click="stepProviders(1)">+</button></div>@error('providers')<p class="err">{{ $message }}</p>@enderror</div></div>
                <p class="hint" style="margin-top:0">New price: <b>{{ $perCycle !== null ? $money($perCycle) : '—' }}</b> {{ $cyc === BillingCycle::Annual ? 'a year' : 'a month' }}@if ($perMonth !== null && $cyc === BillingCycle::Annual) ({{ $money($perMonth) }} a month)@endif for {{ $plural($pkgProviders, 'provider') }}.</p>
                <fieldset class="fs"><legend>Takes effect</legend><div class="rads"><label><input type="radio" value="now" wire:model="pkgWhen"><span>Now</span></label><label><input type="radio" value="next" wire:model="pkgWhen" @disabled(! $nb)><span>On the next billed date{{ $nb ? ', '.$fmtY($nb) : ' (none set)' }}</span></label></div>@error('when')<p class="err">{{ $message }}</p>@enderror</fieldset>
                <div class="fg"><label for="pl-r">Reason</label><select id="pl-r" class="sel" wire:model="reason"><option value="">Pick a reason</option>@foreach (App\Models\PlanChangeRequest::REASONS as $rs)<option>{{ $rs }}</option>@endforeach</select>@error('reason')<p class="err">{{ $message }}</p>@enderror</div>
                <div class="fg"><label for="pl-n">Notes</label><textarea id="pl-n" class="inp ta" rows="2" wire:model="notes" placeholder="Required when the reason is Other."></textarea>@error('note')<p class="err">{{ $message }}</p>@enderror</div>
                @if ($answersRequest)<p class="hint">Saving also marks the waiting package request as done.</p>@endif
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn pri">{{ $pkgWhen === 'next' ? 'Schedule change' : 'Change plan' }}</button></div>
        </form>
    @elseif ($modal === 'package')
        @php $curPkg = $this->order?->package; $rank = fn (?Package $p) => $p === null ? 0 : ((float) $p->annual_price > 0 ? (float) $p->annual_price : INF); $curPrice = $rank($curPkg); @endphp
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="requestPackage" novalidate x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">Request a package change, {{ $a->displayName() }}</h2>
                <p class="hint">{{ $curPkg ? 'Now on the '.$curPkg->name.' plan.' : 'No plan yet.' }} This sends a request to the Empower team. Nothing is charged or changed until it is done on the order, and the request and its reason go into the account log.</p>
                <fieldset class="fs"><legend>New package</legend><div class="plist">
                    @foreach ($this->packages as $pk)
                        @php $cur = $curPkg && $curPkg->id === $pk->id; $tag = $cur ? ['b-neu', 'Current'] : ($rank($pk) > $curPrice ? ['b-ok', 'Upgrade'] : ['b-warn', 'Downgrade']); @endphp
                        <label class="{{ $cur ? 'cur' : '' }}"><input type="radio" value="{{ $pk->id }}" wire:model="pkgTo" @disabled($cur)><i class="pdot" style="background:{{ $plans[$pk->name] ?? 'var(--pri)' }}"></i><span><b>{{ $pk->name }}</b><small>{{ $pk->tagline }}</small></span><em class="bdg {{ $tag[0] }}">{{ $tag[1] }}</em></label>
                    @endforeach
                </div>@error('pkg')<p class="err">{{ $message }}</p>@enderror</fieldset>
                <div class="f2"><div class="fg"><label for="pk-c">Billing</label><select id="pk-c" class="sel" wire:model="pkgCycle"><option value="monthly">Monthly</option><option value="annual">Annually</option></select></div>
                    <div class="fg"><span class="lbl">Takes effect</span><div class="rads"><label><input type="radio" value="now" wire:model="pkgWhen"><span>Now</span></label><label><input type="radio" value="next" wire:model="pkgWhen"><span>On the next billed date</span></label></div></div></div>
                <div class="fg"><label for="pk-r">Reason</label><select id="pk-r" class="sel" wire:model="reason"><option value="">Pick a reason</option>@foreach (App\Models\PlanChangeRequest::REASONS as $r)<option>{{ $r }}</option>@endforeach</select>@error('reason')<p class="err">{{ $message }}</p>@enderror</div>
                <div class="fg"><label for="pk-n">Notes</label><textarea id="pk-n" class="inp ta" rows="3" wire:model="notes" placeholder="What the practice asked for, and who asked. Required when the reason is Other."></textarea>@error('note')<p class="err">{{ $message }}</p>@enderror</div>
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn pri">Send request</button></div>
        </form>
    @elseif ($modal === 'decision')
        @php $dreq = $this->packageRequest; $dt = $decisionType; @endphp
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="decide" novalidate data-decision-modal="{{ $dt }}" x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">{{ ['approve' => 'Approve this plan change', 'more_info' => 'Ask the client for more information', 'reject' => 'Reject this plan change'][$dt] ?? 'Plan change' }}</h2>
                <p class="hint">{{ $dreq?->from?->name ?? 'No plan' }} → {{ $dreq?->to?->name }}@if ($dreq?->effective_on), starts {{ $dreq->effective_on->format('M j, Y') }}@endif. @if ($dt === 'approve')It becomes a new order on that date and the client is told now. Nothing is charged by the change itself.@else The client sees your comment on their Plan page and by email.@endif</p>
                <div class="fg"><label for="dc">{{ $dt === 'approve' ? 'Comment for the client (optional)' : 'Comment for the client' }}</label><textarea id="dc" class="inp ta" rows="4" maxlength="1000" wire:model="decisionComment"></textarea>@error('comment')<p class="err">{{ $message }}</p>@enderror</div>
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn pri" data-decision-submit>{{ ['approve' => 'Approve', 'more_info' => 'Send request for information', 'reject' => 'Reject'][$dt] ?? 'Save' }}</button></div>
        </form>
    @elseif ($modal === 'user')
        <form class="modal" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="saveUser" novalidate x-data x-on:keydown.escape.window="$wire.closeModal()">
            <div class="mb"><h2 id="md-t">Add a user to {{ $a->displayName() }}</h2>
                <div class="fg"><label for="nu-n">Full name</label><input id="nu-n" class="inp" autocomplete="off" wire:model="uName">@error('uName')<p class="err">{{ $message }}</p>@enderror</div>
                <div class="fg"><label for="nu-e">Email</label><input id="nu-e" class="inp" type="email" autocomplete="off" wire:model="uEmail">@error('uEmail')<p class="err">{{ $message }}</p>@enderror</div>
                <div class="fg"><label for="nu-r">Role</label><select id="nu-r" class="sel" wire:model="uRole"><option value="client">Client</option><option value="admin">Admin</option></select></div>
                <p class="hint">They get an invitation email with a temporary password and must choose their own at first sign-in.</p>
            </div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeModal">Cancel</button><button type="submit" class="btn pri">Add user</button></div>
        </form>
    @endif
@endif
<livewire:admin.account-form />
</div>
