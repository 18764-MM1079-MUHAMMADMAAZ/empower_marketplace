<?php

namespace App\Services;

use App\Exceptions\OrderFormIncomplete;
use App\Models\Order;
use TCPDF;

/** The Order Form Finance uses to set up the account and bill the product — built from the client's
 *  practice and user data, billed to their current form of payment. */
class OrderFormPdfGenerator
{
    /**
     * Renders the order's Order Form to PDF bytes.
     *
     * @throws OrderFormIncomplete when something every order form must show has no value
     */
    public function generate(Order $order): string
    {
        $details = OrderFormDetails::for($order);

        if ($details['missing'] !== []) {
            throw new OrderFormIncomplete($order, $details['missing']);
        }

        $html = view('documents.order-form-pdf', ['d' => $details])->render();

        $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->setCreator(config('app.name'));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $pdf->writeHTML(PdfHtml::withoutRemoteResources($html), true, false, true, false, '');

        return (string) $pdf->Output('', 'S');
    }
}
