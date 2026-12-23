<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** CareCloud's practice_type (e.g. Batch) is its plan: shown under Plan, with Practice type left blank. */
    public function up(): void
    {
        DB::table('practices')
            ->where('source_system', 'cch')
            ->whereNotNull('practice_type')
            ->where('practice_type', '!=', '')
            ->whereNull('partner_plan')
            ->update(['partner_plan' => DB::raw('practice_type'), 'practice_type' => null]);
    }

    public function down(): void
    {
        // Not reversible: which values were once a practice type is no longer known.
    }
};
