<?php

use App\Enums\LmsRole;
use App\Enums\UserRole;
use App\Exports\RowsExport;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Models\User;
use App\Jobs\SyncLmsAccess;
use App\Services\LmsAccessControl;
use App\Services\LmsOnboarding;
use App\Services\UserRemoval;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Accounts & Users > Users > Edit user: personal details, contact, Marketplace access, Empower LMS
 * access and sign-in log, and the practice profile the user shares with their account.
 */
new class extends Component
{
    #[Locked]
    public int $userId;

    public string $first = '';

    public string $middle = '';

    public string $last = '';

    public string $title = '';

    public string $npi = '';

    public string $email = '';

    public string $phone = '';

    /** client, admin (practice admin) or staff (Empower admin). */
    public string $role = 'client';

    public string $userType = 'actual';

    public bool $active = true;

    public string $password = '';

    public bool $lmsOn = true;

    /** @var array<int, string> membership id => LmsRole value */
    public array $lmsRoles = [];

    /** @var array<int, string> membership id => manager type (0, 4, 1) */
    public array $lmsAccess = [];

    public string $practiceName = '';

    public string $address = '';

    public function mount(User $user): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $this->userId = $user->id;
        $this->fill([
            'first' => (string) $user->first_name, 'middle' => (string) $user->middle_name, 'last' => (string) $user->last_name,
            'title' => (string) $user->title, 'npi' => (string) $user->npi, 'email' => $user->email, 'phone' => (string) $user->phone,
            'role' => $user->isAdmin() ? 'staff' : ($user->is_practice_admin ? 'admin' : 'client'),
            'userType' => $user->user_type ?? 'actual', 'active' => (bool) $user->is_active, 'lmsOn' => $user->lms_blocked_at === null,
        ]);

        foreach ($user->lmsMemberships as $m) {
            $this->lmsRoles[$m->id] = $m->role->value;
            $this->lmsAccess[$m->id] = (string) $m->manager_type;
        }

        $this->practiceName = $this->account?->displayName() ?? (string) $user->practice?->name;
        $this->address = (string) $user->practice?->address;
    }

    #[Computed]
    public function user(): User
    {
        return User::with(['practice', 'lmsMemberships.lmsPractice'])->findOrFail($this->userId);
    }

    #[Computed]
    public function account(): ?Account
    {
        return $this->user->account;
    }

    #[Computed]
    public function others(): int
    {
        return $this->account ? max(0, $this->account->users()->count() - 1) : 0;
    }

    #[Computed]
    public function signins(): Collection
    {
        return $this->user->lmsSignins()->limit(200)->get();
    }

    public function isSelf(): bool
    {
        return $this->userId === auth()->id();
    }

    private function refresh(): void
    {
        unset($this->user, $this->account, $this->others, $this->signins);
    }

    public function save(): void
    {
        $this->validate([
            'first' => 'required|string|max:100', 'last' => 'required|string|max:100', 'middle' => 'nullable|string|max:100', 'title' => 'nullable|string|max:60',
            'npi' => ['nullable', 'regex:/^\d{10}$/'],
            'email' => 'required|email:rfc,filter|max:255|unique:users,email,'.$this->userId,
            'phone' => ['nullable', 'regex:/^[\d\s()+.\-]{7,20}$/'],
            'role' => 'required|in:client,admin,staff', 'userType' => 'required|in:'.implode(',', array_keys(User::USER_TYPES)),
            'password' => ['nullable', 'string', Password::min(12)->mixedCase()->numbers()->symbols()],
        ], [
            'first.required' => 'Enter a first name.', 'last.required' => 'Enter a last name.', 'npi.regex' => 'An NPI has 10 digits.',
            'phone.regex' => 'Enter a valid phone number.', 'email.unique' => 'Another user already has this email.',
        ]);

        if ($this->isSelf() && ($this->role !== 'staff' || ! $this->active)) {
            $this->addError('role', "You can't change your own role or turn off your own login.");

            return;
        }

        $user = $this->user;
        $before = [$user->role->value, (bool) $user->is_practice_admin, $user->user_type ?? 'actual'];

        $data = [
            'first_name' => trim($this->first), 'last_name' => trim($this->last), 'middle_name' => trim($this->middle) ?: null, 'title' => trim($this->title) ?: null,
            'npi' => $this->npi ?: null, 'email' => $this->email, 'phone' => trim($this->phone) ?: null,
            'role' => $this->role === 'staff' ? UserRole::Admin : UserRole::Client, 'is_practice_admin' => $this->role === 'admin',
            'user_type' => $this->userType, 'is_active' => $this->active,
        ];
        if ($this->password !== '') {
            $data['password'] = $this->password;
        }

        $user->update($data);

        if ($before[2] !== $this->userType) {
            // Shown in the client's My Account > Activity Log.
            ActivityLog::record('account.user_type_changed', 'User type changed to '.User::USER_TYPES[$this->userType].' by the Empower team', user: $user, subject: $user);
        }
        ActivityLog::record('user.updated', "{$user->name} ({$user->email}) was updated".($this->password !== '' ? ' with a new password' : '').'.', user: auth()->user(), subject: $user);

        $this->password = '';
        $this->refresh();
        $this->dispatch('toast', message: "{$this->user->name} saved.", type: 'success');
    }

    public function saveLms(LmsOnboarding $onboarding): void
    {
        $user = $this->user;
        $changed = app(LmsAccessControl::class)->set($user, $this->lmsOn, auth()->user());

        foreach ($user->lmsMemberships as $m) {
            $role = LmsRole::tryFrom((string) ($this->lmsRoles[$m->id] ?? ''));
            $access = (int) ($this->lmsAccess[$m->id] ?? -1);

            if (! $role || ! in_array($access, [LmsRole::MANAGER_USER, LmsRole::MANAGER_REPORTER, LmsRole::MANAGER_COMPANY], true)) {
                $this->addError("lmsRoles.{$m->id}", 'Choose a role and an access level.');

                return;
            }
            if ($role === $m->role && $access === $m->manager_type) {
                continue;
            }

            try {
                $onboarding->changeRoleAndAccess($m, $role, $access, auth()->user());
                $changed = true;
            } catch (Throwable $e) {
                report($e);
                $this->dispatch('toast', message: "The Empower LMS didn't accept the change, so nothing was changed. Please try again.", type: 'error');

                return;
            }
        }

        $this->refresh();
        $this->dispatch('toast', message: $changed ? "LMS access saved for {$this->user->name}." : 'No change to LMS access.', type: 'success');
    }

    public function savePractice(): void
    {
        $this->validate(['practiceName' => 'required|string|max:150', 'address' => 'nullable|string|max:255'], ['practiceName.required' => 'Enter the practice name.']);

        $account = $this->account;
        if (! $account) {
            return;
        }

        $account->practices()->update(['name' => trim($this->practiceName), 'address' => trim($this->address) ?: null]);
        $account->update(['name' => trim($this->practiceName)]);
        ActivityLog::record('account.updated', 'Account details changed: practice name, address.', user: auth()->user(), subject: $account, metadata: ['account_id' => $account->id, 'reason' => 'Edited on the user page']);

        $this->refresh();
        $this->dispatch('toast', message: 'Practice name and address saved.', type: 'success');
    }

    public function exportSignins()
    {
        $user = $this->user;
        $rows = $this->signins->map(fn ($s) => [
            $s->occurred_at->format('Y-m-d'), $s->occurred_at->format('g:i A'), $s->source, $s->device, $s->successful ? 'Signed in' : 'Blocked, access disabled',
            $user->name, $user->email, $user->lmsMemberships->first()?->role->label(), $this->account?->displayName(), $this->account?->displayPid(),
        ]);

        return Excel::download(new RowsExport(['Date', 'Time', 'Opened from', 'Device', 'Result', 'User', 'Email', 'LMS role', 'Practice', 'Practice ID'], $rows), 'lms-sign-ins-'.str($user->name)->slug().'-'.now()->format('Y-m-d').'.xlsx');
    }

    public function delete(UserRemoval $removal)
    {
        try {
            $label = $removal->delete($this->user, auth()->user());
        } catch (ValidationException $e) {
            isset($e->errors()['protected'])
                ? $this->dispatch('notice-popup', title: "This user can't be deleted", message: $e->errors()['delete'][0])
                : $this->dispatch('toast', message: $e->errors()['delete'][0], type: 'error');

            return;
        }

        session()->flash('toast', "{$label} deleted.");

        return $this->redirect(route('admin.users'), navigate: true);
    }
};
?>

