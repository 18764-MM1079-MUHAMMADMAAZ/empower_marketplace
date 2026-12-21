<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\TrialBillingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('subscriptions:release-hold {order? : The order id; leave out to list the orders on hold} {--charged : The charge did go through: record the renewal as paid} {--transaction= : The Clover transaction id, with --charged}')]
#[Description('After checking an unanswered renewal charge in Clover: record it as paid, or let the next billing run try again')]
class ReleaseRenewalHold extends Command
{
    public function handle(TrialBillingService $billing): int
    {
        if ($this->argument('order') === null) {
            $held = Order::whereNotNull('renewal_hold_at')->with('user', 'package')->get();

            $this->table(['Order', 'Client', 'Package', 'On hold since'], $held->map(fn (Order $order) => [
                $order->id, $order->user?->email, $order->package?->name, $order->renewal_hold_at->toDateTimeString(),
            ]));

            return self::SUCCESS;
        }

        $order = Order::whereNotNull('renewal_hold_at')->find($this->argument('order'));

        if (! $order) {
            $this->error('That order is not on hold.');

            return self::FAILURE;
        }

        $billing->releaseHold($order, (bool) $this->option('charged'), $this->option('transaction'));

        $this->info($this->option('charged')
            ? "Order #{$order->id}: renewal recorded as paid."
            : "Order #{$order->id}: hold lifted, the next billing run will charge it.");

        return self::SUCCESS;
    }
}
