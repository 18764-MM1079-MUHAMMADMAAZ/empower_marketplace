<?php

namespace App\Models;

use App\Enums\AccountStatus;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * One practice and everyone who works in it. talkEHR / CareCloud accounts are keyed on the
 * partner's practice id; a practice that signed up on Marketplace is its own account. The
 * practice rows (one per user) point here through practices.account_id.
 */
#[Fillable([
    'pid', 'source', 'external_practice_id', 'name',
    'status', 'status_reason', 'status_note', 'status_changed_at', 'status_changed_by',
    'intake_closed_at', 'intake_closed_by',
    'reminder_window_days', 'reminder_every_days', 'reminder_after_every_days',
])]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    /** The domains an account can come from, as the admin lists them (source => label). */
    public const DOMAINS = [
        LmsPractice::SOURCE_TALKEHR => 'talkEHR',
        LmsPractice::SOURCE_CARECLOUD => 'CareCloud',
        LmsPractice::SOURCE_MARKETPLACE => 'Marketplace',
    ];

    protected function casts(): array
    {
        return [
            'status' => AccountStatus::class,
            'status_changed_at' => 'datetime',
            'intake_closed_at' => 'datetime',
        ];
    }

    public function practices(): HasMany
    {
        return $this->hasMany(Practice::class);
    }

    /** Everyone in the account (each user has one practice row, which points here). */
    public function users(): HasManyThrough
    {
        return $this->hasManyThrough(User::class, Practice::class, 'account_id', 'id', 'id', 'user_id');
    }

    public function statusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }

    /**
     * The account's orders. A talkEHR / CareCloud practice owns the orders placed for its partner
     * practice id, whichever staff member placed them; an order with no practice id belongs to its
     * buyer's account. A Marketplace account owns its users' orders.
     *
     * @return Builder<Order>
     */
    public function orders(): Builder
    {
        $userIds = $this->practices()->select('user_id');

        return Order::query()->where(function (Builder $query) use ($userIds) {
            $query->where(fn (Builder $q) => $q->whereIn('user_id', $userIds)->whereNull('external_practice_id'));

            if ($this->isPartner() && filled($this->external_practice_id)) {
                // The same id can exist at both partners, so the order must also come from this
                // account's partner: its buyer's practice carries the partner name.
                $query->orWhere(fn (Builder $q) => $q
                    ->where('external_practice_id', $this->external_practice_id)
                    ->whereHas('user.practice', fn (Builder $practice) => $practice->where('source_system', $this->source)));
            } else {
                $query->orWhereIn('user_id', $userIds);
            }
        });
    }

    /** talkEHR or CareCloud (arrives by SSO), as opposed to a direct Marketplace sign-up. */
    public function isPartner(): bool
    {
        return $this->source !== LmsPractice::SOURCE_MARKETPLACE;
    }

    public function domainLabel(): string
    {
        return self::DOMAINS[$this->source] ?? $this->source;
    }

    /**
     * The practice ID the admin screens show: for a CareCloud practice it is the business entity
     * code (BE ID, e.g. 4080) once CareCloud has sent one, otherwise the account's own pid.
     */
    public function displayPid(): string
    {
        if ($this->source === LmsPractice::SOURCE_CARECLOUD) {
            $beId = $this->practices->whereNotNull('be_id')->first()?->be_id;

            if ($beId !== null) {
                return (string) $beId;
            }
        }

        return (string) $this->pid;
    }

    /** The practice's name, or its practice ID until the practice has named itself. */
    public function displayName(): string
    {
        return filled($this->name) ? $this->name : "Practice {$this->pid}";
    }

    public function isActive(): bool
    {
        return $this->status === AccountStatus::Active;
    }
}
