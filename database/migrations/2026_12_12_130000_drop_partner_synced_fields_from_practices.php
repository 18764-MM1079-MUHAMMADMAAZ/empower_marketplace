<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner-supplied fields are now locked simply because they have a value (see
 * Practice::isPartnerLocked), so the list of recorded fields is no longer needed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('practices', 'partner_synced_fields')) {
            Schema::table('practices', function (Blueprint $table) {
                $table->dropColumn('partner_synced_fields');
            });
        }
    }

    public function down(): void
    {
        Schema::table('practices', function (Blueprint $table) {
            $table->json('partner_synced_fields')->nullable();
        });
    }
};
