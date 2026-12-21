<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who can approve, reject or ask for information on a plan change request.
        Schema::create('plan_change_approvers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // One row per approver who approved a request (the approval rule decides how many it needs).
        Schema::create('plan_change_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_change_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->unique(['plan_change_request_id', 'user_id']);
        });

        // The request's own history: who did what and when (the system's steps have no user).
        Schema::create('plan_change_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_change_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 24);
            $table->text('message');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('plan_change_requests', function (Blueprint $table) {
            // How many approvals it needs, fixed when it is requested (a later rule change does not touch it).
            $table->unsignedTinyInteger('approvals_required')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('plan_change_requests', fn (Blueprint $table) => $table->dropColumn('approvals_required'));
        Schema::dropIfExists('plan_change_request_events');
        Schema::dropIfExists('plan_change_approvals');
        Schema::dropIfExists('plan_change_approvers');
    }
};
