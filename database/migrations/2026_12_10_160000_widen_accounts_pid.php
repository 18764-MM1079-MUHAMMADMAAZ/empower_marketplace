<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner practice IDs (talkEHR / CareCloud) are UUIDs, 36 characters, and an account's practice ID is
 * the partner's own. The first migration allowed only 20, so `accounts:backfill` failed on real data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('pid', 64)->change();
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('pid', 20)->change();
        });
    }
};
