<?php

namespace App\Models;

use App\Casts\EncryptedWhenStored;
use App\Services\AccountResolver;
use Database\Factories\PracticeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id', 'name', 'logo_path', 'address',
    'specialty', 'billable_providers_count', 'scheduled_billable_providers',
    'is_profile_locked', 'locked_at',
    'compliance_officer_name', 'compliance_officer_phone', 'compliance_officer_email',
    'hipaa_privacy_officer_name', 'hipaa_privacy_officer_phone', 'hipaa_privacy_officer_email',
    'hipaa_security_officer_name', 'hipaa_security_officer_phone', 'hipaa_security_officer_email',
    'release_of_info_officer_name', 'release_of_info_officer_phone', 'release_of_info_officer_email',
    'it_vendor_name', 'compliance_hotline_number', 'compliance_hotline_email',
    'uses_ehcp_hotline', 'hotline_poster_count',
    'compliance_committee_members', 'compliance_governing_board_members',
    'legal_practice_name', 'dba_name', 'other_entities', 'main_phone', 'main_email', 'practice_locations',
    'it_mode', 'it_contact_name', 'it_contact_phone', 'it_contact_email',
    'committee_none', 'board_mode', 'dashboard_next_steps',
    'source_system', 'external_practice_id', 'phone', 'subscription_account_id', 'preferred_billing_option', 'account_status',
    'practice_type', 'npi_number', 'tax_id', 'fax', 'partner_plan', 'account_id',
    'be_id', 'be_parent_id', 'be_is_child', 'be_has_child', 'billing_address', 'provider_code',
])]
class Practice extends Model
{
    /** @use HasFactory<PracticeFactory> */
    use HasFactory;

    /** The shared Empower Compliance Hotline (public/compliance hotline poster_empower.pdf), used by
     *  practices that chose "Use the Empower compliance hotline" (uses_ehcp_hotline). */
    public const EMPOWER_HOTLINE_PHONE = '(877) 204-7634';

    public const EMPOWER_HOTLINE_EMAIL = 'empowerhcp@compliancehotline.com';

    public const SPECIALTIES = [
        'General Practice', 'Family Medicine', 'Internal Medicine', 'Pediatrics', 'Cardiology',
        'Orthopedics', 'Dermatology', 'OB/GYN', 'Behavioral Health', 'Gastroenterology',
        'Neurology', 'Oncology', 'Ophthalmology', 'Otolaryngology (ENT)', 'Pain Management',
        'Physical Therapy', 'Podiatry', 'Pulmonology', 'Radiology', 'Rheumatology', 'Urgent Care',
        'Urology', 'Multi-specialty', 'Other',
    ];

