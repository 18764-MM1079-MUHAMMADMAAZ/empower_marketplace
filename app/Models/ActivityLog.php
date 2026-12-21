<?php

namespace App\Models;

use Database\Factories\ActivityLogFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

#[Fillable([
    'user_id', 'actor_name', 'actor_email', 'order_id', 'subject_type', 'subject_id',
    'event_type', 'description', 'metadata', 'ip_address', 'user_agent',
])]
class ActivityLog extends Model
{
    /** @use HasFactory<ActivityLogFactory> */
    use HasFactory;

    /** The log is the evidence trail: the app never edits or removes an entry (the database enforces it too). */
    protected static function booted(): void
    {
        // Who did it stays on the row, so the entry still names them after the user is deleted.
        static::creating(function (self $log) {
            if ($log->user_id && $log->actor_name === null && self::storesActor() && ($actor = User::find($log->user_id))) {
                $log->actor_name = Str::limit((string) $actor->name, 255, '');
                $log->actor_email = Str::limit((string) $actor->email, 255, '');
            }
        });
        static::updating(fn () => throw new \LogicException('The activity log is append-only: entries cannot be edited.'));
        static::deleting(fn () => throw new \LogicException('The activity log is append-only: entries cannot be deleted.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * False until the migration that adds actor_name has run, so new code in front of an older
     * database still writes its log lines (and signs people in) instead of failing.
     */
    private static function storesActor(): bool
    {
        static $stores = null;

        return $stores ??= Schema::hasColumn('activity_logs', 'actor_name');
    }

    /** The person behind the entry: the live user, else the name saved on the row, else System. */
    public function actorLabel(): string
    {
        return $this->user?->name ?? (filled($this->actor_name) ? $this->actor_name.' (deleted user)' : 'System');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function record(
        string $eventType,
        string $description,
        ?User $user = null,
        ?Order $order = null,
        ?Model $subject = null,
        array $metadata = [],
    ): self {
        return self::create([
            'user_id' => $user?->id,
            'order_id' => $order?->id,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->id,
            'event_type' => $eventType,
            'description' => $description,
            'metadata' => $metadata ?: null,
            'ip_address' => request()->ip(),
            // The column is 255 characters and some browsers send more; a log line must never fail the action.
            'user_agent' => Str::limit((string) request()->userAgent(), 255, '') ?: null,
        ]);
    }
}
