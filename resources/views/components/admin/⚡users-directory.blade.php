<?php

use App\Enums\AccountIntakeStatus;
use App\Enums\LmsRole;
use App\Models\Account;
use App\Models\User;
use App\Services\AccountUsers;
use App\Enums\PaymentStatus;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Services\IntakeReminderSender;
use App\Services\LmsAccessControl;
use App\Services\LmsOnboarding;
use App\Services\TrialBillingService;
use App\Services\UserDirectory;
use App\Services\UserRemoval;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Accounts & Users > Users: every user with their account, role, LMS role and intake status. Filters,
 * grouping, sorting, bulk role / login / reminder, Excel export and delete.
 */
new class extends Component
{
    public const PLANS = [
        'Essential Compliance' => '#8da2b5', 'Professional Compliance' => '#2299dd',
        'Advanced Compliance' => '#1a9a68', 'Complete Compliance' => '#0e3a61',
    ];

    /** Status filter key => label (same keys as the Accounts page). */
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

    #[Url(as: 'account')]
    public string $accountId = 'all';

    #[Url(as: 'role')]
    public string $role = 'all';

    #[Url(as: 'status')]
    public string $status = '';

    #[Url(as: 'lms')]
    public string $lms = 'all';

    #[Url(as: 'login')]
    public string $login = 'all';

    #[Url(as: 'group')]
    public string $group = 'account';

    public string $sortKey = 'name';

    public int $sortDir = 1;

    /** How many rows the table shows; "Show more" adds another page, so a big list stays quick to draw. */
    public int $limit = 100;

    public const PAGE = 100;

    /** The user whose side drawer is open. */
    public ?int $openId = null;

    /** The user whose client-side "My Account" summary is open in the popup. */
    public ?int $viewId = null;

    /** The New user dialog (the prototype's modal): who, which account, role and user type. */
    public bool $newOpen = false;

    public string $nName = '';

    public string $nEmail = '';

    public string $nDomain = 'talkehr';

    public string $nAccount = '';

    public string $nRole = 'client';

    public string $nType = 'actual';

    /** @var array<int, string> ticked user ids */
    public array $sel = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        if ($this->domain !== 'all' && ! array_key_exists($this->domain, Account::DOMAINS)) {
            $this->domain = 'all';
        }
        if (! in_array($this->group, ['account', 'domain', 'none'], true)) {
            $this->group = 'account';
        }
        if (! in_array($this->role, ['all', 'admin', 'client', 'staff'], true)) {
            $this->role = 'all';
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
        $this->status = implode(',', in_array($key, $keys, true) ? array_values(array_diff($keys, [$key])) : [...$keys, $key]);
    }

    public function clearStatus(): void
    {
        $this->status = '';
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'domain', 'accountId', 'role', 'status', 'lms', 'login', 'group'], true)) {
            $this->limit = self::PAGE;
        }
    }

    public function openNew(): void
    {
        $this->reset(['nName', 'nEmail', 'nAccount']);
        $this->nRole = 'client';
        $this->nType = 'actual';
        $this->nDomain = $this->domain !== 'all' ? $this->domain : 'talkehr';
        $this->resetErrorBag();
        $this->newOpen = true;
    }

    public function closeNew(): void
    {
        $this->newOpen = false;
    }

    public function updatedNDomain(): void
    {
        $this->nAccount = '';
    }

    public function saveNew(AccountUsers $users): void
    {
        $this->validate([
            'nName' => ['required', 'string', 'max:150', "regex:/^[\p{L}\s.'-]+$/u"],
            'nEmail' => ['required', 'email:rfc,filter', 'max:255', 'unique:users,email'],
            'nDomain' => ['required', 'in:talkehr,cch,marketplace'],
            'nAccount' => ['required', 'exists:accounts,id'],
            'nRole' => ['required', 'in:admin,client'],
            'nType' => ['required', 'in:actual,dummy'],
        ], [
            'nName.required' => 'Enter a name.', 'nName.regex' => 'Please enter a valid name using letters only.',
            'nEmail.required' => 'Email is required.', 'nEmail.email' => 'Please enter a valid email address.', 'nEmail.unique' => 'A user with this email already exists.',
            'nAccount.required' => 'Pick the account this user belongs to.',
        ]);

        $account = Account::where('source', $this->nDomain)->find($this->nAccount);
        if (! $account) {
            $this->addError('nAccount', 'Pick an account from this domain.');

            return;
        }

        $user = $users->add($account, $this->nName, $this->nEmail, $this->nRole === 'admin', auth()->user());
        if ($this->nType === 'dummy') {
            $user->update(['user_type' => 'dummy']);
        }

        $this->newOpen = false;
        $this->changed("{$user->name} added to {$account->displayName()}, and an invitation sent.");
    }

    public function showMore(): void
    {
        $this->limit += self::PAGE;
    }

    public function sort(string $key): void
    {
        $this->sortDir = $this->sortKey === $key ? -$this->sortDir : 1;
        $this->sortKey = $key;
    }

    #[Computed]
    public function everyone(): Collection
    {
        return app(UserDirectory::class)->rows();
    }

    /** The users after every filter, sorted. */
    #[Computed]
    public function users(): Collection
    {
        $q = mb_strtolower(trim($this->search));
        $keys = $this->statusKeys();

        $rows = $this->everyone->filter(function (array $r) use ($q, $keys) {
            $a = $r['account'];
            /** @var User $u */
            $u = $r['user'];

            if ($this->domain !== 'all' && ($a['source'] ?? null) !== $this->domain) {
                return false;
            }
            if ($this->accountId !== 'all' && (string) (data_get($a, 'account.id', '')) !== $this->accountId) {
                return false;
            }
            if ($this->role !== 'all' && $r['role'] !== $this->role) {
                return false;
            }
            if ($this->login !== 'all' && ($this->login === 'active') !== (bool) $u->is_active) {
                return false;
            }
            if ($this->lms === 'on' && ! $r['lmsOn']) {
                return false;
            }
            if ($this->lms === 'off' && $r['lmsOn']) {
                return false;
            }
            if (LmsRole::tryFrom($this->lms) && $r['lmsRole'] !== LmsRole::from($this->lms)) {
                return false;
            }
            if ($q !== '' && ! str_contains(mb_strtolower($u->name.' '.$u->email.' '.(data_get($a, 'account')?->displayName() ?? '').' '.(data_get($a, 'account')?->pid ?? '').' '.(data_get($a, 'account')?->displayPid() ?? '')), $q)) {
                return false;
            }
            if ($keys) {
                return $a && array_filter($keys, fn ($k) => $k === 'overdue' ? $r['due'] : $a['intake'] === self::BY_KEY[$k]);
            }

            return true;
        });

        return $this->sorted($rows);
    }

    private function sorted(Collection $rows): Collection
    {
        $get = match ($this->sortKey) {
            'dom' => fn ($r) => data_get($r, 'account.account')?->domainLabel() ?? '',
            'acct' => fn ($r) => mb_strtolower(data_get($r, 'account.account')?->displayName() ?? ''),
            'code' => fn ($r) => data_get($r, 'account.account')?->displayPid() ?? '',
            'role' => fn ($r) => $r['role'],
            'stage' => fn ($r) => $r['account'] ? $this->rank($r['account']) : -1,
            'last' => fn ($r) => $r['lastEmail'] ? now()->diffInDays($r['lastEmail']) : 9999,
            'active' => fn ($r) => $r['user']->is_active ? 0 : 1,
            default => fn ($r) => mb_strtolower($r['user']->name),
        };

        return $rows->sort(fn ($a, $b) => (($get($a) <=> $get($b)) * $this->sortDir) ?: strcasecmp($a['user']->name, $b['user']->name))->values();
    }

    private function rank(array $a): int
    {
        return match ($a['intake']) {
            AccountIntakeStatus::Incomplete => 1 + (int) $a['step'],
            AccountIntakeStatus::SentBack => 4,
            AccountIntakeStatus::ReviewPending => 5,
            default => 6,
        };
    }

    public function open(int $id): void
    {
        $this->openId = $id;
    }

    public function viewClient(int $id): void
    {
        $this->viewId = $id;
    }

    public function closeClientView(): void
    {
        $this->viewId = null;
    }

    public function closeDrawer(): void
    {
        $this->openId = null;
    }

    private function drawerUser(): User
    {
        return User::findOrFail($this->openId);
    }

    private function changed(string $message): void
    {
        unset($this->everyone, $this->users);
        $this->dispatch('toast', message: $message, type: 'success');
    }

    public function drawerRole(string $role, AccountUsers $service): void
    {
        $user = $this->drawerUser();
        if ($user->isAdmin() || ! in_array($role, ['admin', 'client'], true)) {
            return;
        }
        $service->setRole($user, $role === 'admin', auth()->user());
        $this->changed("{$user->name} is now ".($role === 'admin' ? 'admin' : 'client').'.');
    }

    public function drawerType(string $type): void
    {
        $user = $this->drawerUser();
        if (! array_key_exists($type, User::USER_TYPES) || ($user->user_type ?? 'actual') === $type) {
            return;
        }
        $user->update(['user_type' => $type]);
        ActivityLog::record('account.user_type_changed', 'User type changed to '.User::USER_TYPES[$type].' by the Empower team', user: $user, subject: $user);
        $this->changed("{$user->name} is now a ".strtolower(User::USER_TYPES[$type]).'.');
    }

    public function drawerActive(AccountUsers $service): void
    {
        $user = $this->drawerUser();
        if ($user->id === auth()->id()) {
            $this->dispatch('toast', message: "You can't turn off your own login.", type: 'error');

            return;
        }
        $service->setActive($user, ! $user->is_active, auth()->user());
        $this->changed("Login turned ".($user->fresh()->is_active ? 'on' : 'off')." for {$user->name}.");
    }

    public function drawerLms(LmsAccessControl $control): void
    {
        $user = $this->drawerUser();
        $control->set($user, $user->lms_blocked_at !== null, auth()->user());
        $this->changed('LMS access turned '.($user->fresh()->lms_blocked_at === null ? 'on' : 'off')." for {$user->name}.");
    }

    public function drawerLmsRole(int $membershipId, string $role, LmsOnboarding $onboarding): void
    {
        $membership = $this->drawerUser()->lmsMemberships()->findOrFail($membershipId);
        $new = LmsRole::tryFrom($role);

        if (! $new || $new === $membership->role) {
            return;
        }

        try {
            $onboarding->changeRoleAndAccess($membership, $new, $membership->manager_type, auth()->user());
        } catch (Throwable $e) {
            report($e);
            $this->dispatch('toast', message: "The Empower LMS didn't accept the change, so nothing was changed. Please try again.", type: 'error');

            return;
        }

        $this->changed("LMS role updated: {$new->label()}.");
    }

    /** Admin testing tool: charges a trial order's stored card now, like the client's "Proceed with Payment". */
    public function endTrial(int $orderId): void
    {
        $order = Order::where('payment_status', PaymentStatus::Trialing)->where('user_id', $this->openId)->findOrFail($orderId);
        $result = app(TrialBillingService::class)->convertTrialToPaid($order);

        if ($result->success) {
            $this->changed('Trial converted to paid.');
        } else {
            $this->dispatch('toast', message: $result->declineMessage ?? 'The trial charge failed.', type: 'error');
        }
    }
    public function toggleAll(): void
    {
        $ids = $this->users->map(fn ($r) => (string) $r['user']->id)->all();
        $this->sel = count(array_intersect($ids, $this->sel)) === count($ids) ? [] : $ids;
    }

    public function clearSelection(): void
    {
        $this->sel = [];
    }

    /** @return Collection<int, array<string, mixed>> the ticked rows that are still shown */
    private function selected(): Collection
    {
        return $this->users->filter(fn ($r) => in_array((string) $r['user']->id, $this->sel, true))->values();
    }

    public function bulkRole(string $role, AccountUsers $service): void
    {
        $rows = $this->selected()->filter(fn ($r) => $r['role'] !== 'staff');
        $rows->each(fn ($r) => $service->setRole($r['user'], $role === 'admin', auth()->user()));

        $this->finishBulk($rows->count().' '.($rows->count() === 1 ? 'user is' : 'users are').' now '.($role === 'admin' ? 'admin' : 'client').'.');
    }

    public function bulkActive(bool $active, AccountUsers $service): void
    {
        $rows = $this->selected()->filter(fn ($r) => $r['role'] !== 'staff' && ($active || $r['user']->id !== auth()->id()));
        $rows->each(fn ($r) => $service->setActive($r['user'], $active, auth()->user()));

        $this->finishBulk($rows->count().' '.($rows->count() === 1 ? 'login' : 'logins').' turned '.($active ? 'on' : 'off').'.');
    }

    public function bulkRemind(IntakeReminderSender $sender): void
    {
        $sent = $sender->sendToUsers($this->selected()->filter(fn ($r) => $r['canRemind'])->pluck('user'));

        $this->finishBulk($sent ? "Reminder sent to {$sent} ".($sent === 1 ? 'person' : 'people').'.' : 'No one selected can be reminded right now.', $sent ? 'success' : 'error');
    }

    private function finishBulk(string $message, string $type = 'success'): void
    {
        $this->sel = [];
        unset($this->everyone, $this->users);
        $this->dispatch('toast', message: $message, type: $type);
    }

    /** A user who can't be deleted because of compliance records gets a popup; any other refusal a toast. */
    private function warnOrToast(ValidationException $e): void
    {
        isset($e->errors()['protected'])
            ? $this->dispatch('notice-popup', title: "This user can't be deleted", message: $e->errors()['delete'][0])
            : $this->dispatch('toast', message: $e->errors()['delete'][0], type: 'error');
    }

    public function deleteUser(int $id, UserRemoval $removal): void
    {
        try {
            $label = $removal->delete(User::findOrFail($id), auth()->user());
        } catch (ValidationException $e) {
            $this->warnOrToast($e);

            return;
        }

        $this->sel = array_values(array_diff($this->sel, [(string) $id]));
        $this->openId = null;
        unset($this->everyone, $this->users);
        $this->dispatch('toast', message: "{$label} deleted.", type: 'success');
    }

    public function export()
    {
        $rows = $this->users->map(function (array $r) {
            /** @var User $u */
            $u = $r['user'];
            $a = $r['account'];

            return [
                $u->name, $u->email, ['staff' => 'Staff admin', 'admin' => 'Admin', 'client' => 'Client'][$r['role']],
                $r['lmsOn'] ? 'Yes' : 'No', $r['lmsRole']?->label(),
                data_get($a, 'account')?->displayPid(), data_get($a, 'account')?->displayName(), $a['plan'] ?? null, $a['providers'] ?? null, data_get($a, 'account')?->domainLabel(),
                ($a['intake'] ?? null)?->label(), $u->is_active ? 'Active' : 'Inactive',
            ];
        });

        return Excel::download(new \App\Exports\RowsExport(
            ['Name', 'Email', 'Role', 'LMS access', 'LMS role', 'Practice code', 'Practice', 'Plan', 'Billable providers', 'Domain', 'Practice intake status', 'Status'], $rows,
        ), 'users-'.now()->format('Y-m-d').'.xlsx');
    }
};
?>

