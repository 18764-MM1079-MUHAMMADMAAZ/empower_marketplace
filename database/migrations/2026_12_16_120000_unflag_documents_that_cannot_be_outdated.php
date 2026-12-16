<?php

use App\Enums\DocumentType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Documents nobody has generated yet, and the manual-upload reports, were being flagged Outdated
 * when the practice's details changed. Clears those flags (only the ones the detail-change hooks set).
 */
return new class extends Migration
{
    public function up(): void
    {
        $manual = collect(DocumentType::cases())->filter->isManualUploadOnly()->map->value->all();

        DB::table('generated_documents')
            ->where('is_stale', true)
            ->whereIn('stale_reason', ['practice_profile_updated', 'osha_location_updated', 'hotline_updated'])
            ->where(function ($q) use ($manual) {
                $q->whereIn('document_type', $manual)
                    ->orWhere(fn ($q) => $q->whereNull('pdf_storage_path')->whereNull('docx_storage_path'));
            })
            ->update(['is_stale' => false, 'stale_reason' => null]);
    }

    public function down(): void
    {
        // Not reversible: the old flags were wrong.
    }
};
