<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;

/** One time a person opened the Empower LMS from the Marketplace (or was stopped from doing so). */
#[Fillable(['user_id', 'occurred_at', 'source', 'device', 'successful'])]
class LmsSignin extends Model
{
    public $timestamps = false;

    public const FROM_MARKETPLACE = 'Marketplace, Go to LMS';

    public const FROM_LMS = 'LMS sign-in page';

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'successful' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function record(User $user, string $source, bool $successful, ?Request $request = null): self
    {
        return self::create([
            'user_id' => $user->id,
            'occurred_at' => now(),
            'source' => $source,
            'device' => self::device((string) $request?->userAgent()),
            'successful' => $successful,
        ]);
    }

    /** "Chrome on Windows" from a user agent, good enough for a log. */
    public static function device(string $agent): ?string
    {
        if ($agent === '') {
            return null;
        }

        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $os ? "{$browser} on {$os}" : $browser;
    }
}
