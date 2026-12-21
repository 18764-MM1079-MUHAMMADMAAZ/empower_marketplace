<?php

namespace App\Services;

use App\Enums\PackageTier;
use App\Models\Order;
use App\Models\Package;
use Illuminate\Support\Carbon;

/**
 * What a client is told, and agrees to, when asking for a different package: whether it is an upgrade or a
 * downgrade, when it would start, what it costs, which services move, and the wording of the terms. Nothing
 * here changes a plan: the Empower team approves every request.
 */
class PlanChangeTerms
{
    /** Bumped whenever the wording below changes; saved with each agreement. */
    public const VERSION = 'v1';

    public const UPGRADE = 'upgrade';

    public const DOWNGRADE = 'downgrade';

    private const RANK = ['essential' => 0, 'professional' => 1, 'advanced' => 2, 'complete' => 3];

    /** @return 'upgrade'|'downgrade'|null null when it is the same package */
    public static function type(?Package $from, Package $to): ?string
    {
        $a = self::RANK[$from?->slug] ?? null;
        $b = self::RANK[$to->slug] ?? null;

        if ($a === null || $b === null || $a === $b) {
            return null;
        }

        return $b > $a ? self::UPGRADE : self::DOWNGRADE;
    }

    /** The date the 12-month term ends and renews: a year after the subscription started. */
    public static function renewalDate(Order $order): Carbon
    {
        return self::subscribedOn($order)->addYearNoOverflow();
    }

    /**
     * The next monthly subscription date: the day of the month the client subscribed, or the last day of a
     * shorter month, on the first such day after today.
     */
    public static function nextSubscriptionDate(Order $order, ?Carbon $today = null): Carbon
    {
        $today = ($today ?? now(config('app.timezone')))->copy()->startOfDay();
        $day = self::subscribedOn($order)->day;

        $inMonth = fn (Carbon $month) => $month->copy()->startOfMonth()->day(min($day, $month->daysInMonth));
        $date = $inMonth($today);

        return $date->gt($today) ? $date : $inMonth($today->copy()->startOfMonth()->addMonthNoOverflow());
    }

    /** When an approved change would start: a downgrade at renewal, an upgrade on the next monthly date. */
    public static function effectiveOn(string $type, Order $order): Carbon
    {
        return $type === self::DOWNGRADE ? self::renewalDate($order) : self::nextSubscriptionDate($order);
    }

    private static function subscribedOn(Order $order): Carbon
    {
        return $order->created_at->copy()->timezone(config('app.timezone'))->startOfDay();
    }

    /** Price per provider per month, or null for a package sold by quote. */
    public static function monthlyPrice(Package $package): ?float
    {
        if (PackageTier::tryFrom($package->slug)?->isCustomQuote()) {
            return null;
        }

        $monthly = $package->monthly_price !== null ? (float) $package->monthly_price : (float) $package->annual_price / 12;

        return $monthly > 0 ? $monthly : null;
    }

    /**
     * The services of a package, as listed on the Compare packages page (config/package_features.php): what
     * Empower does (each tier holds the ones below it) and what the practice provides.
     *
     * @return array{empower: array<int, string>, practice: array<int, string>}
     */
    public static function services(Package $package): array
    {
        $config = config('package_features');
        $order = array_keys(self::RANK);
        $upTo = array_search($package->slug, $order, true);

        if ($upTo === false) {
            return ['empower' => $package->includedServices(), 'practice' => []];
        }

        $empower = [];

        foreach (array_slice($order, 0, $upTo + 1) as $slug) {
            foreach ($config[$slug]['provides']['items'] ?? [] as $item) {
                $empower[] = self::clean($item);
            }
        }

        return [
            'empower' => array_values(array_unique($empower)),
            'practice' => array_map(self::clean(...), $config[$package->slug]['second']['items'] ?? []),
        ];
    }

    /**
     * How each service changes for the client moving from one package to another.
     *
     * @return array{empower: array<int, array{label: string, state: string}>, practice: array<int, array{label: string, state: string}>}
     */
    public static function compare(?Package $from, Package $to): array
    {
        $now = $from ? self::services($from) : ['empower' => [], 'practice' => []];
        $next = self::services($to);

        $empower = array_map(fn (string $s) => ['label' => $s, 'state' => in_array($s, $now['empower'], true) ? 'included' : 'added'], $next['empower']);

        // A service Empower did that is neither Empower's nor the practice's any more is gone.
        foreach ($now['empower'] as $s) {
            if (! in_array($s, $next['empower'], true) && ! in_array($s, $next['practice'], true)) {
                $empower[] = ['label' => $s, 'state' => 'removed'];
            }
        }

        $practice = array_map(fn (string $s) => ['label' => $s, 'state' => match (true) {
            in_array($s, $now['empower'], true) => 'moves',
            in_array($s, $now['practice'], true) => 'stays',
            default => 'new',
        }], $next['practice']);

        return compact('empower', 'practice');
    }

    /** The wording shown in the confirmation popup, and saved with the agreement. */
    public static function text(string $type, string $from, string $to, Carbon $effectiveOn, Carbon $renewal): string
    {
        $date = $effectiveOn->format('M j, Y');

        if ($type === self::DOWNGRADE) {
            return "You are requesting to downgrade from {$from} to {$to}. Your subscription is an annual (12-month) term and fees for the current term cannot be cancelled. "
                ."If the Empower team approves this request, you will keep {$from} and all its features until your renewal date, {$date}. "
                ."{$to} and its lower price start on {$date}. No refund or credit is given for the rest of the current term.";
        }

        return "You are requesting to upgrade from {$from} to {$to}. If the Empower team approves this request, {$to} and its price start on {$date}. "
            ."Until then you keep {$from} and its price. Your renewal date does not change ({$renewal->format('M j, Y')}).";
    }

    private static function clean(string $item): string
    {
        $item = trim(preg_replace('/[\x{2020}\x{2021}\x{00B9}\x{00B2}\x{00B3}]/u', '', $item));
        $item = str_replace('encounters/provider', 'encounters per provider', $item);

        return $item === 'HIPAA Privacy & Security' ? 'HIPAA Privacy & Security Policies' : $item;
    }
}