@php
    $u = $this->user; $a = $this->account;
    $initials = strtoupper(collect(explode(' ', $u->name))->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode(''));
    $ext = $a && $a->isPartner() ? $a->domainLabel() : null;
    $plural = fn ($n, $w) => $n.' '.$w.($n === 1 ? '' : 's');
    $lastLms = $this->signins->firstWhere('successful', true);
    $okCount = $this->signins->where('successful', true)->count();
    $recent = $this->signins->where('successful', true)->filter(fn ($s) => $s->occurred_at->gte(now()->subDays(30)))->count();
    $blocked = $this->signins->count() - $okCount;
    $memberships = $u->lmsMemberships;
    $mlabel = ['0' => 'Learner', '4' => 'Training reports', '1' => 'Practice admin'];
    $rel = fn ($d) => $d->isToday() ? 'today' : ($d->isYesterday() ? 'yesterday' : (int) $d->diffInDays(now()).' days ago');
    $fld = fn ($id, $label, $model, $ph = '', $type = 'text', $extra = '') => '<div class="fg"><label for="'.$id.'">'.$label.'</label><input id="'.$id.'" class="inp" type="'.$type.'" autocomplete="off" wire:model="'.$model.'" placeholder="'.$ph.'" '.$extra.'>'.($errors->has($model) ? '<p class="err">'.e($errors->first($model)).'</p>' : '').'</div>';
