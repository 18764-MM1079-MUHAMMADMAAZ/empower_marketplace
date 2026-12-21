<?php

namespace App\Http\Controllers;

use App\Exceptions\OrderFormIncomplete;
use App\Models\Order;
use App\Services\OrderFormAlerts;
use App\Services\OrderFormPdfGenerator;
use Illuminate\Http\Response;

/** An order's Order Form as a PDF: for its client, and for an admin. */
class OrderFormController extends Controller
{
    public function client(Order $order): Response
    {
        abort_unless($order->user_id === auth()->id(), 403, 'You can only view your own order form.');

        return $this->pdf($order);
    }

    public function admin(Order $order): Response
    {
        return $this->pdf($order);
    }

    private function pdf(Order $order): Response
    {
        try {
            $bytes = app(OrderFormPdfGenerator::class)->generate($order);
        } catch (OrderFormIncomplete $e) {
            // The form is not made, and the admins are told why. The client is not shown the missing fields.
            OrderFormAlerts::incomplete($e);

            abort(409, 'Your order form is being prepared. Please try again later, or contact support@empowerhci.com.');
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"order-form-{$order->id}.pdf\"",
        ]);
    }
}
