<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The activity log keeps who did something even after that user is deleted. Deleting a user sets
 * activity_logs.user_id to null, so the name and email are written on the row when it is created.
 * Existing rows are left as they are (the log is append-only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('activity_logs', 'actor_name')) {
                $table->string('actor_name')->nullable()->after('user_id');
            }
            if (! Schema::hasColumn('activity_logs', 'actor_email')) {
                $table->string('actor_email')->nullable()->after('actor_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropColumn(['actor_name', 'actor_email']);
        });
    }
};
