<?php

namespace App\Models;

use App\Enums\SignupReminderStage;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['user_id', 'order_id', 'stage', 'reminder_number', 'sent_at'])]
class SignupReminder extends Model
{
    protected function casts(): array
    {
        return [
            'stage' => SignupReminderStage::class,
            'sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
