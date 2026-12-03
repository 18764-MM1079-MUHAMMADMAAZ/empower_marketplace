<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LMS practice onboarding Phase 5: practices already on the Empower LMS that aren't billed through
 * Marketplace. They stay on even with no Marketplace order, so the nightly check (BR-12) never
 * suspends an existing customer; the Empower team clears the flag when that changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lms_practices', function (Blueprint $table) {
            $table->boolean('licensed_outside_marketplace')->default(false)->after('moodle_company_id');
        });
    }

    public function down(): void
    {
        Schema::table('lms_practices', function (Blueprint $table) {
            $table->dropColumn('licensed_outside_marketplace');
        });
    }
};
