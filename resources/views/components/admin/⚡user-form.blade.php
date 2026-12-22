<?php

use App\Enums\LmsRole;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Services\LmsOnboarding;
use App\Models\Order;
use App\Models\OshaLocation;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public ?int $userId = null;

    public string $name = '';

    public string $email = '';

    public string $role = 'client';

    public bool $isActive = true;

    /** My Profile › User type (v5): 'actual' or 'dummy'. Set only here, by admins. */
    public string $userType = 'actual';

    public string $password = '';

    #[Locked]
    public ?int $practiceId = null;

    public string $practiceName = '';

    public string $practiceAddress = '';

    public string $practiceSpecialty = '';

    public ?int $practiceBillableProvidersCount = null;

    public bool $practiceIsLocked = false;

    public string $practiceComplianceOfficerName = '';

    public string $practiceComplianceOfficerPhone = '';

    public string $practiceComplianceOfficerEmail = '';

    public string $practiceHipaaPrivacyOfficerName = '';

    public string $practiceHipaaPrivacyOfficerPhone = '';

    public string $practiceHipaaPrivacyOfficerEmail = '';

    public string $practiceHipaaSecurityOfficerName = '';

    public string $practiceHipaaSecurityOfficerPhone = '';

    public string $practiceHipaaSecurityOfficerEmail = '';

    public string $practiceReleaseOfInfoOfficerName = '';

    public string $practiceReleaseOfInfoOfficerPhone = '';

    public string $practiceReleaseOfInfoOfficerEmail = '';

    public string $practiceItVendorName = '';

    public string $practiceComplianceHotlineNumber = '';

    public string $practiceComplianceHotlineEmail = '';

    public bool $practiceUsesEhcpHotline = false;

    public ?int $practiceHotlinePosterCount = null;

    /** @var array<int, array{name: string, title: string}> */
    public array $practiceCommitteeMembers = [];

    /** @var array<int, array{name: string, title: string}> */
    public array $practiceGoverningBoardMembers = [];

    /** @var array<int, array<string, mixed>> */
    public array $oshaLocations = [];

    public ?int $editingLocationIndex = null;

    public ?string $termsAcceptedAt = null;

    /** Empower LMS: the role and access per practice they belong to, keyed by membership id. */
    public array $lmsRoles = [];

    public array $lmsAccess = [];

    /** The user's places in Empower LMS practices (LMS practice onboarding), for the admin to adjust. */
    #[Computed]
    public function lmsMemberships(): Collection
    {
        return $this->userId
            ? LmsMembership::where('user_id', $this->userId)->with(['lmsPractice', 'accessRequests' => fn ($q) => $q->where('status', 'pending')])->get()
            : collect();
    }

    /** Changes the LMS role and access for one practice; the LMS is updated straight away. */
    public function saveLmsRole(int $membershipId, LmsOnboarding $onboarding): void
    {
        $membership = LmsMembership::where('user_id', $this->userId)->findOrFail($membershipId);

        $role = LmsRole::tryFrom((string) ($this->lmsRoles[$membershipId] ?? ''));
        $access = (int) ($this->lmsAccess[$membershipId] ?? -1);

        if ($role === null || ! in_array($access, [LmsRole::MANAGER_USER, LmsRole::MANAGER_REPORTER, LmsRole::MANAGER_COMPANY], true)) {
            $this->addError("lmsRoles.{$membershipId}", 'Choose a role and an access level.');

            return;
        }

        if ($role === $membership->role && $access === $membership->manager_type) {
            $this->dispatch('toast', message: 'Nothing changed.', type: 'success');

            return;
        }

        try {
            $onboarding->changeRoleAndAccess($membership, $role, $access, auth()->user());
        } catch (\Throwable $e) {
            report($e);
            $this->dispatch('toast', message: 'The Empower LMS didn\'t accept the change, so nothing was changed. Please try again.', type: 'error');

            return;
        }

        unset($this->lmsMemberships);
        $this->dispatch('toast', message: "LMS role updated: {$role->label()}, ".$onboarding->accessLabel($access).'.', type: 'success');
    }

    public function mount(?User $user = null): void
    {
        if (! $user) {
            return;
        }

        $this->userId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->role = $user->role->value;
        $this->isActive = $user->is_active;
        $this->userType = $user->user_type ?? 'actual';
        $this->termsAcceptedAt = $user->orders()->whereNotNull('terms_accepted_at')->max('terms_accepted_at');

        foreach ($user->lmsMemberships as $membership) {
            $this->lmsRoles[$membership->id] = $membership->role->value;
            $this->lmsAccess[$membership->id] = (string) $membership->manager_type;
        }

        $practice = $user->practice;

        if (! $practice) {
            return;
        }

        $this->practiceId = $practice->id;
        $this->practiceName = $practice->name;
        $this->practiceAddress = $practice->address ?? '';
        $this->practiceSpecialty = $practice->specialty ?? '';
        $this->practiceBillableProvidersCount = $practice->billable_providers_count;
        $this->practiceIsLocked = $practice->is_profile_locked;

        $this->practiceComplianceOfficerName = $practice->compliance_officer_name ?? '';
        $this->practiceComplianceOfficerPhone = $practice->compliance_officer_phone ?? '';
        $this->practiceComplianceOfficerEmail = $practice->compliance_officer_email ?? '';
        $this->practiceHipaaPrivacyOfficerName = $practice->hipaa_privacy_officer_name ?? '';
        $this->practiceHipaaPrivacyOfficerPhone = $practice->hipaa_privacy_officer_phone ?? '';
        $this->practiceHipaaPrivacyOfficerEmail = $practice->hipaa_privacy_officer_email ?? '';
        $this->practiceHipaaSecurityOfficerName = $practice->hipaa_security_officer_name ?? '';
        $this->practiceHipaaSecurityOfficerPhone = $practice->hipaa_security_officer_phone ?? '';
        $this->practiceHipaaSecurityOfficerEmail = $practice->hipaa_security_officer_email ?? '';
        $this->practiceReleaseOfInfoOfficerName = $practice->release_of_info_officer_name ?? '';
        $this->practiceReleaseOfInfoOfficerPhone = $practice->release_of_info_officer_phone ?? '';
        $this->practiceReleaseOfInfoOfficerEmail = $practice->release_of_info_officer_email ?? '';
        $this->practiceItVendorName = $practice->it_vendor_name ?? '';
        $this->practiceComplianceHotlineNumber = $practice->compliance_hotline_number ?? '';
        $this->practiceComplianceHotlineEmail = $practice->compliance_hotline_email ?? '';
        $this->practiceUsesEhcpHotline = (bool) $practice->uses_ehcp_hotline;
        $this->practiceHotlinePosterCount = $practice->hotline_poster_count;
        $this->practiceCommitteeMembers = $practice->compliance_committee_members ?? [];
        $this->practiceGoverningBoardMembers = $practice->compliance_governing_board_members ?? [];

        $this->oshaLocations = $practice->oshaLocations->map(fn (OshaLocation $location) => $this->locationToArray($location))->all();
    }

    /** Every order this user has placed, with its intake submission (if any) — for the Practice
     *  Intake status card, so support can see (and jump to) a client's wizard progress even
     *  before it's certified/submitted, since Draft submissions are deliberately hidden from the
     *  main submissions list. */
    #[Computed]
    public function orders(): Collection
    {
        if (! $this->userId) {
            return collect();
        }

        return Order::where('user_id', $this->userId)
            ->with(['package', 'intakeSubmission'])
            ->latest()
            ->get();
    }

    /** @return array<string, mixed> */
    private function locationToArray(?OshaLocation $location = null): array
    {
        return [
            'id' => $location?->id,
            'name' => $location?->name ?? '',
            'address' => $location?->address ?? '',
            'osha_officer' => $location?->osha_officer ?? '',
            'safety_coordinator' => $location?->safety_coordinator ?? '',
            'uses_hazardous_drugs' => $location?->uses_hazardous_drugs ?? false,
            'has_operating_rooms' => $location?->has_operating_rooms ?? false,
            'cleaning_provider' => $location?->cleaning_provider ?? '',
            'cleaning_frequency' => $location?->cleaning_frequency ?? '',
            'offers_hep_b_vaccination' => $location?->offers_hep_b_vaccination ?? false,
            'offers_tb_screening' => $location?->offers_tb_screening ?? false,
            'employees_per_year' => $location?->employees_per_year,
            'waste_hauler' => $location?->waste_hauler ?? '',
        ];
    }

    /** An admin editing their own account can't change their own role, active state, or delete themselves. */
    public function isEditingSelf(): bool
    {
        return $this->userId !== null && $this->userId === auth()->id();
    }

    public function save(): void
    {
        $rules = [
            'name' => 'required|string|max:150|regex:/^[\p{L}\s.\'-]+$/u',
            'email' => 'required|email:rfc,filter|max:255|unique:users,email'.($this->userId ? ",{$this->userId}" : ''),
            'role' => 'required|in:'.implode(',', array_map(fn ($case) => $case->value, UserRole::cases())),
            'userType' => 'required|in:'.implode(',', array_keys(User::USER_TYPES)),
            'password' => [$this->userId ? 'nullable' : 'required', 'string', Password::defaults()],
        ];

        // The practice fields are checked with the user's, so nothing is saved when either is wrong.
        if ($this->practiceId) {
            $rules += [
                'practiceName' => 'nullable|string|max:150',
                'practiceAddress' => 'nullable|string|max:255',
                'practiceSpecialty' => 'nullable|string|max:100',
                'practiceBillableProvidersCount' => 'nullable|integer|min:1|max:9999',
                'practiceComplianceOfficerName' => 'nullable|string|max:150',
                'practiceComplianceOfficerPhone' => 'nullable|string|max:30',
                'practiceComplianceOfficerEmail' => 'nullable|email|max:150',
                'practiceHipaaPrivacyOfficerName' => 'nullable|string|max:150',
                'practiceHipaaPrivacyOfficerPhone' => 'nullable|string|max:30',
                'practiceHipaaPrivacyOfficerEmail' => 'nullable|email|max:150',
                'practiceHipaaSecurityOfficerName' => 'nullable|string|max:150',
                'practiceHipaaSecurityOfficerPhone' => 'nullable|string|max:30',
                'practiceHipaaSecurityOfficerEmail' => 'nullable|email|max:150',
                'practiceReleaseOfInfoOfficerName' => 'nullable|string|max:150',
                'practiceReleaseOfInfoOfficerPhone' => 'nullable|string|max:30',
                'practiceReleaseOfInfoOfficerEmail' => 'nullable|email|max:150',
                'practiceItVendorName' => 'nullable|string|max:150',
                'practiceComplianceHotlineNumber' => 'nullable|string|max:30',
                'practiceComplianceHotlineEmail' => 'nullable|email|max:150',
                'practiceHotlinePosterCount' => 'nullable|integer|min:0|max:999',
                'practiceCommitteeMembers.*.name' => 'nullable|string|max:150',
                'practiceCommitteeMembers.*.title' => 'nullable|string|max:150',
                'practiceGoverningBoardMembers.*.name' => 'nullable|string|max:150',
                'practiceGoverningBoardMembers.*.title' => 'nullable|string|max:150',
            ];
        }

        $this->validate($rules, [
            'name.regex' => 'Please enter a valid name using letters only.',
        ]);

        if ($this->isEditingSelf() && $this->role !== UserRole::Admin->value) {
            $this->addError('role', "You can't change your own role.");
            $this->dispatch('toast', message: "You can't change your own role.", type: 'error');

            return;
        }

        $data = [
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'user_type' => $this->userType,
        ];

        if (! $this->isEditingSelf()) {
            $data['is_active'] = $this->isActive;
        }

        if ($this->password !== '') {
            $data['password'] = $this->password;
        }

        if ($this->userId) {
            $user = User::findOrFail($this->userId);
            $previousType = $user->user_type ?? 'actual';
            $user->update($data);

            // Shown in the client's My Account › Activity Log (recorded on the client).
            if ($previousType !== $this->userType) {
                ActivityLog::record('account.user_type_changed', 'User type changed to '.User::USER_TYPES[$this->userType].' by the Empower team', user: $user, subject: $user);
            }

            ActivityLog::record('user.updated', "{$user->name} ({$user->email}) was updated.", user: auth()->user(), subject: $user);
            $toastMessage = "{$user->name} updated.";
        } else {
            $user = User::create($data);

            ActivityLog::record('user.created', "{$user->name} ({$user->email}) was created.", user: auth()->user(), subject: $user);
            $toastMessage = "{$user->name} created.";
        }

        if ($this->practiceId) {
            $filterMembers = fn (array $members) => collect($members)
                ->filter(fn ($m) => trim($m['name'] ?? '') !== '')
                ->values()
                ->all();

            $practice = Practice::findOrFail($this->practiceId);
            $practice->update([
                'name' => $this->practiceName,
                'address' => $this->practiceAddress ?: null,
                'specialty' => $this->practiceSpecialty ?: null,
                'billable_providers_count' => $this->practiceBillableProvidersCount ?? 1,
                'is_profile_locked' => $this->practiceIsLocked,
                'locked_at' => $this->practiceIsLocked ? ($practice->locked_at ?? now()) : null,
                'compliance_officer_name' => $this->practiceComplianceOfficerName ?: null,
                'compliance_officer_phone' => $this->practiceComplianceOfficerPhone ?: null,
                'compliance_officer_email' => $this->practiceComplianceOfficerEmail ?: null,
                'hipaa_privacy_officer_name' => $this->practiceHipaaPrivacyOfficerName ?: null,
                'hipaa_privacy_officer_phone' => $this->practiceHipaaPrivacyOfficerPhone ?: null,
                'hipaa_privacy_officer_email' => $this->practiceHipaaPrivacyOfficerEmail ?: null,
                'hipaa_security_officer_name' => $this->practiceHipaaSecurityOfficerName ?: null,
                'hipaa_security_officer_phone' => $this->practiceHipaaSecurityOfficerPhone ?: null,
                'hipaa_security_officer_email' => $this->practiceHipaaSecurityOfficerEmail ?: null,
                'release_of_info_officer_name' => $this->practiceReleaseOfInfoOfficerName ?: null,
                'release_of_info_officer_phone' => $this->practiceReleaseOfInfoOfficerPhone ?: null,
                'release_of_info_officer_email' => $this->practiceReleaseOfInfoOfficerEmail ?: null,
                'it_vendor_name' => $this->practiceItVendorName ?: null,
                'compliance_hotline_number' => $this->practiceUsesEhcpHotline ? null : ($this->practiceComplianceHotlineNumber ?: null),
                'compliance_hotline_email' => $this->practiceUsesEhcpHotline ? null : ($this->practiceComplianceHotlineEmail ?: null),
                'uses_ehcp_hotline' => $this->practiceUsesEhcpHotline,
                'hotline_poster_count' => $this->practiceHotlinePosterCount,
                'compliance_committee_members' => $filterMembers($this->practiceCommitteeMembers),
                'compliance_governing_board_members' => $filterMembers($this->practiceGoverningBoardMembers),
            ]);

            ActivityLog::record('practice.updated', "{$practice->name}'s practice profile was updated by an admin.", user: auth()->user(), subject: $practice);

            // A provider change (e.g. from the client's "Request a change") shows in their Activity Log.
            if ($practice->wasChanged('billable_providers_count')) {
                $count = (int) $practice->billable_providers_count;
                ActivityLog::record('plan.providers_updated_by_admin', "Billable providers changed to {$count} by the Empower team", user: $practice->user, subject: $practice);
            }
        }

        session()->flash('toast', $toastMessage);
        $this->redirect(route('admin.users'), navigate: true);
    }

    public function addCommitteeMember(): void
    {
        $this->practiceCommitteeMembers[] = ['name' => '', 'title' => ''];
    }

    public function removeCommitteeMember(int $index): void
    {
        unset($this->practiceCommitteeMembers[$index]);
        $this->practiceCommitteeMembers = array_values($this->practiceCommitteeMembers);
    }

    public function addBoardMember(): void
    {
        $this->practiceGoverningBoardMembers[] = ['name' => '', 'title' => ''];
    }

    public function removeBoardMember(int $index): void
    {
        unset($this->practiceGoverningBoardMembers[$index]);
        $this->practiceGoverningBoardMembers = array_values($this->practiceGoverningBoardMembers);
    }

    public function addOshaLocation(): void
    {
        $this->oshaLocations[] = $this->locationToArray();
        $this->editingLocationIndex = array_key_last($this->oshaLocations);
    }

    public function saveOshaLocation(int $index): void
    {
        $this->validate([
            "oshaLocations.{$index}.name" => 'required|string|max:150',
            "oshaLocations.{$index}.address" => 'nullable|string|max:255',
            "oshaLocations.{$index}.osha_officer" => 'nullable|string|max:150',
            "oshaLocations.{$index}.safety_coordinator" => 'nullable|string|max:150',
            "oshaLocations.{$index}.cleaning_provider" => 'nullable|string|max:150',
            "oshaLocations.{$index}.cleaning_frequency" => 'nullable|string|max:100',
            "oshaLocations.{$index}.employees_per_year" => 'nullable|integer|min:0|max:100000',
            "oshaLocations.{$index}.waste_hauler" => 'nullable|string|max:150',
        ]);

        $entry = $this->oshaLocations[$index];

        $data = [
            'practice_id' => $this->practiceId,
            'name' => $entry['name'],
            'address' => $entry['address'] ?: null,
            'osha_officer' => $entry['osha_officer'] ?: null,
            'safety_coordinator' => $entry['safety_coordinator'] ?: null,
            'uses_hazardous_drugs' => (bool) $entry['uses_hazardous_drugs'],
            'has_operating_rooms' => (bool) $entry['has_operating_rooms'],
            'cleaning_provider' => $entry['cleaning_provider'] ?: null,
            'cleaning_frequency' => $entry['cleaning_frequency'] ?: null,
            'offers_hep_b_vaccination' => (bool) $entry['offers_hep_b_vaccination'],
            'offers_tb_screening' => (bool) $entry['offers_tb_screening'],
            'employees_per_year' => $entry['employees_per_year'] !== '' ? $entry['employees_per_year'] : null,
            'waste_hauler' => $entry['waste_hauler'] ?: null,
        ];

        if ($entry['id']) {
            $location = OshaLocation::findOrFail($entry['id']);
            $location->update($data);

            ActivityLog::record('osha_location.updated', "{$location->name} was updated by an admin.", user: auth()->user(), subject: $location);
        } else {
            $data['sort_order'] = count($this->oshaLocations) - 1;
            $location = OshaLocation::create($data);
            $this->oshaLocations[$index]['id'] = $location->id;

            ActivityLog::record('osha_location.created', "{$location->name} was added by an admin.", user: auth()->user(), subject: $location);
        }

        $this->editingLocationIndex = null;

        $this->dispatch('toast', message: "{$location->name} saved.", type: 'success');
    }

    public function deleteOshaLocation(int $index): void
    {
        $entry = $this->oshaLocations[$index];

        if ($entry['id']) {
            $location = OshaLocation::findOrFail($entry['id']);
            $location->delete();

            ActivityLog::record('osha_location.deleted', "{$location->name} was deleted by an admin.", user: auth()->user());

            $this->dispatch('toast', message: "{$location->name} deleted.", type: 'success');
        }

        unset($this->oshaLocations[$index]);
        $this->oshaLocations = array_values($this->oshaLocations);
        $this->editingLocationIndex = null;
    }

    public function delete(): void
    {
        if (! $this->userId) {
            return;
        }

        if ($this->isEditingSelf()) {
            $this->addError('delete', "You can't delete your own account.");
            $this->dispatch('toast', message: "You can't delete your own account.", type: 'error');

            return;
        }

        try {
            $name = app(\App\Services\UserRemoval::class)->delete(User::findOrFail($this->userId), auth()->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->addError('delete', $e->errors()['delete'][0]);
            isset($e->errors()['protected'])
                ? $this->dispatch('notice-popup', title: "This user can't be deleted", message: $e->errors()['delete'][0])
                : $this->dispatch('toast', message: $e->errors()['delete'][0], type: 'error');

            return;
        }

        session()->flash('toast', "{$name} deleted.");
        $this->redirect(route('admin.users'), navigate: true);
    }
};
?>

