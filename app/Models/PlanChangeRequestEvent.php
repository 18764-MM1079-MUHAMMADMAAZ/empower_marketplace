<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line in a plan change request's history. */
#[Fillable(['plan_change_request_id', 'user_id', 'kind', 'message'])]
class PlanChangeRequestEvent extends Model
{
    public const UPDATED_AT = null;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Who did it: the person's name, or System for the automatic steps. */
    public function actor(): string
    {
        return $this->user?->name ?? 'System';
    }
}
