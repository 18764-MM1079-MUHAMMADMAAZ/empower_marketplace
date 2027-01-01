<?php

namespace App\Models;

use App\Enums\CallSlot;
use App\Enums\SpecialistCallStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[Fillable([
    'user_id', 'order_id', 'first_name', 'last_name', 'phone', 'call_date', 'call_slot',
    'second_call_date', 'second_call_slot', 'topic', 'notes', 'status',
])]
class SpecialistCallRequest extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SpecialistCallStatus::class,
            'call_date' => 'date:Y-m-d',
            'call_slot' => CallSlot::class,
            'second_call_date' => 'date:Y-m-d',
            'second_call_slot' => CallSlot::class,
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

    /** The name given on the form, or the account's on requests made before the form asked for one. */
    public function callerName(): string
    {
        return trim("{$this->first_name} {$this->last_name}") ?: ($this->user?->name ?? 'Unknown');
    }

    /** "Mon, Jan 4, 2027, 8:00–10:30 AM ET", or null on requests made before the form asked. */
    public function callTime(): ?string
    {
        return self::describeTime($this->call_date, $this->call_slot);
    }

    public function secondCallTime(): ?string
    {
        return self::describeTime($this->second_call_date, $this->second_call_slot);
    }

    private static function describeTime(?Carbon $date, ?CallSlot $slot): ?string
    {
        return $date && $slot ? $date->format('D, M j, Y').', '.$slot->hours() : null;
    }
}
