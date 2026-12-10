<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An Empower admin can turn a person's Empower LMS access off without touching their Marketplace login.
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('lms_blocked_at')->nullable()->after('lms_suspended_at');
        });

        // Each time someone opens the LMS from the Marketplace, including attempts blocked while access was off.
        Schema::create('lms_signins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('occurred_at')->useCurrent();
            $table->string('source', 60);
            $table->string('device', 120)->nullable();
            $table->boolean('successful')->default(true);
            $table->index(['user_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lms_signins');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('lms_blocked_at'));
    }
};
