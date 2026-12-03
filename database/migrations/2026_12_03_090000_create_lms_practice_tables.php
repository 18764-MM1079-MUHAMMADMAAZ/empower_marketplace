<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Empower LMS practice onboarding (lms-practice-onboarding-plan.md, v6): one LMS practice (IOMAD
 * company) per source + practice ID, each user's role in it, and requests for extra rights.
 *
 * Marketplace keeps its own record of who is in which LMS practice with which role, because
 * IOMAD's get_user_companies / unassign_users web services are broken in IOMAD 4.5.6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lms_practices', function (Blueprint $table) {
            $table->id();
            // talkehr, cch (CareCloud) or marketplace (signed up directly; id = practices.id).
            $table->string('source', 20);
            $table->string('external_practice_id', 64);
            // Stored in the IOMAD company's "code" field, e.g. TEHR-1011163 (SR-02, BR-01).
            $table->string('company_code', 100)->unique();
            $table->string('name');
            // Two-letter state for the state course (BR-07), taken from the Marketplace address.
            $table->string('state', 2)->nullable();
            $table->unsignedBigInteger('moodle_company_id')->nullable()->unique();
            // The admin listed for the practice in talkEHR / CareCloud (SR-10, BR-15).
            $table->string('admin_on_record_external_id')->nullable();
            $table->string('admin_on_record_name')->nullable();
            $table->string('admin_on_record_email')->nullable();
            // Admin invite (C4) and its follow-ups (BR-17).
            $table->timestamp('admin_invite_sent_at')->nullable();
            $table->timestamp('admin_invite_reminded_at')->nullable();
            $table->timestamp('admin_escalated_at')->nullable();
            // Subscription ended (BR-10): the practice and every member are suspended, data kept.
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_practice_id']);
        });

        Schema::create('lms_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lms_practice_id')->constrained()->cascadeOnDelete();
            // The role picked on the first screen (BR-03): admin, provider, np, office_manager.
            $table->string('role', 20);
            // The IOMAD manager type actually applied: 0 user, 1 company manager, 4 company reporter.
            $table->unsignedTinyInteger('manager_type')->default(0);
            $table->timestamp('joined_at')->nullable();
            // User removed on Marketplace or subscription ended (BR-09/BR-10); records kept.
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'lms_practice_id']);
        });

        Schema::create('lms_access_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lms_membership_id')->constrained()->cascadeOnDelete();
            // admin (Company manager) or reports (Company report only, Office Manager).
            $table->string('access', 20);
            $table->string('status', 20)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();

            $table->index(['status', 'access']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lms_access_requests');
        Schema::dropIfExists('lms_memberships');
        Schema::dropIfExists('lms_practices');
    }
};