@php
    $U = $this->users;
    $shown = $U->take($this->limit);
    $all = $this->everyone;
    $accounts = $all->pluck('account')->filter()->unique(fn ($a) => $a['account']->id)->sortBy(fn ($a) => mb_strtolower($a['account']->displayName()))->values();
    $plans = $this::PLANS;
    $keys = $this->statusKeys();
    $plural = fn ($n, $w) => $n.' '.$w.($n === 1 ? '' : 's');
    $showDom = $group !== 'domain';
    $showPractice = $group !== 'account';
    $ncol = 8 + (int) $showDom + (int) $showPractice;
    $sortable = function (string $key, string $label, string $cls = '') {
        $on = $this->sortKey === $key;

        return '<th class="sortable '.$cls.'" wire:click="sort(\''.$key.'\')" aria-sort="'.($on ? ($this->sortDir > 0 ? 'ascending' : 'descending') : 'none').'">'.$label.'<span class="sa" aria-hidden="true">'.($on ? ($this->sortDir > 0 ? '↑' : '↓') : '').'</span></th>';
    };
    $statusLabel = fn ($k) => $this::STATUSES[$k] ?? 'Incomplete';
    $menu = array_keys($this::STATUSES);
    $btnLabel = 'Practice Intake Status: '.(! $keys ? 'All' : (count($keys) === 1 ? $statusLabel($keys[0]) : count($keys).' selected'));
    $badge = fn (AccountIntakeStatus $i) => match ($i) {
        AccountIntakeStatus::Incomplete => ['b-warn', 'Incomplete'],
        AccountIntakeStatus::ReviewPending => ['b-pri', 'Review pending'], AccountIntakeStatus::SentBack => ['b-warn', 'Sent back'],
        AccountIntakeStatus::Rejected => ['b-bad', 'Rejected'], AccountIntakeStatus::Approved => ['b-ok', 'Approved'],
    };
    $planChip = fn (?string $p) => $p ? '<span class="pchips"><span class="bdg b-pri" title="'.e($p).'"><i class="pdot" style="background:'.($plans[$p] ?? 'var(--pri)').';width:8px;height:8px"></i>'.e(str_replace(' Compliance', '', $p)).'</span></span>' : '';
    $selected = $this->users->filter(fn ($r) => in_array((string) $r['user']->id, $sel, true));
    $eligible = $selected->where('canRemind', true)->count();
    $admins = $all->where('role', '!=', 'client')->count();
    $everyAdmin = $all->filter(fn ($r) => $r['role'] === 'admin')->count();
    $rel = fn ($d) => $d->isToday() ? 'Today' : ($d->isYesterday() ? 'Yesterday' : (int) $d->diffInDays(now()).' days ago');
    $groups = match ($group) {
        'account' => $shown->groupBy(fn ($r) => $r['account']['account']->id ?? 0)->sortBy(fn ($rows, $id) => $id ? mb_strtolower($rows->first()['account']['account']->displayName()) : "\u{10FFFF}"),
        'domain' => $shown->groupBy(fn ($r) => $r['account']['source'] ?? '')->sortKeys(),
        default => collect(['all' => $shown]),
    };
