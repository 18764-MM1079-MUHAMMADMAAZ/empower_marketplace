<?php

namespace App\Services;

use App\Enums\BillingCycle;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Everything an Order Form shows, worked out once, and the list of what every order form must show
 * but has no value for. One template serves every order: the fields below marked "required" make the
 * form impossible to generate when empty; the others are left out when they have no value.
 */
class OrderFormDetails
{
    public const SUPPORT_EMAIL = 'support@empowerhci.com';

    /** @return array<string, mixed> */
    public static function for(Order $order): array
    {
        $order->loadMissing(['package', 'user.practice']);

        $user = $order->user;
        $practice = $user?->practice;
        $cycle = $order->billing_cycle ?? BillingCycle::Annual;
        // Card orders store the address typed at checkout; partner-billed orders use the one the partner sent.
        $billing = $order->billing_address ?: ($practice?->billing_address ?: []);
        $billingLine = collect([$billing['address1'] ?? null, $billing['city'] ?? null, $billing['state'] ?? null, $billing['zip'] ?? null])->filter()->implode(', ');
        $billingAddress = trim(($billing['name'] ?? null ? $billing['name'].', ' : '').$billingLine);
        $source = match ($practice?->source_system) {
            'cch' => 'CareCloud',
            'talkehr' => 'talkEHR',
            default => 'Direct (Empower Marketplace)',
        };
        $partnerInvoice = match ($practice?->source_system) {
            'talkehr' => 'talkEHR',
            'cch' => 'CCH',
            default => null,
        };

        $unit = (float) ($order->package?->priceForCycle($cycle) ?? 0);
        $total = (float) ($order->original_price ?? $order->amount_paid ?? 0);
        // The practice's provider count when it still explains the stored price; otherwise worked back from
        // the price (the package's price or the practice's count may have changed since the order).
        $providers = (int) ($practice?->billable_providers_count ?? 0);
        $quantity = $providers > 0 && abs($unit * $providers - $total) < 0.01
            ? $providers
            : ($unit > 0 ? max(1, (int) round($total / $unit)) : 1);
        $discountAmount = (float) ($order->discount_amount ?? 0);
        $dueToday = (float) ($order->amount_paid ?? 0);
        $isTrial = $order->payment_status === PaymentStatus::Trialing;
        $period = $cycle === BillingCycle::Monthly ? 'month' : 'year';

        // A new direct client has no practice name or address yet when the order is placed (the intake asks
        // for them later), so the account is the client and the address is the one given at checkout.
        $address = filled($practice?->address) ? $practice->address : ($billingLine !== '' ? $billingLine : null);

        $termStart = $order->created_at;
        $renewal = $termStart?->copy()->addYear();

        $discount = null;

        if (filled($order->discount_code) && $discountAmount > 0) {
            $percent = (int) ($order->discount_percentage ?? 0);
            $discount = [
                'code' => $order->discount_code,
                'percent' => $percent > 0 ? $percent : null,
                'amount' => $discountAmount,
                // A percentage code lasts for the first 12-month term. A free trial is not a percentage.
                'note' => $percent > 0 && $termStart && $renewal ? [
                    'appliedOn' => $termStart,
                    'until' => $renewal->copy()->subDay(),
                    'standard' => $total,
                ] : null,
            ];
        }

        [$acceptance, $acceptanceRequired] = self::acceptance($order);

        $details = [
            'order' => $order,
            'practice' => $practice,
            'reference' => 'EM-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT),
            'createdOn' => $order->created_at,
            'clientName' => $user?->name,
            'clientEmail' => $user?->email,
            'supportEmail' => self::SUPPORT_EMAIL,
            'billTo' => filled($practice?->name) ? $practice->name : $user?->name,
            'address' => $address,
            'phone' => $practice?->main_phone ?: $practice?->phone,
            'specialty' => $practice?->specialty,
            'product' => $order->package?->name,
            'providers' => $practice?->billable_providers_count ?: $quantity,
            'source' => $source,
            'practiceId' => $order->external_practice_id ?: ($practice?->external_practice_id ?: $practice?->id),
            'subscribedBy' => $user ? $user->name.' ('.$user->email.')'.($user->is_practice_admin ? ', practice admin' : '') : null,
            'billingAddress' => $billingAddress !== '' ? $billingAddress : null,
            'paymentTerm' => self::paymentTerm($order, $practice),
            'cycleLabel' => $cycle === BillingCycle::Monthly ? 'Monthly' : 'Annual',
            'firstBilling' => $isTrial && $order->trial_ends_at
                ? 'After the free trial ends on '.$order->trial_ends_at->format('F j, Y')
                : 'On the order date, '.($order->paid_at ?? $order->created_at)?->format('F j, Y'),
            'initialTerm' => '12 Months (renews annually)',
            'termStart' => $termStart,
            'renewalDate' => $renewal,
            'comments' => filled($order->notes) ? $order->notes : null,
            'itemName' => ($order->package?->name ?? 'Compliance Package').' ('.$cycle->label().')',
            'quantity' => $quantity,
            'perUnit' => $unit > 0 ? $unit : $total,
            'lineTotal' => $total,
            'period' => $period,
            'isTrial' => $isTrial,
            'partnerInvoice' => $partnerInvoice,
            'totalCharged' => $isTrial ? $dueToday : ($partnerInvoice ? max(0, $total - $discountAmount) : $dueToday),
            'discount' => $discount,
            'acceptance' => $acceptance,
            'acceptanceRequired' => $acceptanceRequired,
        ];

        $details['missing'] = self::missing($details);

        return $details;
    }

