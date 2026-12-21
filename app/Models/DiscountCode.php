<?php

namespace App\Models;

use App\Enums\DiscountType;
use Database\Factories\DiscountCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'code', 'source', 'type', 'percentage', 'trial_days', 'starts_at', 'expires_at',
    'max_uses', 'used_count', 'is_active',
])]
class DiscountCode extends Model
{
    /** @use HasFactory<DiscountCodeFactory> */
    use HasFactory;

    /** The domain a customer belongs to: talkEHR / CareCloud by their practice's source, otherwise Marketplace. */
    public static function domainFor(?User $user): string
    {
        $source = $user?->practice?->source_system;

        return in_array($source, [LmsPractice::SOURCE_TALKEHR, LmsPractice::SOURCE_CARECLOUD], true)
            ? $source
            : LmsPractice::SOURCE_MARKETPLACE;
    }

    public function domainLabel(): string
    {
        return Account::DOMAINS[$this->source] ?? $this->source;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => DiscountType::class,
            'percentage' => 'integer',
            'trial_days' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'max_uses' => 'integer',
            'used_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * "Expires On" is a whole day: the code still works on that date and stops when it ends.
     * (The admin form saves a date only, i.e. midnight at the start of the day, which used to
     * expire codes a day early.)
     */
    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->copy()->endOfDay()->isPast();
    }

    /** "Valid From" is a whole day too: the code works from the start of that date (app timezone). */
    public function hasNotStarted(): bool
    {
        return $this->starts_at !== null && $this->starts_at->copy()->startOfDay()->isFuture();
    }

    /**
     * Takes one use of the code. A single UPDATE that only matches while a use is left, so it is safe
     * when two checkouts run at the same moment. False means the limit was reached in the meantime.
     */
    public function claimUse(): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'))
            ->increment('used_count');

        $this->refresh();

        return $claimed > 0;
    }

    public function hasReachedUsageLimit(): bool
    {
        return $this->max_uses !== null && $this->used_count >= $this->max_uses;
    }

    public function isCurrentlyValid(): bool
    {
        return $this->is_active
            && ! $this->isExpired()
            && ! $this->hasReachedUsageLimit()
            && ! $this->hasNotStarted();
    }
}
