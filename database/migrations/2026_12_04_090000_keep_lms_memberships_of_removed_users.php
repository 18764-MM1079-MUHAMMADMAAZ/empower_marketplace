<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LMS practice onboarding Phase 4 (v6 PF-02, BR-11): a user deleted on Marketplace keeps their
 * place in the practice as "Access ended", so the practice admin still sees them (screen C1) and
 * a re-added user gets the same membership back. The name and email are kept for that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lms_memberships', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('lms_memberships', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->string('former_name')->nullable()->after('user_id');
            $table->string('former_email')->nullable()->after('former_name');
        });
    }

    public function down(): void
    {
        Schema::table('lms_memberships', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->dropColumn(['former_name', 'former_email']);
        });

        Schema::table('lms_memberships', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