    /** What every order form must show and has no value for. @return array<int, string> */
    public static function missingFor(Order $order): array
    {
        return self::for($order)['missing'];
    }

    /** @param  array<string, mixed>  $d
     *  @return array<int, string> */
    private static function missing(array $d): array
    {
        $required = [
            'Client name' => $d['clientName'],
            'Client email' => $d['clientEmail'],
            'Order created' => $d['createdOn'],
            'Bill-to Account' => $d['billTo'],
            'Practice Address' => $d['address'],
            'Core Product' => $d['product'],
            'Total Billable Providers' => $d['providers'],
            'Practice ID' => $d['practiceId'],
            'Subscribed By' => $d['subscribedBy'],
            'Term Start' => $d['termStart'],
            'Renewal Date' => $d['renewalDate'],
        ];

        $missing = array_keys(array_filter($required, fn ($value) => blank($value)));

        if ($d['acceptance'] === null && $d['acceptanceRequired']) {
            $missing[] = 'Acceptance';
        }

        return $missing;
    }

    /**
     * Who accepted the Terms for this order, and when. An order with no record of its own (a replacement
     * order, or one made by an admin) shows the client's earlier acceptance. Where there is none, the
     * form is blocked for a new client's first order placed after the cutoff, and says "not recorded
     * online" for everything older.
     *
     * @return array{0: array<string, mixed>|null, 1: bool} [acceptance, whether it is required]
     */
    private static function acceptance(Order $order): array
    {
        $source = $order->terms_accepted_at ? $order : Order::where('user_id', $order->user_id)
            ->whereNotNull('terms_accepted_at')->where('id', '<', $order->id)->orderBy('id')->first();

        if ($source) {
            $user = $order->user;

            return [[
                'name' => $source->terms_accepted_by_name ?: $user?->name,
                'title' => $source->terms_accepted_by_title ?: OrderTermsAcceptance::titleFor($user),
                'email' => $source->terms_accepted_by_email ?: $user?->email,
                'at' => $source->terms_accepted_at,
            ], false];
        }

        $cutoff = config('services.finance.acceptance_required_from');
        $firstOrder = ! Order::where('user_id', $order->user_id)->where('id', '<', $order->id)->exists();
        $required = $firstOrder && $cutoff && $order->created_at?->gte(Carbon::parse($cutoff)->startOfDay());

        return [null, (bool) $required];
    }

    private static function paymentTerm(Order $order, $practice): string
    {
        if ($practice?->source_system === 'talkehr') {
            return 'As per your talkEHR plan';
        }

        if ($practice?->source_system === 'cch') {
            return 'As per your CCH plan';
        }

        if ($practice?->preferred_billing_option) {
            return "Billed to the client's current form of payment: {$practice->preferred_billing_option}"
                .($practice->subscription_account_id ? " (account {$practice->subscription_account_id})" : '');
        }

        if ($order->card_last_four) {
            return "Billed to the client's current form of payment: card ending {$order->card_last_four}"
                .($order->card_expiry_month && $order->card_expiry_year ? ' (exp. '.str_pad((string) $order->card_expiry_month, 2, '0', STR_PAD_LEFT).'/'.$order->card_expiry_year.')' : '');
        }

        return 'Not specified';
    }
}
