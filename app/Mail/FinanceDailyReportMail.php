<?php

namespace App\Mail;

use App\Exceptions\OrderFormIncomplete;
use App\Exports\FinanceDailyExport;
use App\Mail\Concerns\RetriesWhenQueued;
use App\Models\Order;
use App\Services\OrderFormAlerts;
use App\Services\OrderFormDetails;
use App\Services\OrderFormPdfGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Daily digest of new subscriptions and cancellations for Finance to apply to CareCloud billing
 * (sso.md §10). See SendFinanceDailyReport for how $rows is built.
 */
class FinanceDailyReportMail extends Mailable implements ShouldQueue
{
    use Queueable, RetriesWhenQueued, SerializesModels;

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<int, int>  $orderFormOrderIds  the new orders whose Order Form PDF rides along with the sheet
     */
    public function __construct(public Carbon $reportDate, public Collection $rows, public array $orderFormOrderIds = []) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Daily Subscription Report — {$this->reportDate->format('M j, Y')}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.admin.finance-daily-report',
            with: [
                'reportDate' => $this->reportDate,
                'rowCount' => $this->rows->count(),
                'orderFormCount' => count($this->orderFormOrderIds),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $attachments = [
            Attachment::fromData(
                fn () => Excel::raw(new FinanceDailyExport($this->rows), ExcelFormat::CSV),
                "subscriptions-{$this->reportDate->format('Y-m-d')}.csv",
            )->withMime('text/csv'),
        ];

        foreach (Order::whereIn('id', $this->orderFormOrderIds)->orderBy('id')->get() as $order) {
            $missing = OrderFormDetails::missingFor($order);

            // The report goes out without the form it cannot make; the admins are alerted about it.
            if ($missing !== []) {
                OrderFormAlerts::incomplete(new OrderFormIncomplete($order, $missing));

                continue;
            }

            $attachments[] = Attachment::fromData(
                fn () => app(OrderFormPdfGenerator::class)->generate($order),
                "order-form-{$order->id}.pdf",
            )->withMime('application/pdf');
        }

        return $attachments;
    }
}