@endphp

<div class="au" x-data="{ full: false, del: null }" x-on:keydown.escape.window="full = false; del = null; $wire.closeDrawer()" x-bind:class="full && 'au-full'">
<div class="pg">
    <div class="pghead">
        <div>
            <nav class="crumbs" aria-label="Breadcrumb"><span>Accounts &amp; Users</span><span aria-hidden="true">/</span><span>Users</span></nav>
            <h1>Users</h1>
        </div>
        <div class="pgact">
            <div class="seg" role="radiogroup" aria-label="Domain">
                @foreach (['all' => 'All domains', 'talkehr' => 'talkEHR', 'cch' => 'CareCloud', 'marketplace' => 'Marketplace'] as $id => $label)
                    <button type="button" role="radio" aria-checked="{{ $domain === $id ? 'true' : 'false' }}" wire:click="$set('domain', '{{ $id }}')">{{ $label }}<span class="n">{{ $id === 'all' ? $accounts->count() : $accounts->where('source', $id)->count() }}</span></button>
                @endforeach
            </div>
            <button type="button" class="btn xl" data-tour="export" wire:click="export"><x-au.icon name="download" />Export to Excel</button>
            <button type="button" class="btn pri" data-tour="new" wire:click="openNew"><x-au.icon name="plus" />New user</button>
        </div>
    </div>

    <div class="fbar">
        <div class="search">
            <x-au.icon name="search" />
            <input class="inp" data-tour="search" type="search" placeholder="Search name, email, account or practice code" wire:model.live.debounce.300ms="search" aria-label="Search users" autocomplete="off">
        </div>
        <select class="sel" aria-label="Account" wire:model.live="accountId">
            <option value="all">All accounts</option>
            @foreach ($accounts as $a)<option value="{{ $a['account']->id }}">{{ $a['account']->displayName() }}</option>@endforeach
        </select>
        <select class="sel" data-tour="filter" aria-label="Role" wire:model.live="role">
            <option value="all">Any role</option><option value="admin">Admin</option><option value="client">Client</option><option value="staff">Staff admin</option>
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
        <select class="sel" aria-label="LMS access" wire:model.live="lms">
            <option value="all">Any LMS access</option><option value="on">LMS enabled</option><option value="off">LMS disabled</option>
            @foreach (LmsRole::cases() as $r)<option value="{{ $r->value }}">LMS role: {{ $r->label() }}</option>@endforeach
        </select>
        <select class="sel" aria-label="Login" wire:model.live="login">
            <option value="all">Any login</option><option value="active">Active</option><option value="inactive">Inactive</option>
        </select>
        <span class="sp"></span>
        <span class="flab" id="ug-l">Group by</span>
        <div class="seg" role="radiogroup" aria-labelledby="ug-l">
            @foreach (['account' => 'Account', 'domain' => 'Domain', 'none' => 'None'] as $k => $l)
                <button type="button" role="radio" aria-checked="{{ $group === $k ? 'true' : 'false' }}" wire:click="$set('group', '{{ $k }}')">{{ $l }}</button>
            @endforeach
        </div>
        <button type="button" class="btn sm xbtn" x-on:click="full = ! full" x-bind:aria-pressed="full" x-bind:title="full ? 'Exit full screen (Esc)' : 'Show the table on the whole screen'">
            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path x-show="! full" d="M2 6V2h4M14 6V2h-4M2 10v4h4M14 10v4h-4"/><path x-show="full" x-cloak d="M6 2v4H2M10 2v4h4M6 14v-4H2M10 14v-4h4"/></svg>
            <span x-text="full ? 'Exit full screen' : 'Full screen'"></span>
        </button>
    </div>

    <section class="card tcard">
        <div class="tbar {{ $sel ? 'on' : '' }}" role="region" aria-label="Bulk actions" @if (! $sel) hidden @endif>
            @if ($sel)
                <b>{{ count($sel) }} selected</b>
                <button type="button" class="btn sm pri" wire:click="bulkRemind" @disabled(! $eligible)><x-au.icon name="send" />Send reminder ({{ $eligible }})</button>
                <button type="button" class="btn sm" wire:click="bulkRole('admin')">Make admin</button>
                <button type="button" class="btn sm" wire:click="bulkRole('client')">Make client user</button>
                <button type="button" class="btn sm" wire:click="bulkActive(false)" wire:confirm="Turn off sign-in for the selected users?">Deactivate</button>
                <button type="button" class="btn sm" wire:click="bulkActive(true)">Activate</button>
                <button type="button" class="btn sm ghost" wire:click="clearSelection">Clear</button>
            @endif
        </div>

        @if ($U->isEmpty())
            <p class="empty">No users match these filters.</p>
        @else
            <div class="tscroll au-tscroll"><table class="dt stack" data-tour="table">
                <thead><tr>
                    <th class="ck"><input type="checkbox" aria-label="Select all shown users" wire:click="toggleAll" @checked(count($sel) && $U->count() === $selected->count())></th>
                    {!! $sortable('name', 'User') !!}@if ($showDom){!! $sortable('dom', 'Domain', 'hm') !!}@endif {!! $sortable('code', 'Practice code') !!}@if ($showPractice){!! $sortable('acct', 'Practice &amp; plan') !!}@endif{!! $sortable('role', 'Role / LMS') !!}{!! $sortable('stage', 'Practice Intake Status') !!}{!! $sortable('last', 'Last email', 'hm') !!}{!! $sortable('active', 'Status') !!}<th class="num"><span class="vh">Actions</span></th>
                </tr></thead>
                <tbody>
                @foreach ($groups as $gk => $rows)
                    @if ($group === 'account')
                        @php $first = $rows->first()['account']; $acct = $first['account'] ?? null; @endphp
                        <tr class="grp"><td colspan="{{ $ncol }}">
                            @if ($acct)
                                <span class="grpl"><b>{{ $acct->displayName() }}</b>{!! $planChip($first['plan']) !!}@php [$gc, $gl] = $badge($first['intake']); @endphp<span class="bdg {{ $gc }}">{{ $gl }}</span><span>{{ $acct->domainLabel() }}, {{ $plural($first['providers'], 'billable provider') }}, {{ $plural($first['users'], 'user') }}</span></span>
                            @else
                                <b>No account</b> {{ $plural($rows->count(), 'user') }}
                            @endif
                        </td></tr>
                    @elseif ($group === 'domain')
                        <tr class="grp"><td colspan="{{ $ncol }}"><b>{{ \App\Models\Account::DOMAINS[$gk] ?? 'No account' }}</b> {{ $plural($rows->count(), 'user') }} shown</td></tr>
                    @endif
                    @foreach ($rows as $r)
                        @php
                            /** @var \App\Models\User $u */
                            $u = $r['user']; $a = $r['account']; $acct = $a['account'] ?? null;
                            $ticked = in_array((string) $u->id, $sel, true);
                        @endphp
                        <tr class="row ckr {{ $ticked ? 'sel' : '' }}" tabindex="0" wire:key="user-{{ $u->id }}"
                            x-on:click="if (! $event.target.closest('button, input, a, label')) $wire.open({{ $u->id }})" x-on:keydown.enter.self="$wire.open({{ $u->id }})">
                            <td class="ck"><input type="checkbox" value="{{ $u->id }}" wire:model.live="sel" aria-label="Select {{ $u->name }}"></td>
                            <td class="w220"><div class="cell2"><b>{{ $u->name }}@if ($u->user_type === 'dummy') <span class="bdg b-neu">Dummy</span>@endif @if ($u->id === auth()->id())<span class="m" style="font-weight:400">(you)</span>@endif</b><small>{{ $u->email }}</small></div></td>
                            @if ($showDom)<td class="hm">@if ($acct)<span class="bdg b-neu">{{ $acct->domainLabel() }}</span>@else<span class="m">—</span>@endif</td>@endif
                            <td class="nw">@if ($acct){{ $acct->displayPid() }}@else<span class="m">—</span>@endif</td>
                            @if ($showPractice)<td class="w180">@if ($acct)<div class="cell2"><a class="lk" href="{{ route('admin.accounts.show', $acct) }}" style="font-weight:500">{{ $acct->displayName() }}</a></div>{!! $planChip($a['plan']) !!}@else<span class="m">—</span>@endif</td>@endif
                            <td class="nw"><div class="cell2"><b style="font-weight:500">{{ ['staff' => 'Staff admin', 'admin' => 'Admin', 'client' => 'Client'][$r['role']] }}</b><small>LMS: {{ $r['lmsText'] }}</small></div></td>
                            <td>@if ($a)@php [$bc, $bl] = $badge($a['intake']); @endphp<span class="bdg {{ $bc }}">{{ $bl }}</span>@else<span class="m">—</span>@endif</td>
                            <td class="hm">
                                @if (! $a || $a['intake']->isDone())<span class="m">Not needed</span>
                                @else<div class="pst"><div class="cell2"><b style="font-weight:600">{{ $r['lastEmail'] ? $rel($r['lastEmail']) : 'Never' }}</b><small>{{ $plural($r['sent'], 'reminder') }} sent</small></div>@if ($r['due'])<span class="bdg b-bad"><x-au.icon name="alert" />Reminder due</span>@endif</div>@endif
                            </td>
                            <td><span class="bdg up {{ $u->is_active ? 'b-ok' : 'b-bad' }}">{{ $u->is_active ? 'Active' : 'Inactive' }}</span></td>
                            <td class="num nw"><span class="racts">
                                <button type="button" class="ia" wire:click="viewClient({{ $u->id }})" aria-label="View {{ $u->name }} as the client sees it" title="Client view"><x-au.icon name="eye" /></button>
                                <a class="ia" href="{{ route('admin.users.edit', $u) }}" wire:navigate aria-label="Edit {{ $u->name }}" title="Edit user"><x-au.icon name="edit" /></a>
                                @if ($u->id !== auth()->id())<button type="button" class="ia del" aria-label="Delete {{ $u->name }}" title="Delete user" x-on:click="del = { id: {{ $u->id }}, label: @js($u->name.' ('.$u->email.')') }"><x-au.icon name="trash" /></button>@endif
                            </span></td>
                        </tr>
                    @endforeach
                @endforeach
                </tbody>
            </table></div>
        @endif
        <div class="tfoot"><span>Showing {{ $shown->count() }} of {{ $U->count() }} matching ({{ $plural($all->count(), 'user') }} in total: {{ $plural($everyAdmin, 'admin') }} and {{ $plural($all->count() - $everyAdmin, 'client user') }})</span>@if ($U->count() > $shown->count())<button type="button" class="btn sm" wire:click="showMore">Show {{ min($this::PAGE, $U->count() - $shown->count()) }} more</button>@endif<span>Tick users for bulk actions. Click a row to open the user.</span></div>
    </section>
