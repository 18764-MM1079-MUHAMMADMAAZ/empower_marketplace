<?php

namespace App\Models;

use App\Casts\EncryptedWhenStored;
use App\Enums\BillingCycle;
use App\Enums\CardBrand;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\SyncLmsAccess;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

#[Fillable([
    'user_id', 'external_practice_id', 'external_practice_name', 'lms_provisioned_at', 'package_id', 'checkout_batch_id', 'status', 'payment_status', 'billing_cycle',
    'payment_reference', 'billing_address', 'amount_paid', 'paid_at', 'completed_at',
    'cancelled_at', 'notes', 'terms_accepted_at', 'terms_accepted_ip',
    'terms_accepted_by_name', 'terms_accepted_by_title', 'terms_accepted_by_email', 'terms_accepted_user_agent',
    'discount_code_id', 'discount_code', 'discount_percentage', 'original_price', 'discount_amount',
    'trial_ends_at', 'trial_confirmed_at', 'trial_reminder_sent_at', 'clover_card_token', 'clover_customer_id',
    'card_expiry_month', 'card_expiry_year', 'card_last_four', 'card_brand', 'card_holder_name', 'mtbc_reference_number',
    'scheduled_billing_cycle', 'scheduled_package_id', 'cancels_at',
    'next_bill_date', 'renewal_attempts', 'last_renewal_attempt_at', 'last_renewal_error', 'renewal_hold_at',
    'finance_processed_at',
])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    /**
     * Any change that can grant or remove LMS access (cancellation, trial lapse, term end, failed
     * renewal, a new paid order) re-checks the client's Empower LMS account. Only clients who
     * already have a Moodle account are checked; this never creates one.
     */
    /** A card is on file for renewals: saved at Clover (CloverPayAPI) or, for older subscriptions,
     *  with the Empower Payment API. */
    public function hasSavedCard(): bool
    {
        return filled($this->clover_customer_id) || filled($this->clover_card_token);
    }

    protected static function booted(): void
    {
        static::saved(function (Order $order) {
            if (! $order->wasRecentlyCreated && ! $order->wasChanged(['status', 'payment_status', 'cancelled_at', 'package_id'])) {
                return;
            }

            $user = $order->user;

            // Their own account, and the practices their orders pay for (v6 BR-10: a subscription
            // ending suspends the practice, a renewal brings it back).
            if ($user?->touchesLms()) {
                SyncLmsAccess::dispatch($user)->afterCommit();
            }
        });
    }

    /**
     * Every payment_status value that means "checkout is complete, proceed to onboarding" — not
     * strictly "money was collected" (Trialing hasn't been charged yet, SimulatedPaid never
     * charges a real card, and ExternallyBilled is collected through a partner; all grant access).
     */
    public const PAID_STATUSES = [
        PaymentStatus::SimulatedPaid, PaymentStatus::Paid, PaymentStatus::Trialing, PaymentStatus::PastDue,
        PaymentStatus::ExternallyBilled,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'clover_card_token' => EncryptedWhenStored::class,
            'payment_status' => PaymentStatus::class,
            'billing_cycle' => BillingCycle::class,
            'billing_address' => 'array',
            'amount_paid' => 'decimal:2',
            'paid_at' => 'datetime',
            'lms_provisioned_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancels_at' => 'datetime',
            'scheduled_billing_cycle' => BillingCycle::class,
            'finance_processed_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'original_price' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'discount_percentage' => 'integer',
            'trial_ends_at' => 'datetime',
            'trial_confirmed_at' => 'datetime',
            'trial_reminder_sent_at' => 'datetime',
            'card_expiry_month' => 'integer',
            'card_expiry_year' => 'integer',
            'card_brand' => CardBrand::class,
            'next_bill_date' => 'date',
            'renewal_attempts' => 'integer',
            'last_renewal_attempt_at' => 'datetime',
            'renewal_hold_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /** The package an admin scheduled for the next billed date, if any. */
    public function scheduledPackage(): BelongsTo
    {
        return $this->belongsTo(Package::class, 'scheduled_package_id');
    }

    public function discountCode(): BelongsTo
    {
        return $this->belongsTo(DiscountCode::class);
    }

    public function intakeSubmission(): HasOne
    {
        return $this->hasOne(IntakeSubmission::class);
    }

    public function generatedDocuments(): HasMany
    {
        return $this->hasMany(GeneratedDocument::class);
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    /** Why an admin can't delete this order, or null when they can. */
    public const KEEP_MESSAGE = 'holds compliance records (a paid plan, a submitted intake or generated documents), so it can\'t be deleted. Deactivate the user instead.';

    /**
     * True once this order is evidence: it was paid for (or is partner-billed), its intake was
     * submitted, or documents were generated for it. Such an order, and the user who owns it, is
     * never deleted; an abandoned, unpaid checkout still can be.
     */
    public function holdsComplianceRecords(): bool
    {
        return $this->isPaid()
            || ($this->intakeSubmission !== null && $this->intakeSubmission->status !== IntakeSubmissionStatus::Draft)
            || $this->generatedDocuments()->exists();
    }

    /** Whether deleting this order (or its user) is refused: the go-live safeguard, see config/intake.php. */
    public function isProtectedFromDeletion(): bool
    {
        return (bool) config('intake.protect_compliance_records') && $this->holdsComplianceRecords();
    }

    public function isPaid(): bool
    {
        return in_array($this->payment_status, self::PAID_STATUSES, true);
    }

    /**
     * How far through the Practice Intake wizard this order's submission has gotten, 0-100 —
     * used by the homepage's "Welcome back" resume banner. Mirrors (deliberately not shared
     * code with, to avoid coupling a domain model to a Livewire component's internal state)
     * practice-intake-wizard.blade.php's BASICS_SUB_SCREENS/TEAM_SUB_SCREENS/chapterProgress().
     * Once the wizard itself is done, the client's share of "intake" is 100% regardless of
     * what happens afterward (submit, review, approval).
     */
    public function intakePercentComplete(): int
    {
        $submission = $this->intakeSubmission;

        if (! $submission) {
            return 0;
        }

        if ($submission->status !== IntakeSubmissionStatus::Draft || $submission->wizard_screen === 'done') {
            return 100;
        }

        // Screens skipped with "Skip for now" are not progress.
        $reached = array_values(array_diff($submission->wizard_reached_screens ?? ['documents'], $submission->wizard_skipped_screens ?? []));
        $basicsScreens = ['b_profile', 'b_providers', 'b_address', 'b_logo'];
        $teamScreens = ['t_practice', 't_officers', 't_it', 't_hotline', 't_leadership'];

        $totalItems = 1 + count($basicsScreens);
        $doneItems = (in_array('documents', $reached, true) ? 1 : 0) + count(array_intersect($basicsScreens, $reached));

        if ($this->package?->includesWorkflowQuestionnaire()) {
            $totalItems += count($teamScreens) + IntakeQuestion::count();
            $doneItems += count(array_intersect($teamScreens, $reached)) + $submission->intakeAnswers()->count();
        }

        return $totalItems > 0 ? (int) round($doneItems / $totalItems * 100) : 0;
    }

    /**
     * A cancelled order — a lapsed/rejected free trial, a subscription cancelled after repeated
     * failed renewals, or one an admin cancelled directly (e.g. a refund). AI document generation
     * (new intake submissions, regenerating a document) is blocked for these; documents already
     * generated/approved beforehand remain downloadable.
     */
    public function blockedFromAiGeneration(): bool
    {
        return $this->status === OrderStatus::Cancelled;
    }

    /**
     * Delete every file this order owns (generated documents, intake uploads) ahead of a
     * DB-level cascading delete, which removes the rows but never touches storage.
     */
    public function deleteCascadingFiles(): void
    {
        foreach ($this->generatedDocuments as $document) {
            foreach ([$document->pdf_storage_path, $document->docx_storage_path, $document->custom_storage_path] as $path) {
                if ($path) {
                    Storage::disk('local')->delete($path);
                }
            }
        }

        foreach ($this->intakeSubmission?->intakeUploads ?? [] as $upload) {
            // A file shared with another order's intake (batch checkout, package change) stays.
            $shared = $upload->storage_path && IntakeUpload::where('storage_path', $upload->storage_path)
                ->where('intake_submission_id', '!=', $upload->intake_submission_id)->exists();

            if ($upload->storage_path && ! $shared) {
                Storage::disk('local')->delete($upload->storage_path);
            }
        }
    }

    /**
     * What the receipt shows for payment status and the total line. A talkEHR / CareCloud order collects
     * nothing here: it is PENDING until finance processes it, then PAID with the partner's invoice, and
     * its total is the real amount "charged with the partner invoice".
     *
     * It also says whether anything has actually been paid: only then is there a payment date and a "Total Paid"; until
     * then the receipt shows the order date and an "Amount Due".
     *
     * @return array{status: string, tone: string, partner: ?string, total: float, paid: bool, total_label: string, date_label: string, date: ?Carbon}
     */
    public function receiptSummary(?Practice $practice = null): array
    {
        $practice ??= $this->user?->practice;
        $partner = match ($practice?->source_system) {
            'talkehr' => 'talkEHR',
            'cch' => 'CCH',
            default => null,
        };

        if ($partner) {
            $processed = $this->finance_processed_at !== null;

            return [
                'status' => $processed ? "PAID · with {$partner} invoice" : 'PENDING',
                'tone' => $processed ? 'paid' : 'pending',
                'partner' => $partner,
                'total' => max(0, (float) ($this->original_price ?? $this->amount_paid) - (float) ($this->discount_amount ?? 0)),
                ...$this->receiptDates($processed, $this->finance_processed_at ?? $this->paid_at),
            ];
        }

        [$status, $tone] = match ($this->payment_status) {
            PaymentStatus::Pending => ['PENDING', 'pending'],
            PaymentStatus::Trialing => ['FREE TRIAL', 'pending'],
            PaymentStatus::PastDue => ['PAST DUE', 'pending'],
            default => ['PAID', 'paid'],
        };

        return ['status' => $status, 'tone' => $tone, 'partner' => null, 'total' => (float) $this->amount_paid, ...$this->receiptDates($tone === 'paid', $this->paid_at)];
    }

    /** @return array{paid: bool, total_label: string, date_label: string, date: ?Carbon} */
    private function receiptDates(bool $paid, ?Carbon $paidOn): array
    {
        return $paid
            ? ['paid' => true, 'total_label' => 'Total Paid', 'date_label' => 'Payment Date', 'date' => $paidOn ?? $this->created_at]
            : ['paid' => false, 'total_label' => 'Amount Due', 'date_label' => 'Order Date', 'date' => $this->created_at];
    }
}
