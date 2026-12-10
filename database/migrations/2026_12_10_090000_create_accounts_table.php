<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts & Users admin: an account is one practice with all of its users. Until now every user
 * had a practice row of their own; an account groups the rows that belong together (the same
 * talkEHR / CareCloud practice, or one Marketplace sign-up) so the admin can manage them as one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            // The practice ID the admin sees: the partner's id for talkEHR / CareCloud, a 303xxxx number for Marketplace.
            $table->string('pid', 20)->unique();
            $table->string('source', 20);
            $table->string('external_practice_id')->nullable();
            $table->string('name')->default('');
            $table->string('status', 20)->default('active')->index();
            $table->string('status_reason')->nullable();
            $table->text('status_note')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            // This account's own intake reminder schedule; null uses the default for its category.
            $table->unsignedSmallInteger('reminder_window_days')->nullable();
            $table->unsignedSmallInteger('reminder_every_days')->nullable();
            $table->unsignedSmallInteger('reminder_after_every_days')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_practice_id']);
        });

        Schema::table('practices', function (Blueprint $table) {
            $table->foreignId('account_id')->nullable()->after('user_id')->constrained('accounts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('practices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });

        Schema::dropIfExists('accounts');
    }
};
