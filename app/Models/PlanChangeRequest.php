<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request to move an account to another package. The billing team makes the change and marks it done. */
#[Fillable(['account_id', 'requested_by', 'from_package_id', 'to_package_id', 'billing_cycle', 'effective', 'reason', 'note', 'status', 'resolved_by', 'resolved_at', 'change_type', 'effective_on', 'terms_version', 'terms_text', 'terms_accepted_at', 'terms_accepted_ip', 'terms_accepted_user_agent', 'admin_comment', 'decided_at'])]
class PlanChangeRequest extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    /** The Empower team's answers, shown to the client on the Plan card. */
    public const APPROVED = 'approved';

    public const MORE_INFO = 'more_info';

    public const REJECTED = 'rejected';

    /** Reasons offered on the form (the last one needs a note). */
    public const REASONS = ['Practice request', 'More providers joined', 'Fewer providers', 'Needs more compliance coverage', 'Cost', 'Billing correction', 'Other'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'effective_on' => 'date', 'terms_accepted_at' => 'datetime', 'decided_at' => 'datetime'];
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

    /** Approved by the Empower team and waiting for its start date. */
    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** Waiting for the Empower team, or for the client to answer its question: only one such request per account. */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::PENDING, self::MORE_INFO], true);
    }
}
