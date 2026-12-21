<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Payments that need a person to look at them in Clover: logged at critical level, written to the
 * activity log and sent to every active admin's notification bell. Never throws, because it is
 * called at moments when money may already have moved.
 */
class PaymentAlerts
{
    /** A charge was sent and no answer came back, so the card may or may not have been charged. */
    public static function outcomeUnknown(float $amount, string $who, string $what, ?Order $order = null): void
    {
        self::raise(
            'payment.outcome_unknown',
            'Payment needs checking',
            'A charge of $'.number_format($amount, 2)." for {$who} ({$what}) was sent but the payment processor did not answer. "
                .'Check in Clover whether it went through before anything is charged again.',
            ['amount' => $amount, 'who' => $who],
            $order,
        );
    }

    /** The card was charged but the order could not be saved. */
    public static function chargedWithoutOrder(float $amount, string $who, string $what, ?string $transactionId, \Throwable $e): void
    {
        self::raise(
            'payment.charged_without_order',
            'Card charged, order not created',
            'A charge of $'.number_format($amount, 2)." for {$who} ({$what}) succeeded (transaction ".($transactionId ?? 'unknown').') '
                .'but the order could not be saved. Create the order by hand or refund the charge.',
            ['amount' => $amount, 'who' => $who, 'transaction_id' => $transactionId, 'error' => $e::class.': '.mb_substr($e->getMessage(), 0, 300)],
        );
    }

    /** @param  array<string, mixed>  $metadata */
    private static function raise(string $event, string $title, string $message, array $metadata, ?Order $order = null): void
    {
        Log::critical($title, ['message' => $message] + $metadata);

        try {
            ActivityLog::record($event, $message, order: $order, metadata: $metadata);

            Notification::send(
                User::where('role', UserRole::Admin)->where('is_active', true)->get(),
                new ClientNotification($title, $message, route('admin.payment-logs')),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
