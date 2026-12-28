<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When the user was first shown the welcome video, so it never shows again on any device. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('splash_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('splash_seen_at');
        });
    }
};
