<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table) {
            // The wizard screens (documents, basics, team) the client moved past with "Skip for now".
            $table->json('wizard_skipped_screens')->nullable()->after('wizard_skipped_section_ids');
        });
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table) {
            $table->dropColumn('wizard_skipped_screens');
        });
    }
};
