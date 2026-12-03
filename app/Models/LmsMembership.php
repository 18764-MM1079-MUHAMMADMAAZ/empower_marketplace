<?php

namespace App\Models;

use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A user's place in one LMS practice: the role they picked and the rights actually applied. */
#[Fillable(['user_id', 'former_name', 'former_email', 'lms_practice_id', 'role', 'manager_type', 'joined_at', 'suspended_at'])]
class LmsMembership extends Model
{
    protected function casts(): array
    {
        return [
            'role' => LmsRole::class,
            'manager_type' => 'integer',
            'joined_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lmsPractice(): BelongsTo
    {
        return $this->belongsTo(LmsPractice::class);
    }

    public function accessRequests(): HasMany
    {
        return $this->hasMany(LmsAccessRequest::class);
    }

    public function pendingRequest(): ?LmsAccessRequest
    {
        return $this->accessRequests()->where('status', LmsAccessRequestStatus::Pending)->latest()->first();
    }

    public function isPracticeAdmin(): bool
    {
        return $this->manager_type === LmsRole::MANAGER_COMPANY && $this->suspended_at === null;
    }

    /** The person's name, kept after they were deleted on Marketplace (BR-11). */
    public function displayName(): string
    {
        return $this->user?->name ?? $this->former_name ?? 'Removed user';
    }

    public function displayEmail(): ?string
    {
        return $this->user?->email ?? $this->former_email;
    }
}