</div>

@if ($openId && ($dr = $all->firstWhere(fn ($r) => $r['user']->id === $openId)))
    @php
        $du = $dr['user']; $da = $dr['account']; $dacct = $da['account'] ?? null; $ext = $dacct && $dacct->isPartner() ? $dacct->domainLabel() : null;
        $v = fn ($x) => filled($x) ? e($x) : '<span class="m">—</span>';
        $dl = fn (array $rows) => '<dl class="dl ddl">'.collect($rows)->map(fn ($r) => '<dt>'.$r[0].'</dt><dd>'.$r[1].'</dd>')->implode('').'</dl>';
        $signins = $du->lmsSignins()->limit(5)->get();
        $lastLms = $du->lmsSignins()->where('successful', true)->first();
        $trial = Order::where('user_id', $du->id)->where('payment_status', PaymentStatus::Trialing)->latest()->first();
    @endphp
    <div class="scrim" wire:click="closeDrawer"></div>
    <aside class="drawer" role="dialog" aria-modal="true" aria-labelledby="dr-t">
        <div class="dr-h"><div><h2 id="dr-t">{{ $du->name }} <span class="bdg up {{ $du->is_active ? 'b-ok' : 'b-bad' }}">{{ $du->is_active ? 'Active' : 'Inactive' }}</span></h2><p>{{ $du->email }}</p></div>
            <a class="btn sm" href="{{ route('admin.users.edit', $du) }}" wire:navigate style="margin-left:auto"><x-au.icon name="edit" />Edit</a>
            <button type="button" class="x" wire:click="closeDrawer" aria-label="Close"><x-au.icon name="x" /></button></div>
        <div class="chips">@if ($dacct)<span class="bdg b-neu">{{ $dacct->domainLabel() }}</span>@endif<span class="bdg b-neu">{{ ['staff' => 'Staff admin', 'admin' => 'Admin', 'client' => 'Client'][$dr['role']] }}</span>@if (($du->user_type ?? 'actual') === 'dummy')<span class="bdg b-neu">Dummy user</span>@endif @if ($ext)<span class="bdg b-pri">Synced from {{ $ext }}</span>@endif</div>
        <section class="dr-s"><h3>Personal details</h3>{!! $dl([['First name', $v($du->first_name)], ['Middle name', $v($du->middle_name)], ['Last name', $v($du->last_name)], ['Title', $v($du->title)]]) !!}</section>
        <section class="dr-s"><h3>Professional details</h3>{!! $dl([['NPI', $v($du->npi)]]) !!}</section>
        <section class="dr-s"><h3>Contact</h3>{!! $dl([['Email', $v($du->email)], ['Phone', $v($du->phone)]]) !!}</section>
        @if ($dacct)
            <section class="dr-s"><h3>Practice profile</h3>{!! $dl([['Practice name', '<a class="lnk" href="'.route('admin.accounts.show', $dacct).'" style="font-size:13px">'.e($dacct->displayName()).'</a>'], ['Address', $v($du->practice?->address)]]) !!}
                @if ($da['plan'])<div style="margin-top:8px">{!! $planChip($da['plan']) !!}</div>@endif</section>
        @endif
        <section class="dr-s"><h3>Marketplace access</h3>
            <div class="frow"><label for="dr-role">Role</label><select id="dr-role" class="sel" wire:change="drawerRole($event.target.value)" @disabled($dr['role'] === 'staff')>@if ($dr['role'] === 'staff')<option selected>Staff admin</option>@else<option value="admin" @selected($dr['role'] === 'admin')>Admin</option><option value="client" @selected($dr['role'] === 'client')>Client</option>@endif</select></div>
            <div class="frow"><label for="dr-type">User type</label><select id="dr-type" class="sel" wire:change="drawerType($event.target.value)">@foreach (User::USER_TYPES as $k => $l)<option value="{{ $k }}" @selected(($du->user_type ?? 'actual') === $k)>{{ $l }}</option>@endforeach</select></div>
            <div class="frow"><span id="dr-login-l">Active (can log in)</span><button type="button" role="switch" class="sw" aria-checked="{{ $du->is_active ? 'true' : 'false' }}" aria-labelledby="dr-login-l" wire:click="drawerActive" @disabled($du->id === auth()->id())><i></i></button></div>
            <div class="frow"><span>Last sign-in</span><span class="m" style="font-size:13px">{{ $du->last_login_at ? $du->last_login_at->format('M j, Y g:i A') : 'Never recorded' }}</span></div>
        </section>
        <section class="dr-s"><h3>LMS access</h3>
            <div class="frow"><span id="dr-lmson-l">LMS access enabled</span><button type="button" role="switch" class="sw" aria-checked="{{ $du->lms_blocked_at === null ? 'true' : 'false' }}" aria-labelledby="dr-lmson-l" wire:click="drawerLms"><i></i></button></div>
            @forelse ($du->lmsMemberships as $m)
                <div class="frow"><label for="dr-lms-{{ $m->id }}">LMS role{{ $du->lmsMemberships->count() > 1 ? ', '.$m->lmsPractice?->name : '' }}</label><select id="dr-lms-{{ $m->id }}" class="sel" wire:change="drawerLmsRole({{ $m->id }}, $event.target.value)">@foreach (LmsRole::cases() as $r)<option value="{{ $r->value }}" @selected($m->role === $r)>{{ $r->label() }}</option>@endforeach</select></div>
            @empty
                <div class="frow"><span>LMS role</span><span class="m" style="font-size:13px">Not set up yet</span></div>
            @endforelse
            {!! $dl([['Sign-in', 'Single sign-on from the Marketplace'], ['Username', e($du->lmsUsername())], ['Password', 'Same as the Marketplace password'], ['Last LMS sign-in', $lastLms ? $lastLms->occurred_at->format('M j, Y') : 'Never']]) !!}
            @if ($signins->isNotEmpty())
                <ol class="hist">@foreach ($signins as $s)<li><span>@if ($s->successful)<span class="bdg b-ok">Signed in</span>@else<span class="bdg b-bad">Blocked</span>@endif</span><span>{{ $s->occurred_at->format('M j, Y, g:i A') }}</span></li>@endforeach</ol>
                <p class="m" style="font-size:12px;margin-top:4px">Latest LMS sign-ins. The full log is on <a href="{{ route('admin.users.edit', $du) }}" wire:navigate>Edit user</a>.</p>
            @endif
        </section>
        <div class="dr-act">
            <a class="btn sm pri" href="{{ route('admin.users.edit', $du) }}" wire:navigate><x-au.icon name="edit" />Edit user settings</a>
            @if ($trial)<button type="button" class="btn sm" wire:click="endTrial({{ $trial->id }})" wire:confirm="Charge the card on file now and end the trial? This uses the live payment gateway.">End trial</button>@endif
            @if ($du->id !== auth()->id())<button type="button" class="btn sm redt" x-on:click="del = { id: {{ $du->id }}, label: @js($du->name.' ('.$du->email.')') }">Remove user</button>@endif
        </div>
    </aside>
