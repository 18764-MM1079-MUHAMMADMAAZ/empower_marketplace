<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A request to move an account to another package. The billing team makes the change and marks it done. */
#[Fillable(['account_id', 'requested_by', 'from_package_id', 'to_package_id', 'billing_cycle', 'effective', 'reason', 'note', 'status', 'resolved_by', 'resolved_at', 'change_type', 'effective_on', 'terms_version', 'terms_text', 'terms_accepted_at', 'terms_accepted_ip', 'terms_accepted_user_agent', 'admin_comment', 'decided_at', 'approvals_required'])]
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

    public function approvals(): HasMany
    {
        return $this->hasMany(PlanChangeApproval::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(PlanChangeRequestEvent::class)->latest('id');
    }

    /** The status as the approvers read it. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::PENDING => 'Pending approval',
            self::MORE_INFO => 'Info requested',
            self::APPROVED => 'Approved',
            self::DONE => $this->change_type ? 'Applied' : 'Done',
            self::REJECTED => 'Rejected',
            default => 'Cancelled',
        };
    }

    /** A pill colour for the status: [text, background]. */
    public function statusColors(): array
    {
        return match ($this->status) {
            self::PENDING => ['#7a4d00', '#fdf1d6'],
            self::MORE_INFO => ['#9f1f14', '#fce6e3'],
            self::APPROVED, self::DONE => ['#146c43', '#e3f4ea'],
            default => ['#5d6e7f', '#eef2f6'],
        };
    }

    /** "Dec 18, 2027 (renewal)" or "Jan 14, 2027 (subscription date)". */
    public function effectiveLabel(): string
    {
        if (! $this->effective_on) {
            return '—';
        }

        return $this->effective_on->format('M j, Y').($this->change_type === 'downgrade' ? ' (renewal)' : ' (subscription date)');
    }

    /** How many approvers must approve it (requests made before the approver list existed need one). */
    public function approvalsNeeded(): int
    {
        return max(1, (int) ($this->approvals_required ?? 1));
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
