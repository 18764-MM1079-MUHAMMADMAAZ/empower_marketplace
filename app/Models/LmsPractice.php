<?php

namespace App\Models;

use App\Enums\AccountStatus;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PackageTier;
use App\Jobs\SyncLmsPracticeName;
use App\Services\MoodleClient;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Empower LMS practice account (IOMAD company) per source + practice ID (v6 BR-01, BR-02).
 * The company code stored in IOMAD is how the LMS side recognises it (SR-02).
 */
#[Fillable([
    'source', 'external_practice_id', 'company_code', 'name', 'state', 'moodle_company_id', 'licensed_outside_marketplace',
    'admin_on_record_external_id', 'admin_on_record_name', 'admin_on_record_email',
    'admin_invite_sent_at', 'admin_invite_reminded_at', 'admin_escalated_at', 'suspended_at',
])]
class LmsPractice extends Model
{
    public const SOURCE_TALKEHR = 'talkehr';

    public const SOURCE_CARECLOUD = 'cch';

    /** Practices that signed up on Marketplace directly; their id is practices.id. */
    public const SOURCE_MARKETPLACE = 'marketplace';

    /** Company code prefix per source, e.g. TEHR-1011163. */
    private const CODE_PREFIXES = [
        self::SOURCE_TALKEHR => 'TEHR',
        self::SOURCE_CARECLOUD => 'CC',
        self::SOURCE_MARKETPLACE => 'MP',
    ];