    /** A specialty from the partner, matched case-insensitively to our list where possible and
     *  otherwise kept as typed (so nothing the partner sends is lost). */
    public static function normalizeSpecialty(?string $specialty): ?string
    {
        $specialty = trim((string) $specialty);

        if ($specialty === '') {
            return null;
        }

        foreach (self::SPECIALTIES as $known) {
            if (strcasecmp($known, $specialty) === 0) {
                return $known;
            }
        }

        return mb_substr($specialty, 0, 100);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_profile_locked' => 'boolean',
            'tax_id' => EncryptedWhenStored::class,
            'account_status' => 'boolean',
            'be_id' => 'integer',
            'be_parent_id' => 'integer',
            'be_is_child' => 'boolean',
            'be_has_child' => 'boolean',
            'billing_address' => 'array',
            'locked_at' => 'datetime',
            'billable_providers_count' => 'integer',
            'scheduled_billable_providers' => 'integer',
            'uses_ehcp_hotline' => 'boolean',
            'hotline_poster_count' => 'integer',
            'compliance_committee_members' => 'array',
            'compliance_governing_board_members' => 'array',
            'practice_locations' => 'array',
            'committee_none' => 'boolean',
            'dashboard_next_steps' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The Accounts & Users account this practice row belongs to (set by AccountResolver). */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function oshaLocations(): HasMany
    {
        return $this->hasMany(OshaLocation::class)->orderBy('sort_order');
    }

    /** The partner's plan as shown to people, e.g. "Premium (talkEHR plan)"; null when none was sent. */
    public function partnerPlanLabel(): ?string
    {
        if (blank($this->partner_plan)) {
            return null;
        }

        $source = match ($this->source_system) {
            'talkehr' => 'talkEHR',
            'cch' => 'CCH',
            default => null,
        };

        $plan = self::planDisplayName($this->partner_plan);

        return $source ? "{$plan} ({$source} plan)" : $plan;
    }

    /** talkEHR sends its plans in capitals (TALK ULTIMATE); people read "Talk Ultimate", "Talk CSP". Mixed-case text is left alone. */
    public static function planDisplayName(string $plan): string
    {
        $plan = trim($plan);

        if ($plan !== mb_strtoupper($plan)) {
            return $plan;
        }

        return collect(preg_split('/\\s+/', $plan))->map(fn (string $w) => mb_strlen($w) <= 3 ? $w : mb_convert_case($w, MB_CASE_TITLE))->implode(' ');
    }

    /** The details talkEHR / CareCloud own, as My Account's Practice Information shows them. */
    public const PARTNER_FIELDS = [
        'name' => 'Practice name', 'address' => 'Address', 'phone' => 'Phone', 'main_email' => 'Email',
        'tax_id' => 'Tax ID (EIN)', 'fax' => 'Fax', 'practice_type' => 'Practice type', 'partner_plan' => 'Plan',
    ];

    /**
     * True when this is a CareCloud / talkEHR practice and the field already has a value (sent by the
     * partner or saved by the client): the client sees it read-only. A field with nothing in it (null,
     * blank, or a provider count of 0) stays editable until it is filled; after that it is locked too.
     * $field is the practices column: name, address, dba_name, specialty, billable_providers_count,
     * phone, main_phone or main_email.
     */
    public function isPartnerLocked(string $field): bool
    {
        return in_array($this->source_system, ['cch', 'talkehr'], true)
            && self::hasValue($this->{$field});
    }

    /** Whether a value is filled in: not null, blank or 0. */
    private static function hasValue(mixed $value): bool
    {
        return filled($value) && ! (is_numeric($value) && (float) $value === 0.0);
    }

    /** @return array<string, mixed> the partner-owned details now, to compare after a sync */
    public function partnerFieldValues(): array
    {
        return $this->only(array_keys(self::PARTNER_FIELDS));
    }

    /** Writes what a sync changed (old → new) to the Activity Log; nothing when nothing changed. */
    public function recordPartnerChanges(array $before, string $partner): void
    {
        $changes = [];

        foreach (self::PARTNER_FIELDS as $field => $label) {
            if ($before[$field] !== $this->{$field}) {
                $changes[$label] = ['old' => $before[$field], 'new' => $this->{$field}];
            }
        }

        if ($changes === []) {
            return;
        }

        ActivityLog::record(
            'practice.partner_synced',
            "{$partner} updated Practice Information: ".collect($changes)->map(fn ($c, $label) => "{$label}: ".($c['old'] ?: '—').' → '.($c['new'] ?: '—'))->implode('; '),
            user: $this->user,
            metadata: ['changes' => $changes],
        );
    }

    protected static function booted(): void
    {
        // Every practice row belongs to an account; saving one (new, or its partner id changed) files it.
        static::saved(function (Practice $practice) {
            if ($practice->wasRecentlyCreated || $practice->account_id === null || $practice->wasChanged(['source_system', 'external_practice_id', 'name', 'legal_practice_name'])) {
                app(AccountResolver::class)->sync($practice);
            }
        });

        static::updated(function (Practice $practice) {
            if (! $practice->getOriginal('is_profile_locked')) {
                return;
            }

            // Only details the generated documents actually contain. The provider count is left out:
            // no template uses it, and it changes without any edit (talkEHR refreshes it at every
            // sign-in, checkout saves it), which flagged unchanged documents as outdated.
            if (! $practice->wasChanged(['name', 'legal_practice_name', 'logo_path', 'address', 'specialty', 'tax_id', 'phone', 'main_phone'])) {
                return;
            }

            $orderIds = $practice->user->orders()->pluck('id');

            GeneratedDocument::whereIn('order_id', $orderIds)
                ->flaggableOnDetailChange()
                ->update(['is_stale' => true, 'stale_reason' => 'practice_profile_updated']);
        });
    }

    /**
     * The other locations as clean lines. Stored as a list by the intake wizard; older rows saved
     * by the account form hold one text block, so both shapes are read.
     *
     * @return array<int, string>
     */
    public function locationsList(): array
    {
        $value = $this->practice_locations;
        $lines = is_array($value) ? $value : preg_split('/?
/', (string) $value);

        return collect($lines)->filter(fn ($line) => is_scalar($line))->map(fn ($line) => trim((string) $line))->filter()->values()->all();
    }

    /** One location per line of text, as typed in the account form, to the stored list (null when empty). */
    public static function parseLocations(?string $text): ?array
    {
        $lines = collect(preg_split('/?
/', (string) $text))->map(fn ($line) => trim($line))->filter()->values()->all();

        return $lines ?: null;
    }

    /** Compliance team roles filled in (four officers plus the IT vendor), out of 5. */
    public function complianceTeamCount(): int
    {
        return collect(['compliance_officer', 'hipaa_privacy_officer', 'hipaa_security_officer', 'release_of_info_officer'])
            ->filter(fn ($k) => filled($this->{$k.'_name'}))->count() + (filled($this->it_vendor_name) ? 1 : 0);
    }
}
