<?php

use App\Models\Account;
use App\Models\LmsPractice;
use App\Models\Practice;
use App\Services\AccountCreator;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The New account form (a modal on Accounts & Users > Accounts). Asks for the domain first, which
 * sets the practice ID range, then creates the account with its first admin (see AccountCreator).
 */
new class extends Component
{
    public function mount(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }

    public bool $open = false;

    /** The account being edited, or null when creating a new one. */
    public ?int $editing = null;

    public string $domain = '';

    public string $pid = '';

    public string $name = '';

    public string $dba = '';

    public string $ptype = 'Individual';

    public string $spec = 'Family Medicine';

    public string $prov = '1';

    public string $npi = '';

    public string $ein = '';

    public string $phone = '';

    public string $email = '';

    public string $addr = '';

    public string $locs = '';

    public string $extPlan = '';

    public string $adminName = '';

    public string $adminEmail = '';

    #[On('open-account-form')]
    public function show(string $domain = ''): void
    {
        $this->resetValidation();
        $this->editing = null;
        $this->reset(['name', 'dba', 'npi', 'ein', 'phone', 'email', 'addr', 'locs', 'extPlan', 'adminName', 'adminEmail', 'pid']);
        $this->ptype = 'Individual';
        $this->spec = 'Family Medicine';
        $this->prov = '1';
        $this->domain = array_key_exists($domain, Account::DOMAINS) ? $domain : '';
        $this->updatedDomain();
        $this->open = true;
    }

    #[On('edit-account-form')]
    public function edit(int $accountId): void
    {
        $account = Account::with('practices')->findOrFail($accountId);
        $p = $account->practices->sortBy('id')->first();

        $this->resetValidation();
        $this->editing = $account->id;
        $this->domain = $account->source;
        $this->pid = $account->pid;
        $this->name = (string) ($p?->legal_practice_name ?: $account->displayName());
        $this->dba = (string) $p?->dba_name;
        $this->ptype = (string) ($p?->practice_type ?: 'Individual');
        $this->spec = (string) ($p?->specialty ?: 'Family Medicine');
        $this->prov = (string) ($p?->billable_providers_count ?? 0);
        $this->npi = (string) $p?->npi_number;
        $this->ein = (string) $p?->tax_id;
        $this->phone = (string) ($p?->main_phone ?: $p?->phone);
        $this->email = (string) $p?->main_email;
        $this->addr = (string) $p?->address;
        $this->locs = implode("
", $p?->locationsList() ?? []);
        $this->extPlan = (string) $p?->partner_plan;
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
    }

    /** Marketplace accounts are numbered for you; partner accounts use the partner's own number. */
    public function updatedDomain(): void
    {
        $this->pid = $this->domain === LmsPractice::SOURCE_MARKETPLACE ? app(AccountCreator::class)->nextMarketplacePid() : '';
    }

    public function save(AccountCreator $creator)
    {
        if ($this->editing) {
            return $this->saveEdit($creator);
        }

        $data = $this->validate([
            'domain' => ['required', 'in:'.implode(',', array_keys(Account::DOMAINS))],
            'name' => ['required', 'string', 'max:150'],
            'prov' => ['required', 'integer', 'between:0,999'],
            'pid' => ['required', 'regex:'.($this->domain === LmsPractice::SOURCE_MARKETPLACE ? '/^\d{4,10}$/' : '/^[A-Za-z0-9-]{4,64}$/'), fn ($a, $v, $fail) => Account::where('pid', $v)->exists() ? $fail('Another account already has this practice ID.') : null],
            'npi' => ['nullable', 'regex:/^\d{10}$/'],
            'ein' => ['nullable', 'regex:/^\d{2}-?\d{7}$/'],
            'email' => ['nullable', 'email:rfc,filter', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'dba' => ['nullable', 'string', 'max:150'],
            'ptype' => ['nullable', 'in:Individual,Group'],
            'spec' => ['nullable', 'string', 'max:100'],
            'addr' => ['nullable', 'string', 'max:255'],
            'locs' => ['nullable', 'string', 'max:500'],
            'extPlan' => ['nullable', 'string', 'max:100'],
            'adminName' => ['required', 'string', 'max:150', 'regex:/^[\p{L}\s.\'-]+$/u'],
            'adminEmail' => ['required', 'email:rfc,filter', 'max:255', 'unique:users,email'],
        ], [
            'domain.required' => 'Pick the domain this account comes from.',
            'name.required' => "Enter the practice's legal name.",
            'prov.*' => 'Use a whole number from 0 to 999.',
            'pid.required' => 'Enter the practice ID.',
            'pid.regex' => 'Marketplace IDs are 4 to 10 digits; a partner ID is 4 to 64 letters, digits or dashes.',
            'npi.regex' => 'A group NPI has 10 digits.',
            'ein.regex' => 'Use the format 12-3456789.',
            'email.email' => 'Please enter a valid email address.',
            'adminName.required' => 'Add a name for the first admin.',
            'adminName.regex' => 'Please enter a valid name using letters only.',
            'adminEmail.required' => 'Add an email so they can be invited.',
            'adminEmail.email' => 'Please enter a valid email address.',
            'adminEmail.unique' => 'A user with this email already exists.',
        ]);

        $account = $creator->create($data, auth()->user());

        $this->open = false;
        session()->flash('toast', 'Account created, and an invitation sent to its admin.');
        session()->flash('toast_type', 'success');

        return redirect()->route('admin.accounts.show', $account->id);
    }

    private function saveEdit(AccountCreator $creator)
    {
        $account = Account::findOrFail($this->editing);
        $d = $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'prov' => ['required', 'integer', 'between:0,999'],
            'pid' => ['required', 'regex:'.($account->isPartner() ? '/^[A-Za-z0-9-]{4,64}$/' : '/^\d{4,10}$/'), fn ($a, $v, $fail) => Account::where('pid', $v)->whereKeyNot($account->id)->exists() ? $fail('Another account already has this practice ID.') : null],
            'npi' => ['nullable', 'regex:/^\d{10}$/'],
            'ein' => ['nullable', 'regex:/^\d{2}-?\d{7}$/'],
            'email' => ['nullable', 'email:rfc,filter', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'dba' => ['nullable', 'string', 'max:150'],
            'ptype' => ['nullable', 'in:Individual,Group'],
            'spec' => ['nullable', 'string', 'max:100'],
            'addr' => ['nullable', 'string', 'max:255'],
            'locs' => ['nullable', 'string', 'max:500'],
            'extPlan' => ['nullable', 'string', 'max:100'],
        ], [
            'name.required' => "Enter the practice's legal name.",
            'prov.*' => 'Use a whole number from 0 to 999.',
            'pid.regex' => 'Marketplace IDs are 4 to 10 digits; a partner ID is 4 to 64 letters, digits or dashes.',
            'npi.regex' => 'A group NPI has 10 digits.',
            'ein.regex' => 'Use the format 12-3456789.',
            'email.email' => 'Please enter a valid email address.',
        ]);

        $creator->update($account, $d, auth()->user());

        $this->open = false;
        $this->editing = null;
        $this->dispatch('account-updated');
        $this->dispatch('toast', message: 'Account saved.', type: 'success');
    }
};
?>

<div>
@if ($open)
    @php
        $ext = ['talkehr' => 'talkEHR', 'cch' => 'CareCloud'][$domain] ?? null;
        $field = fn (string $id, string $label, string $attrs = '') => '<div class="fg"><label for="fa-'.$id.'">'.$label.'</label><input id="fa-'.$id.'" class="inp" autocomplete="off" wire:model="'.$id.'" '.$attrs.'>'.($errors->has($id) ? '<p class="err">'.e($errors->first($id)).'</p>' : '').'</div>';
    @endphp
    <div class="scrim" wire:click="close"></div>
    <form class="modal wide" role="dialog" aria-modal="true" aria-labelledby="md-t" wire:submit="save" novalidate x-data x-on:keydown.escape.window="$wire.close()">
        <div class="mb">
            <div class="mhead"><h2 id="md-t">{{ $editing ? 'Edit account' : 'New account' }}</h2>@if ($editing && $ext)<span class="bdg b-pri">Synced from {{ $ext }}</span>@endif</div>
            @if ($editing && $ext)<p class="hint">Practice information comes from {{ $ext }} and appears in the practice's compliance manuals. A change made here may be replaced at the next {{ $ext }} sync.</p>@endif

            @unless ($editing)
            <div class="fg domq">
                <label for="fa-domain">Which domain is this account from?</label>
                <select id="fa-domain" class="sel" wire:model.live="domain">
                    <option value="">Select a domain</option>
                    @foreach (Account::DOMAINS as $id => $label)<option value="{{ $id }}">{{ $label }}{{ $id === 'marketplace' ? ' (Marketplace sign-up)' : ' (SSO)' }}</option>@endforeach
                </select>
                @error('domain')<p class="err">{{ $message }}</p>@enderror
            </div>
            @endunless

            <section class="asec"><h3>Plan and billing</h3>
                <div class="f2">
                    {!! $field('prov', 'Billable providers', 'type="number" inputmode="numeric" min="0" max="999"') !!}
                    <div class="fg"><span class="lbl">Plan</span><p class="ro">Set when the practice places its first order</p></div>
                </div>
            </section>

            <section class="asec"><h3>Practice details</h3>
                <div class="f2">
                    {!! $field('name', 'Legal name') !!}{!! $field('dba', 'DBA', 'placeholder="Optional"') !!}
                    <div class="fg"><label for="fa-ptype">Practice type</label><select id="fa-ptype" class="sel" wire:model="ptype"><option>Individual</option><option>Group</option></select></div>
                    <div class="fg"><label for="fa-spec">Specialty</label><select id="fa-spec" class="sel" wire:model="spec">@foreach (Practice::SPECIALTIES as $s)<option>{{ $s }}</option>@endforeach</select></div>
                </div>
            </section>

            <section class="asec"><h3>Identifiers</h3>
                <div class="f3">
                    {!! $field('npi', 'Group NPI', 'inputmode="numeric" placeholder="10 digits"') !!}{!! $field('ein', 'Tax ID (EIN)', 'placeholder="12-3456789"') !!}{!! $field('pid', ($ext ?? 'Marketplace').' practice ID', 'inputmode="numeric"'.($editing && $ext ? ' readonly' : '')) !!}
                </div>
            </section>

            <section class="asec"><h3>Contact</h3>
                <div class="f2">{!! $field('phone', 'Main phone', 'type="tel"') !!}{!! $field('email', 'Main email', 'type="email"') !!}</div>
            </section>

            <section class="asec"><h3>Locations</h3>
                {!! $field('addr', 'Primary address') !!}
                {!! $field('locs', 'Other locations', 'placeholder="Optional"') !!}
            </section>

            <section class="asec"><h3>Account</h3>
                <div class="f2">{!! $field('extPlan', ($ext ?? 'External').' plan', 'placeholder="Optional"') !!}</div>
            </section>

            @unless ($editing)
            <fieldset class="fs"><legend>First admin</legend>
                <div class="f2">{!! $field('adminName', 'Full name') !!}{!! $field('adminEmail', 'Email', 'type="email"') !!}</div>
                <p class="hint">An account lives on its first person, so one admin is needed. They get an invitation email with a temporary password and must choose their own at first sign-in.</p>
            </fieldset>
            @endunless
        </div>
        <div class="mf">
            <span class="grow"></span>
            <button type="button" class="btn" wire:click="close">Cancel</button>
            <button type="submit" class="btn pri" wire:loading.attr="disabled">{{ $editing ? 'Save changes' : 'Create account' }}</button>
        </div>
    </form>
@endif
</div>
