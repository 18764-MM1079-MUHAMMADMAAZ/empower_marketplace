<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which practice fields the partner (CareCloud / talkEHR) supplied at the last sign-in and still
 * match what we hold, e.g. ["name", "phone", "dba_name"]. Those are shown read-only to the client.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('practices', function (Blueprint $table) {
            $table->json('partner_synced_fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('practices', function (Blueprint $table) {
            $table->dropColumn('partner_synced_fields');
        });
    }
};