<div class="space-y-4" x-data="{ confirmDeleteUser: false }">
    <a href="{{ route('admin.users') }}" wire:navigate class="text-sm font-semibold text-[#0b9ed0] hover:underline">&larr; Back to users</a>

    @error('delete')
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $message }}</div>
    @enderror

    <div class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5">
        <div class="flex flex-wrap items-center gap-2 mb-4">
            <h2 class="text-lg font-semibold text-navy">{{ $userId ? 'Edit User' : 'New User' }}</h2>
            @if($termsAcceptedAt)
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[0.68rem] font-extrabold uppercase tracking-wider bg-[#dff7f0] text-[#0f7a4f]">
                    Terms &amp; Conditions accepted
                </span>
                <span class="text-xs text-empower-muted">on {{ \Illuminate\Support\Carbon::parse($termsAcceptedAt)->format('M j, Y') }}</span>
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div class="sm:col-span-2">
                <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Name</label>
                <input wire:model="name" type="text" required maxlength="150"
                    pattern="[\p{L}\s.'\-]+" title="Letters, spaces, periods, apostrophes and hyphens only"
                    class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                @error('name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div class="sm:col-span-2">
                <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Email</label>
                <input wire:model="email" type="email" required maxlength="255"
                    pattern="[^\s@]+@[^\s@]+\.[^\s@]+" title="Please include a domain extension, e.g. name@example.com"
                    class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Role</label>
                <select wire:model="role" @disabled($this->isEditingSelf())
                    class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition disabled:cursor-not-allowed disabled:bg-[#eef6fb]">
                    @foreach(UserRole::cases() as $case)
                        <option value="{{ $case->value }}">{{ ucfirst($case->value) }}</option>
                    @endforeach
                </select>
                @if($this->isEditingSelf())
                    <p class="mt-1 text-xs text-empower-muted">You can't change your own role.</p>
                @endif
                @error('role') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label class="block text-sm font-semibold text-[#173a59] mb-1.5">
                    {{ $userId ? 'New Password' : 'Password' }}
                </label>
                <x-password-input :generate="true" wire:model="password" placeholder="{{ $userId ? 'Leave blank to keep current password' : '' }}"
                    class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition" />
                <p class="mt-1 text-xs text-empower-muted">At least 12 characters, with upper and lower case letters, a number and a symbol.</p>
                @error('password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            @if($role !== 'admin')
            <div>
                <label class="block text-sm font-semibold text-[#173a59] mb-1.5" for="uf-user-type">User type</label>
                <select wire:model="userType" id="uf-user-type" data-user-type-select
                    class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    @foreach(App\Models\User::USER_TYPES as $typeValue => $typeLabel)
                    <option value="{{ $typeValue }}">{{ $typeLabel }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-empower-muted">Empower admins only. Shown on the client's My Account › My Profile.</p>
                @error('userType') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            @endif

            @if($userId)
                <div class="sm:col-span-2">
                    <label class="inline-flex items-center gap-2 {{ $this->isEditingSelf() ? 'opacity-50 cursor-not-allowed' : '' }}">
                        <input wire:model="isActive" type="checkbox" @disabled($this->isEditingSelf())
                            class="rounded border-empower-border text-navy focus:ring-accent">
                        <span class="text-sm font-semibold text-[#173a59]">Active (can log in)</span>
                    </label>
                    @if($this->isEditingSelf())
                        <p class="mt-1 text-xs text-empower-muted">You can't deactivate your own account.</p>
                    @endif
                </div>
            @endif
        </div>

        <div class="mt-5 flex items-center justify-between">
            @if($userId && ! $this->isEditingSelf())
                <button type="button" x-on:click="confirmDeleteUser = true"
                    class="text-sm font-bold text-red-600 hover:underline">Delete User</button>
            @else
                <span></span>
            @endif

            <button wire:click="save" wire:target="save"
                class="inline-flex items-center gap-1 rounded-lg bg-[#2299dd] px-5 py-2 text-sm font-bold text-white hover:bg-[#087fa9] transition-colors"
                wire:loading.attr="disabled" wire:loading.class="opacity-70 cursor-not-allowed" wire:target="save">
                <span wire:loading.remove wire:target="save">{{ $userId ? 'Save Changes' : 'Create User' }} &rarr;</span>
                <span wire:loading.inline-flex wire:target="save" class="inline-flex items-center gap-1.5"><x-spinner class="h-3.5 w-3.5" /> Saving…</span>
            </button>
        </div>
    </div>

    @if($practiceId)
        <div class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5">
            <h2 class="text-lg font-semibold text-navy mb-4">Practice Profile</h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="sm:col-span-2">
                    <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Practice Name</label>
                    <input wire:model="practiceName" type="text"
                        class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    @error('practiceName') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div class="sm:col-span-2">
                    <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Address</label>
                    <input wire:model="practiceAddress" type="text"
                        class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    @error('practiceAddress') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Specialty</label>
                    <select wire:model="practiceSpecialty"
                        class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                        @if($practiceSpecialty !== '' && ! in_array($practiceSpecialty, Practice::SPECIALTIES, true))
                            <option value="{{ $practiceSpecialty }}">{{ $practiceSpecialty }}</option>
                        @endif
                        @foreach(Practice::SPECIALTIES as $s)
                            <option value="{{ $s }}">{{ $s }}</option>
                        @endforeach
                    </select>
                    @error('practiceSpecialty') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Billable Providers</label>
                    <input wire:model="practiceBillableProvidersCount" type="number" min="1" max="9999"
                        class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    @error('practiceBillableProvidersCount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>

                <div class="sm:col-span-2">
                    <label class="inline-flex items-center gap-2">
                        <input wire:model="practiceIsLocked" type="checkbox" class="rounded border-empower-border text-navy focus:ring-accent">
                        <span class="text-sm font-semibold text-[#173a59]">Profile locked (client can no longer edit their intake)</span>
                    </label>
                </div>
            </div>
        </div>

        <div class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5 space-y-5">
            <div>
                <h2 class="text-lg font-semibold text-navy mb-1">Compliance Team</h2>
                <p class="text-sm text-empower-muted">Captured on the Practice Intake wizard's Team screen — edit here for corrections or support requests.</p>
            </div>

            @foreach([
                ['prefix' => 'practiceComplianceOfficer', 'label' => 'Compliance Officer'],
                ['prefix' => 'practiceHipaaPrivacyOfficer', 'label' => 'HIPAA Privacy Officer'],
                ['prefix' => 'practiceHipaaSecurityOfficer', 'label' => 'HIPAA Security Officer'],
                ['prefix' => 'practiceReleaseOfInfoOfficer', 'label' => 'Release of Information Officer'],
            ] as $officer)
            <div class="border-t border-empower-border pt-4">
                <p class="text-sm font-semibold text-navy mb-2">{{ $officer['label'] }}</p>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <input wire:model="{{ $officer['prefix'] }}Name" type="text" placeholder="Name" maxlength="150"
                            pattern="[\p{L}\s.'\-]+" title="Letters, spaces, periods, apostrophes and hyphens only"
                            class="w-full rounded-xl border {{ $errors->has($officer['prefix'].'Name') ? 'border-red-400' : 'border-empower-border' }} bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                        @error($officer['prefix'].'Name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <input wire:model="{{ $officer['prefix'] }}Phone" type="tel" inputmode="tel" placeholder="Phone" maxlength="30"
                            pattern="[+]?[0-9\s().\-]{7,30}" title="A valid phone number"
                            x-on:input="$el.value = $el.value.replace(/[^0-9+()\-.\s]/g, '')"
                            class="w-full rounded-xl border {{ $errors->has($officer['prefix'].'Phone') ? 'border-red-400' : 'border-empower-border' }} bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                        @error($officer['prefix'].'Phone') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <input wire:model="{{ $officer['prefix'] }}Email" type="email" placeholder="Email" maxlength="150"
                            pattern="[^\s@]+@[^\s@]+\.[^\s@]+" title="Please include a domain extension, e.g. name@example.com"
                            class="w-full rounded-xl border {{ $errors->has($officer['prefix'].'Email') ? 'border-red-400' : 'border-empower-border' }} bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                        @error($officer['prefix'].'Email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>
            @endforeach

            <div class="border-t border-empower-border pt-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-semibold text-[#173a59] mb-1.5">IT Vendor</label>
                    <input wire:model="practiceItVendorName" type="text" maxlength="150"
                        class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    @error('practiceItVendorName') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Hotline posters needed</label>
                    <input wire:model="practiceHotlinePosterCount" type="number" min="0"
                        class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    @error('practiceHotlinePosterCount') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="border-t border-empower-border pt-4">
                <label class="inline-flex items-center gap-2 text-sm text-empower-text cursor-pointer mb-3">
                    <input type="checkbox" wire:model.live="practiceUsesEhcpHotline" class="rounded border-empower-border text-navy focus:ring-accent">
                    Uses Empower's shared compliance hotline instead of their own
                </label>
                @unless($practiceUsesEhcpHotline)
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Compliance hotline number</label>
                        <input wire:model="practiceComplianceHotlineNumber" type="text" maxlength="30"
                            class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                        @error('practiceComplianceHotlineNumber') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-sm font-semibold text-[#173a59] mb-1.5">Compliance hotline email</label>
                        <input wire:model="practiceComplianceHotlineEmail" type="email" maxlength="150"
                            pattern="[^\s@]+@[^\s@]+\.[^\s@]+" title="Please include a domain extension, e.g. name@example.com"
                            class="w-full rounded-xl border border-empower-border bg-page px-4 py-2.5 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                        @error('practiceComplianceHotlineEmail') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
                @endunless
            </div>

            <div class="border-t border-empower-border pt-4">
                <div class="flex items-center justify-between mb-2">
                    <p class="text-sm font-semibold text-[#173a59]">Compliance committee members</p>
                    <button type="button" wire:click="addCommitteeMember" class="text-xs font-bold text-[#0b9ed0] hover:underline">+ Add member</button>
                </div>
                @foreach($practiceCommitteeMembers as $i => $member)
                <div class="flex gap-2 mb-2">
                    <input wire:model="practiceCommitteeMembers.{{ $i }}.name" type="text" placeholder="Name"
                        class="flex-1 rounded-xl border border-empower-border bg-page px-4 py-2 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    <input wire:model="practiceCommitteeMembers.{{ $i }}.title" type="text" placeholder="Title"
                        class="flex-1 rounded-xl border border-empower-border bg-page px-4 py-2 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    <button type="button" wire:click="removeCommitteeMember({{ $i }})" class="text-xs font-bold text-red-600 hover:underline flex-shrink-0">Remove</button>
                </div>
                @endforeach
            </div>

            <div class="border-t border-empower-border pt-4">
                <div class="flex items-center justify-between mb-2">
                    <p class="text-sm font-semibold text-[#173a59]">Governing board members</p>
                    <button type="button" wire:click="addBoardMember" class="text-xs font-bold text-[#0b9ed0] hover:underline">+ Add member</button>
                </div>
                @foreach($practiceGoverningBoardMembers as $i => $member)
                <div class="flex gap-2 mb-2">
                    <input wire:model="practiceGoverningBoardMembers.{{ $i }}.name" type="text" placeholder="Name"
                        class="flex-1 rounded-xl border border-empower-border bg-page px-4 py-2 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    <input wire:model="practiceGoverningBoardMembers.{{ $i }}.title" type="text" placeholder="Title"
                        class="flex-1 rounded-xl border border-empower-border bg-page px-4 py-2 text-sm text-empower-text focus:outline-none focus:ring-2 focus:ring-accent focus:border-transparent transition">
                    <button type="button" wire:click="removeBoardMember({{ $i }})" class="text-xs font-bold text-red-600 hover:underline flex-shrink-0">Remove</button>
                </div>
                @endforeach
            </div>

            <div class="flex justify-end pt-2 border-t border-empower-border">
                <button wire:click="save" wire:target="save"
                    class="inline-flex items-center gap-1 rounded-lg bg-[#2299dd] px-5 py-2 text-sm font-bold text-white hover:bg-[#087fa9] transition-colors"
                    wire:loading.attr="disabled" wire:loading.class="opacity-70 cursor-not-allowed" wire:target="save">
                    <span wire:loading.remove wire:target="save">Save Changes &rarr;</span>
                    <span wire:loading.inline-flex wire:target="save" class="inline-flex items-center gap-1.5"><x-spinner class="h-3.5 w-3.5" /> Saving…</span>
                </button>
            </div>
        </div>

        @if($this->lmsMemberships->isNotEmpty())
        {{-- Empower LMS: the role and access this person has in each practice (LMS practice onboarding). --}}
        <div class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5" data-lms-roles>
            <h2 class="text-lg font-semibold text-navy mb-1">Empower LMS</h2>
            <p class="text-xs text-empower-muted mb-4">Their role and access in each practice on the LMS. Saving updates the LMS straight away: their rights in the practice, the courses for the new role, and their Practice role field. Courses from an earlier role are kept, so no training records are lost. Any waiting request from them is closed.</p>
            <div class="space-y-3">
                @foreach($this->lmsMemberships as $membership)
                <div wire:key="lms-membership-{{ $membership->id }}" class="rounded-xl border border-empower-border p-4" data-lms-membership="{{ $membership->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-2 mb-3">
                        <div>
                            <p class="text-sm font-semibold text-empower-text">{{ $membership->lmsPractice->name }} <span class="font-normal text-empower-muted">· {{ $membership->lmsPractice->company_code }}</span></p>
                            <p class="text-xs text-empower-muted">
                                {{ $membership->joined_at ? 'On the LMS since '.$membership->joined_at->format('M j, Y') : 'Not set up on the LMS yet (the change applies when they first open it)' }}
                                @if($membership->suspended_at) · <span class="font-semibold text-[#a53b3b]">Access ended</span>@endif
                            </p>
                        </div>
                        @if($membership->accessRequests->isNotEmpty())
                        <span class="rounded-full bg-[#fdf1d6] px-2.5 py-1 text-xs font-semibold text-[#8a5a00]">Asked for {{ Str::lower($membership->accessRequests->first()->access->label()) }}</span>
                        @endif
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-[1fr_1fr_auto] gap-3 items-end">
                        <label class="block">
                            <span class="block text-xs font-semibold text-[#31465b] mb-1">Role</span>
                            <select wire:model="lmsRoles.{{ $membership->id }}" class="w-full rounded-lg border border-empower-border bg-white px-3 py-2 text-sm">
                                @foreach(LmsRole::cases() as $option)
                                <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="block">
                            <span class="block text-xs font-semibold text-[#31465b] mb-1">Access</span>
                            <select wire:model="lmsAccess.{{ $membership->id }}" class="w-full rounded-lg border border-empower-border bg-white px-3 py-2 text-sm">
                                <option value="{{ LmsRole::MANAGER_USER }}">Learner</option>
                                <option value="{{ LmsRole::MANAGER_REPORTER }}">Training reports</option>
                                <option value="{{ LmsRole::MANAGER_COMPANY }}">Practice admin</option>
                            </select>
                        </label>
                        <button type="button" wire:click="saveLmsRole({{ $membership->id }})" wire:loading.attr="disabled" wire:target="saveLmsRole({{ $membership->id }})"
                            wire:confirm="Change this person's LMS role and access? The LMS is updated straight away."
                            class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-navy px-4 py-2 text-sm font-bold text-white hover:opacity-90 disabled:opacity-60">
                            <span wire:loading.remove wire:target="saveLmsRole({{ $membership->id }})">Save</span>
                            <span wire:loading.inline-flex wire:target="saveLmsRole({{ $membership->id }})" class="inline-flex items-center gap-1.5"><x-spinner class="h-3.5 w-3.5" /> Saving…</span>
                        </button>
                    </div>
                    @error("lmsRoles.{$membership->id}") <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                @endforeach
            </div>
        </div>
        @endif

        <div class="bg-white border border-empower-border rounded-[1.25rem] shadow-[0_18px_50px_rgba(10,32,55,0.08)] p-5">
            <h2 class="text-lg font-semibold text-navy mb-3">Practice Intake</h2>
            <div class="space-y-2">
                @forelse($this->orders as $order)
                <div class="flex items-center justify-between gap-3 py-2 border-b border-empower-border last:border-b-0">
                    <div>
                        <p class="text-sm font-semibold text-empower-text">{{ $order->package?->name ?? 'Package removed' }}</p>
                        <p class="text-xs text-empower-muted">
                            @if($order->intakeSubmission)
                                Status: {{ str_replace('_', ' ', ucfirst($order->intakeSubmission->status->value)) }}
                                @if($order->intakeSubmission->status->value === 'draft')
                                    &middot; Wizard screen: {{ $order->intakeSubmission->wizard_screen ?? 'documents' }}
                                @endif
                            @else
                                Incomplete (not opened yet)
                            @endif
                        </p>
                    </div>
                    @if($order->intakeSubmission)
                        <a href="{{ route('admin.submissions.show', $order->intakeSubmission) }}" wire:navigate class="text-xs font-bold text-[#0b9ed0] hover:underline flex-shrink-0">View &rarr;</a>
                    @endif
                </div>
                @empty
                <p class="text-sm text-empower-muted italic">No orders yet.</p>
                @endforelse
            </div>
        </div>

    @endif

    <div x-show="confirmDeleteUser" x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm px-4">
        <div class="w-full max-w-sm bg-white rounded-[1.25rem] shadow-xl p-6" x-on:click.outside="confirmDeleteUser = false">
            <h3 class="text-base font-semibold text-navy mb-2">Delete {{ $name }} ({{ $email }})?</h3>
            <p class="text-sm text-empower-muted mb-5">This permanently deletes their practice, orders, submissions, uploads, and generated documents. This cannot be undone.</p>
            <div class="flex justify-end gap-3">
                <button type="button" x-on:click="confirmDeleteUser = false"
                    class="rounded-lg border border-empower-border px-4 py-2 text-sm font-semibold text-empower-muted hover:bg-page transition-colors">
                    Cancel
                </button>
                <button type="button" wire:target="delete"
                    x-on:click="$wire.delete().then(() => confirmDeleteUser = false).catch(() => {})"
                    wire:loading.attr="disabled" wire:loading.class="opacity-70 cursor-not-allowed" wire:target="delete"
                    class="inline-flex items-center gap-1 rounded px-5 py-2 text-sm font-bold transition-colors bg-red-600 text-white hover:bg-red-700">
                    <span wire:loading.remove wire:target="delete">Delete</span>
                    <span wire:loading.inline-flex wire:target="delete" class="inline-flex items-center gap-1.5"><x-spinner class="h-3.5 w-3.5" /> Deleting…</span>
                </button>
            </div>
        </div>
    </div>
</div>
