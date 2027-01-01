<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Carbon;

/** Admin-editable options for the client "Talk to a specialist" booking dialog, stored in the
 *  settings table with these defaults used until an admin saves something. */
class SpecialistCallSettings
{
    public const DEFAULT_TOPICS = [
        'A question in the intake',
        'Choosing the right package',
        'Pricing or billing',
        'Something else',
    ];

    /** Shown until the real number is entered in the admin dashboard's call settings. */
    public const DIRECT_LINE_PLACEHOLDER = '(XXX) XXX-XXXX';

    private const TIMEZONE = 'America/New_York';

    private const DAYS_AHEAD = 90;

    public static function enabled(): bool
    {
        return Setting::read('calls_enabled') !== '0';
    }

    /** @return array<int, string> */
    public static function topics(): array
    {
        return self::list('call_topics', self::DEFAULT_TOPICS);
    }

    /** The number clients can call themselves, and leave a voicemail on. */
    public static function directLine(): string
    {
        return Setting::read('call_direct_line') ?: self::DIRECT_LINE_PLACEHOLDER;
    }

    public static function today(): Carbon
    {
        return Carbon::today(self::TIMEZONE);
    }

    /** The next weekday after today: the specialists need a day's notice. */
    public static function firstDate(): Carbon
    {
        return self::today()->nextWeekday();
    }

    public static function lastDate(): Carbon
    {
        return self::today()->addDays(self::DAYS_AHEAD);
    }

    /** Whether a call can be booked on this "Y-m-d" date: a weekday after today, within the next 90 days. */
    public static function isBookable(string $date): bool
    {
        return Carbon::hasFormat($date, 'Y-m-d')
            && $date >= self::firstDate()->toDateString()
            && $date <= self::lastDate()->toDateString()
            && Carbon::parse($date)->isWeekday();
    }

    /**
     * @param  array<int, string>  $default
     * @return array<int, string>
     */
    private static function list(string $key, array $default): array
    {
        $decoded = json_decode(Setting::read($key) ?? '', true);

        return is_array($decoded) && $decoded !== [] ? array_values($decoded) : $default;
    }
}
