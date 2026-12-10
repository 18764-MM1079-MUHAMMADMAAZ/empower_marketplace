<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One intake email sent to one person: the invitation, a reminder, or a review result. */
#[Fillable(['user_id', 'account_id', 'kind', 'category', 'subject', 'sent_at'])]
class IntakeEmail extends Model
{
    public const INVITATION = 'Invitation';

    public const REMINDER = 'Reminder';

    public const SENT_BACK = 'Intake sent back';

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