@endif
@if ($viewId && ($vr = $all->firstWhere(fn ($r) => $r['user']->id === $viewId)))
    @php $vu = $vr['user']; @endphp
    <div class="scrim" wire:click="closeClientView"></div>
    <div class="modal cv-modal" role="dialog" aria-modal="true" aria-labelledby="cv-t" x-data x-on:keydown.escape.window="$wire.closeClientView()">
        <div class="mb" style="position:relative">
            <button type="button" class="x" wire:click="closeClientView" aria-label="Close" style="position:absolute;top:14px;right:14px"><x-au.icon name="x" /></button>
            <h2 id="cv-t" style="padding-right:36px">{{ $vu->name }}, as the client sees My Account</h2>
            <p class="hint">A read-only view of the My Profile and Practice Information sections. Nothing here can be changed.</p>
            @if ($vu->isAdmin() || ! $vu->practice)
                <p class="hint">{{ $vu->isAdmin() ? 'This is an admin user, so there is no client account to show.' : 'This user has no practice yet, so My Account has nothing to show.' }}</p>
            @endif
        </div>
        @unless ($vu->isAdmin() || ! $vu->practice)
            <div class="cv-acct">
                <div class="space-y-5">
                    @include('account._profile', ['user' => $vu, 'compact' => true])
                    @include('account._practice', ['user' => $vu, 'compact' => true])
                </div>
            </div>
        @endunless
        <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeClientView">Close</button>@if (! $vu->isAdmin())<a class="btn pri" href="{{ route('admin.users.edit', $vu) }}" wire:navigate><x-au.icon name="edit" />Edit user</a>@endif</div>
    </div>
