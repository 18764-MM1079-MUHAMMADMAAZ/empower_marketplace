<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staff admin who may decide on plan change requests. */
#[Fillable(['user_id', 'added_by'])]
class PlanChangeApprover extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
