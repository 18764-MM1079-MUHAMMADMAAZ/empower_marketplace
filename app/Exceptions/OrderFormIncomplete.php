<?php

namespace App\Exceptions;

use App\Models\Order;
use RuntimeException;

/** An Order Form cannot be made because something every order form must show has no value. */
class OrderFormIncomplete extends RuntimeException
{
    /** @param  array<int, string>  $missing */
    public function __construct(public readonly Order $order, public readonly array $missing)
    {
        parent::__construct("Order form for order #{$order->id} is missing: ".implode(', ', $missing).'.');
    }
}