@endif
@if ($newOpen)
    <div class="scrim" wire:click="closeNew"></div>
    <form class="modal" role="dialog" aria-modal="true" aria-labelledby="nu-t" wire:submit="saveNew" novalidate x-data x-on:keydown.escape.window="$wire.closeNew()">
        <div class="mb"><h2 id="nu-t">New user</h2>
            <div class="f2"><div class="fg"><label for="nu-name">Full name</label><input id="nu-name" class="inp" autocomplete="off" wire:model="nName">@error('nName')<p class="err">{{ $message }}</p>@enderror</div>
                <div class="fg"><label for="nu-email">Email</label><input id="nu-email" class="inp" type="email" autocomplete="off" wire:model="nEmail">@error('nEmail')<p class="err">{{ $message }}</p>@enderror</div></div>
            <div class="f2"><div class="fg"><label for="nu-dom">Domain</label><select id="nu-dom" class="sel" wire:model.live="nDomain">@foreach (\App\Models\Account::DOMAINS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></div>
                <div class="fg"><label for="nu-acct">Account</label><select id="nu-acct" class="sel" wire:model="nAccount"><option value="">Pick an account</option>@foreach ($accounts->filter(fn ($x) => $x['source'] === $nDomain) as $x)<option value="{{ $x['account']->id }}">{{ $x['account']->displayName() }}</option>@endforeach</select>@error('nAccount')<p class="err">{{ $message }}</p>@enderror</div></div>
            <div class="f2"><div class="fg"><span class="lbl" id="nu-role-l">Role</span><div class="rads" role="radiogroup" aria-labelledby="nu-role-l"><label><input type="radio" value="client" wire:model="nRole"><span>Client user</span></label><label><input type="radio" value="admin" wire:model="nRole"><span>Admin</span></label></div></div>
                <div class="fg"><span class="lbl" id="nu-type-l">User type</span><div class="rads" role="radiogroup" aria-labelledby="nu-type-l"><label><input type="radio" value="actual" wire:model="nType"><span>Actual</span></label><label><input type="radio" value="dummy" wire:model="nType"><span>Dummy</span></label></div></div></div>
            <p class="hint">The user joins the account's practice intake where it stands, and gets an invitation email with a temporary password. To create a staff admin, use <a href="{{ route('admin.users.create') }}" wire:navigate>the full user form</a>.</p>
        </div>
        <div class="mf"><span class="grow"></span><button type="button" class="btn" wire:click="closeNew">Cancel</button><button type="submit" class="btn pri">Add user</button></div>
    </form>
@endif
<template x-if="del">
    <div>
        <div class="scrim" x-on:click="del = null"></div>
        <div class="modal" role="dialog" aria-modal="true" aria-labelledby="du-t">
            <div class="mb"><h2 id="du-t">Delete <span x-text="del.label"></span>?</h2><p class="hint">This removes the user, their practice details and their orders' files. It cannot be undone.</p></div>
            <div class="mf"><span class="grow"></span><button type="button" class="btn" x-on:click="del = null">Cancel</button><button type="button" class="btn dfill" x-on:click="$wire.deleteUser(del.id).then(() => { del = null; $wire.closeDrawer() })">Delete user</button></div>
        </div>
    </div>
</template>
</div>
