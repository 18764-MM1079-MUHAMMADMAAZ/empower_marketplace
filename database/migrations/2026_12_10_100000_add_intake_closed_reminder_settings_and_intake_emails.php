<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts & Users admin, intake reminders: an account's intake can be closed as not genuine
 * ("Rejected" in the admin), the reminder schedule and email draft for each category, and a log of
 * every intake email sent to an account's people (the record shown if a practice disputes charges).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->timestamp('intake_closed_at')->nullable()->after('status_changed_by');
            $table->foreignId('intake_closed_by')->nullable()->after('intake_closed_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('reminder_settings', function (Blueprint $table) {
            $table->id();
            // 'draft' = Incomplete, 'reo' = Sent back for resubmission.
            $table->string('category', 20)->unique();
            $table->boolean('enabled')->default(true);
            $table->unsignedSmallInteger('window_days');
            $table->unsignedSmallInteger('every_days');
            $table->unsignedSmallInteger('after_every_days');
            $table->string('subject');
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('intake_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            // Invitation, Reminder, Intake submitted, Intake approved, Intake sent back, Intake rejected.
            $table->string('kind', 30);
            // For reminders: the category it was sent for ('draft' or 'reo').
            $table->string('category', 20)->nullable();
            $table->string('subject')->nullable();
            $table->timestamp('sent_at');
            $table->timestamps();

            $table->index(['account_id', 'sent_at']);
            $table->index(['user_id', 'sent_at']);
        });

        $now = now();
        DB::table('reminder_settings')->insert([
            [
                'category' => 'draft', 'enabled' => true, 'window_days' => 60, 'every_days' => 7, 'after_every_days' => 30,
                'subject' => 'Finish your practice intake for {Practice name}',
                'body' => "Hi {Recipient name},\n\nThe practice intake for {Practice name} was started but has not been submitted yet. It stopped at the {Current screen} screen, and it has been open for {Days open} days.\n\nYour answers so far are saved. Finishing the intake lets us set up your compliance program.\n\n{Intake link}\n\nIf you have questions, reply to this email and our team will help.\n\nThe Empower Marketplace team",
                'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'category' => 'reo', 'enabled' => true, 'window_days' => 60, 'every_days' => 7, 'after_every_days' => 15,
                'subject' => 'Action needed: corrections to the practice intake for {Practice name}',
                'body' => "Hi {Recipient name},\n\nWe reviewed the practice intake for {Practice name} and sent it back for a few corrections {Days open} days ago. It has not been resubmitted yet.\n\nOpen the intake to see what needs to change, then submit it again.\n\n{Intake link}\n\nIf you have questions, reply to this email and our team will help.\n\nThe Empower Marketplace team",
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_emails');
        Schema::dropIfExists('reminder_settings');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('intake_closed_by');
            $table->dropColumn('intake_closed_at');
        });
    }
};
