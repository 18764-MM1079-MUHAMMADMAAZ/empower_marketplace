<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\OrderFormIncomplete;
use App\Models\ActivityLog;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * An order form that could not be made, because something it must show is empty: written to the log
 * and the activity log and sent to every active admin's notification bell. Raised once an hour for
 * the same order and the same gap, however often the form is asked for. Never throws.
 */
class OrderFormAlerts
{
    public static function incomplete(OrderFormIncomplete $e): void
    {
        $order = $e->order;
        $what = implode(', ', $e->missing);

        if (! Cache::add("order-form-alert:{$order->id}:".md5($what), true, 3600)) {
            return;
        }

        $message = "The order form for order #{$order->id} was not generated because it has no value for: {$what}. "
            .'Fix it on the order or the account, then send the order form again.';

        Log::warning('Order form not generated', ['order_id' => $order->id, 'missing' => $e->missing]);

        try {
            ActivityLog::record('order_form.blocked', $message, order: $order, metadata: ['missing' => $e->missing]);

            Notification::send(
                User::where('role', UserRole::Admin)->where('is_active', true)->get(),
                new ClientNotification('Order form not generated', $message, route('admin.orders.edit', $order)),
            );
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
