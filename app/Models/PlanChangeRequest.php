<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to move an account to another package. The billing team makes the change and marks it done. */
#[Fillable(['account_id', 'requested_by', 'from_package_id', 'to_package_id', 'billing_cycle', 'effective', 'reason', 'note', 'status', 'resolved_by', 'resolved_at'])]
class PlanChangeRequest extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    /** Reasons offered on the form (the last one needs a note). */
    public const REASONS = ['Practice request', 'More providers joined', 'Fewer providers', 'Needs more compliance coverage', 'Cost', 'Billing correction', 'Other'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'from_package_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'to_package_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