    protected function casts(): array
    {
        return [
            'moodle_company_id' => 'integer',
            'licensed_outside_marketplace' => 'boolean',
            'admin_invite_sent_at' => 'datetime',
            'admin_invite_reminded_at' => 'datetime',
            'admin_escalated_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public static function companyCodeFor(string $source, string $externalPracticeId): string
    {
        return (self::CODE_PREFIXES[$source] ?? strtoupper($source)).'-'.$externalPracticeId;
    }

    /**
     * Which LMS practice a user is working in: the practice picked at sign-in (decision: users
     * with several practices join the one they picked), else their own practice record. A
     * practice signed up directly on Marketplace is identified by its Marketplace id.
     *
     * @param  array{id?: string|null, name?: string|null}|null  $activePractice  session('sso_active_practice')
     * @return array{source: string, external_practice_id: string, name: string, address: ?string}|null
     */
    public static function identityFor(User $user, ?array $activePractice = null): ?array
    {
        $practice = $user->practice;
        $source = in_array($practice?->source_system, [self::SOURCE_TALKEHR, self::SOURCE_CARECLOUD], true)
            ? $practice->source_system
            : null;

        $pickedId = filled($activePractice['id'] ?? null) ? (string) $activePractice['id'] : null;

        if ($source !== null && ($pickedId ?? $practice->external_practice_id) !== null) {
            $externalId = $pickedId ?? (string) $practice->external_practice_id;
            // Name and address are only known for the user's own practice record; another picked
            // practice comes with just its name.
            $isOwnPractice = $externalId === (string) $practice->external_practice_id;

            return [
                'source' => $source,
                'external_practice_id' => $externalId,
                'name' => $isOwnPractice && filled($practice->name) ? $practice->name : ($activePractice['name'] ?? $practice->name ?? 'Practice '.$externalId),
                'address' => $isOwnPractice ? $practice->address : null,
            ];
        }

        if ($practice === null) {
            return null;
        }

        return [
            'source' => self::SOURCE_MARKETPLACE,
            'external_practice_id' => (string) $practice->id,
            'name' => filled($practice->name) ? $practice->name : 'Practice '.$practice->id,
            'address' => $practice->address,
        ];
    }

    /**
     * The LMS practice record for the practice the user is working in, created on first use with
     * its company code and state (from the address, else the ZIP code: BR-07). Only Marketplace's
     * record; the IOMAD company is made by MoodleClient::ensureCompany().
     *
     * @param  array{id?: string|null, name?: string|null}|null  $activePractice
     */
    public static function resolveFor(User $user, ?array $activePractice = null): ?self
    {
        $identity = self::identityFor($user, $activePractice);

        if ($identity === null) {
            return null;
        }

        $practice = self::firstOrCreate(
            ['source' => $identity['source'], 'external_practice_id' => $identity['external_practice_id']],
            [
                'company_code' => self::companyCodeFor($identity['source'], $identity['external_practice_id']),
                'name' => $identity['name'],
                'state' => app(MoodleClient::class)->stateOf($identity['address']),
            ],
        );

        // The partner owns the practice's name: when it has changed there (the sign-in already saved
        // the new one), the LMS record follows, and so does its company in the LMS.
        if (! str_starts_with($identity['name'], 'Practice ')) {
            $practice->followPartnerName($identity['name']);
        }

        return $practice;
    }

    /** A partner practice's name changed at talkEHR / CareCloud: this record and its LMS company take the new name. */
    public function followPartnerName(?string $name): void
    {
        if ($this->source === self::SOURCE_MARKETPLACE || blank($name) || $this->name === $name) {
            return;
        }

        $this->update(['name' => $name]);
        SyncLmsPracticeName::dispatch($this->id);
    }

    /**
     * SR-10: saves the practice's admin on record from the admins talkEHR / CareCloud sent at
     * sign-in (the first one with an email), for the invite (BR-15) and the no-approval Admin
     * pick (BR-04). A practice that signed up on Marketplace keeps its owner instead.
     *
     * @param  array<int, array{user_name?: string, first_name?: string, last_name?: string, email?: string}>  $admins
     */
    public function rememberAdminOnRecord(array $admins): void
    {
        if ($this->source === self::SOURCE_MARKETPLACE) {
            return;
        }

        $admin = collect($admins)->first(fn ($admin) => is_array($admin) && filter_var($admin['email'] ?? null, FILTER_VALIDATE_EMAIL));

        if ($admin === null) {
            return;
        }

        $name = trim(($admin['first_name'] ?? '').' '.($admin['last_name'] ?? ''));

        $this->fill([
            'admin_on_record_email' => strtolower(trim($admin['email'])),
            'admin_on_record_name' => $name !== '' ? $name : null,
        ]);

        if ($this->isDirty()) {
            $this->save();
        }
    }

    /**
     * An admin suspended the practice's Marketplace account or set it to inactive: nobody in it may
     * use the LMS, whatever has been paid for.
     */
    public function accountIsBlocked(): bool
    {
        return self::accountBlockedFor($this->source, (string) $this->external_practice_id);
    }

    public static function accountBlockedFor(string $source, string $externalPracticeId): bool
    {
        // A Marketplace practice is known by its own id and may share an account with colleagues.
        $account = $source === self::SOURCE_MARKETPLACE
            ? Practice::find($externalPracticeId)?->account
            : Account::where('source', $source)->where('external_practice_id', $externalPracticeId)->first();

        return $account !== null && $account->status !== AccountStatus::Active;
    }

    /**
     * BR-10: whether the practice still has an LMS subscription: licensed outside Marketplace, or a live Professional, Advanced or
     * Complete order from an active user of the practice. Partner practices: any staff member's
     * order for this practice ID (one purchase covers everyone). A practice that signed up on
     * Marketplace: its owner's orders.
     */
    public function hasLivePurchase(): bool
    {
        // Already on the LMS before Marketplace sold it (Phase 5): billed elsewhere, never suspended for it.
        return $this->licensed_outside_marketplace || $this->hasMarketplacePurchase();
    }

    /** A live LMS order on Marketplace for this practice, whatever the outside-licence flag says. */
    public function hasMarketplacePurchase(): bool
    {
        $lmsSlugs = collect(PackageTier::cases())
            ->filter(fn (PackageTier $tier) => $tier->includesLmsAccess())
            ->map(fn (PackageTier $tier) => $tier->value)
            ->all();

        $orders = Order::query()
            ->whereIn('payment_status', Order::PAID_STATUSES)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNull('cancelled_at')
            ->whereHas('package', fn ($query) => $query->whereIn('slug', $lmsSlugs))
            ->whereHas('user', fn ($query) => $query->where('is_active', true));

        if ($this->source === self::SOURCE_MARKETPLACE) {
            return $orders->whereHas('user.practice', fn ($query) => $query->whereKey($this->external_practice_id))->exists();
        }

        return $orders
            ->whereHas('user.practice', fn ($query) => $query->where('source_system', $this->source))
            ->where(fn ($query) => $query
                ->where('external_practice_id', $this->external_practice_id)
                // Older orders without the practice ID: the buyer's own practice.
                ->orWhere(fn ($query) => $query->whereNull('external_practice_id')
                    ->whereHas('user.practice', fn ($practice) => $practice->where('external_practice_id', $this->external_practice_id))))
            ->exists();
    }

    /**
     * The LMS practices a change to this user (deactivated, deleted, an order changing) can affect:
     * the ones they joined, and the ones their orders pay for.
     *
     * @return Collection<int, self>
     */
    public static function affectedBy(User $user): Collection
    {
        $practice = $user->practice;
        $joined = self::whereIn('id', $user->lmsMemberships()->select('lms_practice_id'))->get();

        if ($practice === null) {
            return $joined;
        }

        $paidFor = in_array($practice->source_system, [self::SOURCE_TALKEHR, self::SOURCE_CARECLOUD], true)
            ? self::where('source', $practice->source_system)
                ->whereIn('external_practice_id', $user->orders()->whereNotNull('external_practice_id')->pluck('external_practice_id')
                    ->push($practice->external_practice_id)->filter()->map(fn ($id) => (string) $id)->unique()->values())
                ->get()
            : self::where('source', self::SOURCE_MARKETPLACE)->where('external_practice_id', (string) $practice->id)->get();

        return $joined->merge($paidFor)->unique('id')->values();
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(LmsMembership::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'lms_memberships')->withPivot(['role', 'manager_type', 'suspended_at'])->withTimestamps();
    }

    /** The practice has a working admin (BR-04: until then the admin on record joins without approval). */
    public function hasAdmin(): bool
    {
        return $this->memberships()
            ->where('manager_type', LmsRole::MANAGER_COMPANY)
            ->whereNull('suspended_at')
            ->exists();
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }
}
