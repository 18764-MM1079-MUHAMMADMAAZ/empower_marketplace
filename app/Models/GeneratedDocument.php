<?php

namespace App\Models;

use App\Enums\DocumentDeliverySource;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use Database\Factories\GeneratedDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

#[Fillable([
    'order_id', 'osha_location_id', 'intake_upload_id', 'document_type', 'status',
    'pdf_storage_path', 'docx_storage_path', 'pdf_owner_password',
    'is_stale', 'stale_reason', 'failure_reason', 'generated_at', 'version',
    'reviewed_at', 'reviewed_by', 'revoked_at', 'delivery_source',
    'custom_storage_path', 'custom_original_filename',
    'generation_approved_at', 'generation_approved_by', 'update_requested_at', 'update_requested_by',
])]
class GeneratedDocument extends Model
{
    /**
     * firstOrCreate() for a document row, one caller at a time per order.
     *
     * The location and upload columns can be empty, and MySQL treats empty values as different from
     * each other, so a unique index cannot stop two requests from creating the same document twice.
     * A short lock per order does: the second caller waits, then finds the first caller's row.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $values
     */
    public static function firstOrCreateOnce(array $attributes, array $values = []): self
    {
        return Cache::lock('generated-document:'.($attributes['order_id'] ?? 'none'), 15)
            ->block(10, fn () => static::firstOrCreate($attributes, $values));
    }

    /** @use HasFactory<GeneratedDocumentFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'delivery_source' => DocumentDeliverySource::class,
            'is_stale' => 'boolean',
            'generated_at' => 'datetime',
            'version' => 'integer',
            'reviewed_at' => 'datetime',
            'revoked_at' => 'datetime',
            'generation_approved_at' => 'datetime',
            'update_requested_at' => 'datetime',
            // owner password is encrypted at rest
            'pdf_owner_password' => 'encrypted',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Documents that a change to the practice's details can actually make outdated: an AI file that
     * exists and isn't flagged yet. A document nobody has generated yet has nothing to be out of
     * date, and the manual-upload reports (SRA, Exclusions, Mini Audit) are Empower's own files that
     * don't print the practice's details, so neither is flagged.
     */
    public function scopeFlaggableOnDetailChange(Builder $query): Builder
    {
        return $query->where('is_stale', false)
            ->whereNotIn('document_type', collect(DocumentType::cases())->filter->isManualUploadOnly()->map->value->all())
            ->where(fn (Builder $q) => $q->whereNotNull('pdf_storage_path')->orWhereNotNull('docx_storage_path'));
    }

    public function oshaLocation(): BelongsTo
    {
        return $this->belongsTo(OshaLocation::class);
    }

    public function intakeUpload(): BelongsTo
    {
        return $this->belongsTo(IntakeUpload::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The admin who approved this document for AI generation ("Approve for generation" / "Regenerate"). */
    public function generationApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generation_approved_by');
    }

    /** Whether the AI has been asked to (re)generate this document and hasn't finished yet. */
    public function isQueuedForGeneration(): bool
    {
        return $this->status === DocumentStatus::Generating
            || ($this->status === DocumentStatus::Pending && $this->generation_approved_at !== null);
    }

    public function hasCustomDocument(): bool
    {
        return ! is_null($this->custom_storage_path);
    }

    public function isApproved(): bool
    {
        return ! is_null($this->reviewed_at);
    }

    /** Previously approved, then pulled back for changes (revoked, or un-approved by a
     *  delivery-source/custom-file change) and not yet re-approved. */
    public function wasRevoked(): bool
    {
        return ! is_null($this->revoked_at) && ! $this->isApproved();
    }

    /** Whether this document currently has a deliverable file for its active delivery source. */
    public function canBeApproved(): bool
    {
        return ! $this->is_stale
            && is_null($this->reviewed_at)
            && (! $this->document_type->isManualUploadOnly()
                || ($this->delivery_source === DocumentDeliverySource::Custom && $this->hasCustomDocument()))
            && $this->activeStoragePath() !== null;
    }

    /** The storage path of whichever version (AI-generated or custom) is set to be delivered. */
    public function activeStoragePath(): ?string
    {
        if ($this->delivery_source === DocumentDeliverySource::Custom) {
            return $this->custom_storage_path;
        }

        return $this->pdf_storage_path ?? $this->docx_storage_path;
    }

    /** Ready for the client to see and download, per the active delivery source. */
    public function isReady(): bool
    {
        return ! $this->is_stale
            && $this->isApproved()
            && $this->activeStoragePath() !== null;
    }

    public function markStale(string $reason): void
    {
        $this->update(['is_stale' => true, 'stale_reason' => $reason]);
    }

    /** Why this document was flagged, for the compliance team. */
    public function staleReasonLabel(): ?string
    {
        return $this->is_stale ? match ($this->stale_reason) {
            'hotline_updated' => "The practice's compliance hotline changed",
            'practice_profile_updated' => "The practice's details changed",
            'osha_location_updated' => 'An OSHA location changed',
            null => null,
            default => ucfirst(str_replace('_', ' ', $this->stale_reason)),
        } : null;
    }

    /** Can the client ask for this document to be generated again from My Account? Only when it's
     *  out of date or the last attempt failed, and never while a generation is already running. */
    public function canBeRegeneratedByClient(): bool
    {
        if ($this->document_type->isManualUploadOnly()
            || in_array($this->status, [DocumentStatus::Pending, DocumentStatus::Generating], true)) {
            return false;
        }

        return ($this->is_stale || $this->status === DocumentStatus::Failed)
            && ! $this->order->blockedFromAiGeneration();
    }

    /**
     * The status shown to the client on My Account, as [label, tone]. Tones map to the badge
     * colours in resources/views/account/_chip.blade.php.
     *
     * @return array{0: string, 1: string}
     */
    public function clientStatus(): array
    {
        // Manual-upload-only reports are never generated: until the admin's file is approved
        // they're simply "In review", not stuck on "Generating".
        $awaitingManualUpload = $this->document_type->isManualUploadOnly() && ! $this->isReady() && ! $this->is_stale;

        return match (true) {
            $awaitingManualUpload => ['In review', 'muted'],
            in_array($this->status, [DocumentStatus::Pending, DocumentStatus::Generating], true) => ['Generating', 'info'],
            $this->status === DocumentStatus::Failed => ['Failed', 'bad'],
            $this->is_stale => ['Needs update', 'warn'],
            $this->isReady() => ['Current', 'good'],
            default => ['In review', 'muted'],
        };
    }

    protected static function booted(): void
    {
        // Each new generation of an existing document is a new version. The first generation
        // (generated_at going from null to a date) stays version 1.
        static::updating(function (GeneratedDocument $document) {
            if ($document->isDirty('generated_at') && $document->getOriginal('generated_at') !== null) {
                $document->version = ($document->getOriginal('version') ?? 1) + 1;
            }
        });
    }
}
