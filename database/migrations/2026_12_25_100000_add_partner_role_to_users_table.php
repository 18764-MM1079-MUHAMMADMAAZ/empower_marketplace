<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The role the partner (talkEHR / CareCloud) last sent for this user, e.g. "Office Manager".
            $table->string('partner_role', 60)->nullable()->after('is_practice_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('partner_role');
        });
    }
};