@endphp

<div class="au">
<div class="pg fpage">
    <nav class="crumbs" aria-label="Breadcrumb"><span>Accounts &amp; Users</span><span aria-hidden="true">/</span><a href="{{ route('admin.users') }}" wire:navigate>Users</a><span aria-hidden="true">/</span><span>{{ $u->name }}</span></nav>
    <a class="back" href="{{ route('admin.users') }}" wire:navigate>&larr; Back to users</a>

    <div class="ep"><div class="ep-main">
        <form class="fcard" wire:submit="save" novalidate>
            <div class="mhead"><h2>Edit User</h2>@if ($ext)<span class="bdg b-pri">Synced from {{ $ext }}</span>@endif</div>
            @if ($ext)<p class="fsub">Profile details come from {{ $ext }}. A change made here may be replaced at the next {{ $ext }} sync.</p>@endif
            <div class="fbody">
                <h3 class="ush">Personal details</h3>
                <div class="f4">
                    {!! $fld('ue-first', 'First name', 'first') !!}{!! $fld('ue-middle', 'Middle name', 'middle', 'Optional') !!}{!! $fld('ue-last', 'Last name', 'last') !!}{!! $fld('ue-title', 'Title', 'title', 'Optional, e.g. Dr.') !!}
                </div>
                <h3 class="ush">Professional details</h3>
                <div class="f2">{!! $fld('ue-npi', 'NPI', 'npi', '10 digits, for clinicians', 'text', 'inputmode="numeric"') !!}</div>
                <h3 class="ush">Contact</h3>
                <div class="f2">{!! $fld('ue-email', 'Email', 'email', '', 'email') !!}{!! $fld('ue-phone', 'Phone', 'phone', '', 'tel') !!}</div>
                <h3 class="ush">Marketplace access</h3>
                <div class="f2">
                    <div class="fg"><label for="ue-role">Role</label>
                        <select id="ue-role" class="sel" wire:model="role" @disabled($this->isSelf())><option value="client">Client</option><option value="admin">Admin</option><option value="staff">Staff admin (Empower team)</option></select>
                        @error('role')<p class="err">{{ $message }}</p>@enderror</div>
                    <div class="fg" x-data="{ show: false, gen() { const sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%^&*-_=+?'], all = sets.join(''), r = n => { const b = new Uint32Array(1); crypto.getRandomValues(b); return b[0] % n }, c = sets.map(s => s[r(s.length)]); while (c.length < 16) c.push(all[r(all.length)]); for (let i = c.length - 1; i > 0; i--) { const j = r(i + 1); [c[i], c[j]] = [c[j], c[i]] } $wire.password = c.join(''); this.show = true } }">
                        <label for="ue-pw">New Password</label>
                        <div class="pw"><input id="ue-pw" class="inp" x-bind:type="show ? 'text' : 'password'" autocomplete="new-password" placeholder="Leave blank to keep current password" wire:model="password" aria-describedby="ue-pw-h">
                            <span class="pwb">
                                <button type="button" x-on:click="show = ! show" x-bind:aria-pressed="show" aria-label="Show password" title="Show password"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                <button type="button" data-generate-password x-on:click="gen()" aria-label="Generate a strong password" title="Generate a strong password"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="4.5"/><path d="m10.7 12.3 9.8-9.8M17 6l3 3M14.5 8.5l2 2"/></svg></button>
                            </span></div>
                        <p class="hint" id="ue-pw-h" style="margin:2px 0 0">At least 12 characters, with upper and lower case letters, a number and a symbol. Also used to sign in to the LMS.</p>
                        @error('password')<p class="err">{{ $message }}</p>@enderror</div>
                </div>
                <div class="f2">
                    <div class="fg"><label for="ue-type">User type</label><select id="ue-type" class="sel" wire:model="userType">@foreach (App\Models\User::USER_TYPES as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select><p class="hint" style="margin:2px 0 0">Empower admins only. Shown on the client's My Account › My Profile.</p></div>
                    <div class="fg"><span class="lbl">Login</span><label class="ckrow" style="margin-top:6px"><input type="checkbox" wire:model="active" @disabled($this->isSelf())>Active (can log in)</label></div>
                </div>
            </div>
            <div class="ffoot">
                @if (! $this->isSelf())<button type="button" class="tdel" wire:click="delete" wire:confirm="Delete {{ $u->name }} ({{ $u->email }})? This cannot be undone.">Delete User</button>@else<span></span>@endif
                <button type="submit" class="btn pri lg">Save Changes &rarr;</button>
            </div>
        </form>

        <form class="fcard" wire:submit="saveLms" novalidate>
            <div class="mhead"><h2>LMS Access</h2><span class="bdg {{ $u->lms_blocked_at === null ? 'b-ok' : 'b-neu' }}">{{ $u->lms_blocked_at === null ? 'Enabled' : 'Disabled' }}</span></div>
            <p class="fsub">The LMS opens by single sign-on from the Marketplace, so there is no separate LMS login. {{ $u->name }} signs in with the Marketplace username and password.</p>
            <div class="fbody">
                <div class="f2">
                    <div class="fg"><span class="lbl" id="ue-lmson-l">LMS access</span>
                        <label class="lmssw"><input type="checkbox" role="switch" wire:model="lmsOn" aria-labelledby="ue-lmson-l"><span class="sw-ui" aria-hidden="true"><i></i></span><span>Enabled, can open the LMS</span></label>
                        <p class="hint" style="margin:2px 0 0">Turn off to block the LMS. The role is kept for when it is turned back on.</p></div>
                    <div data-lms-roles>
                        @forelse ($memberships as $m)
                            <div class="fg"><label for="ue-lms-{{ $m->id }}">LMS role{{ $m->lmsPractice?->name ? ', '.$m->lmsPractice->name : '' }}</label>
                                <select id="ue-lms-{{ $m->id }}" class="sel" wire:model="lmsRoles.{{ $m->id }}">@foreach (App\Enums\LmsRole::cases() as $r)<option value="{{ $r->value }}">{{ $r->label() }}</option>@endforeach</select>
                                <select class="sel" style="margin-top:8px" aria-label="LMS access level" wire:model="lmsAccess.{{ $m->id }}">@foreach ($mlabel as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                                @error('lmsRoles.'.$m->id)<p class="err">{{ $message }}</p>@enderror
                                <p class="hint" style="margin:2px 0 0">{{ App\Enums\LmsRole::from($lmsRoles[$m->id] ?? $m->role->value)->description() }}@if ($m->suspended_at) Access ended on {{ $m->suspended_at->format('M j, Y') }}.@endif</p></div>
                        @empty
                            <div class="fg"><label>LMS role</label><select class="sel" disabled><option>Not set up yet</option></select><p class="hint" style="margin:2px 0 0">The role is picked on the person's first "Go to LMS".</p></div>
                        @endforelse
                    </div>
                </div>
                <div class="fg"><span class="lbl">Sign-in</span><p class="ro">Single sign-on from the Marketplace</p></div>
                <dl class="dl lmsdl"><dt>Username</dt><dd>{{ $u->lmsUsername() }}</dd><dt>Password</dt><dd>Same as the Marketplace password</dd><dt>Last LMS sign-in</dt><dd>{{ $lastLms ? $lastLms->occurred_at->format('M j, Y').', '.$rel($lastLms->occurred_at) : 'Never' }}</dd></dl>
            </div>
            <div class="ffoot" style="justify-content:flex-end"><button type="submit" class="btn pri lg">Save LMS access &rarr;</button></div>
        </form>

        <section class="fcard">
            <div class="mhead"><h2>LMS Sign-in Log</h2><button type="button" class="btn sm" wire:click="exportSignins" @disabled($this->signins->isEmpty())>Export</button></div>
            <p class="fsub">Each time {{ $u->name }} opened the LMS from the Marketplace. {{ $okCount ? $plural($recent, 'sign-in').' in the last 30 days, last on '.$lastLms->occurred_at->format('M j, Y').'.' : 'No LMS sign-ins yet.' }}{{ $blocked ? ' '.$plural($blocked, 'attempt').' blocked while LMS access was disabled.' : '' }}</p>
            @if ($this->signins->isNotEmpty())
                <div class="tscroll h340"><table class="dt"><thead><tr><th>Date</th><th>Time</th><th>Opened from</th><th class="hm">Device</th><th>Result</th></tr></thead><tbody>
                    @foreach ($this->signins as $s)
                        <tr><td class="nw">{{ $s->occurred_at->format('M j, Y') }}</td><td class="nw">{{ $s->occurred_at->format('g:i A') }}</td><td>{{ $s->source }}</td><td class="hm nw">{{ $s->device ?? '—' }}</td><td>@if ($s->successful)<span class="bdg b-ok">Signed in</span>@else<span class="bdg b-bad">Blocked, access disabled</span>@endif</td></tr>
                    @endforeach
                </tbody></table></div>
            @else
                <p class="empty">Nothing logged yet.</p>
            @endif
        </section>

        @if ($a)
            <form class="ep-main" wire:submit="savePractice" novalidate>
                <section class="fcard">
                    <h2>Practice Profile</h2>
                    <p class="fsub">{{ $this->others > 0 ? 'Shared by '.$plural($this->others + 1, 'user').' in this account. Changes apply to all of them.' : 'This user is the only one in this account.' }} Plan, billing and the compliance team are on the <a href="{{ route('admin.accounts.show', $a) }}" wire:navigate>account page</a>.</p>
                    <div class="fbody">{!! $fld('pe-name', 'Practice Name', 'practiceName') !!}{!! $fld('pe-addr', 'Address', 'address') !!}</div>
                    <div class="ffoot" style="justify-content:flex-end"><button type="submit" class="btn pri lg">Save Changes &rarr;</button></div>
                </section>
            </form>
        @endif
    </div>

    <aside class="ep-side" aria-label="User summary">
        <section class="card"><div class="cb" style="padding:16px">
            <div class="sumh"><span class="av">{{ $initials }}</span><div><b>{{ $u->name }}</b><small>{{ $u->email }}</small></div></div>
            <div class="chips"><span class="bdg up {{ $u->is_active ? 'b-ok' : 'b-bad' }}">{{ $u->is_active ? 'Active' : 'Inactive' }}</span><span class="bdg b-neu">{{ $u->isAdmin() ? 'Staff admin' : ($u->is_practice_admin ? 'Admin' : 'Client') }}</span>@if ($a)<span class="bdg b-neu">{{ $a->domainLabel() }}</span>@endif @if (($u->user_type ?? 'actual') === 'dummy')<span class="bdg b-neu">Dummy</span>@endif</div>
            @if ($a)<dl class="dl" style="margin-top:14px"><dt>Practice</dt><dd><a href="{{ route('admin.accounts.show', $a) }}" wire:navigate>{{ $a->displayName() }}</a></dd><dt>Marketplace sign-in</dt><dd>{{ $u->last_login_at ? ucfirst($rel($u->last_login_at)) : 'Never recorded' }}</dd><dt>Last LMS sign-in</dt><dd>{{ $lastLms ? ucfirst($rel($lastLms->occurred_at)) : 'Never' }}</dd></dl>
                <div class="dr-act"><a class="btn sm" href="{{ route('admin.accounts.show', $a) }}" wire:navigate>Open account</a></div>@endif
        </div></section>
    </aside></div>
</div>
</div>
