<?php

namespace App\Models;

use App\Enums\LmsAccess;
use App\Enums\LmsAccessRequestStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A request for Admin or practice reports (v6 BR-05). It is decided by the practice admin, or by
 * the Empower team while the practice has no admin (BR-13); training never waits for it.
 */
#[Fillable(['lms_membership_id', 'access', 'status', 'decided_by', 'decided_at', 'decision_note'])]
class LmsAccessRequest extends Model
{
    protected function casts(): array
    {
        return [
            'access' => LmsAccess::class,
            'status' => LmsAccessRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(LmsMembership::class, 'lms_membership_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function isPending(): bool
    {
        return $this->status === LmsAccessRequestStatus::Pending;
    }
}
