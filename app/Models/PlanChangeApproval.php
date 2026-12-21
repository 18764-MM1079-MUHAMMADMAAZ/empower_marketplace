<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['plan_change_request_id', 'user_id', 'comment'])]
class PlanChangeApproval extends Model
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
