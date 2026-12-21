<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_change_requests', function (Blueprint $table) {
            // Upgrade or downgrade, and the date it would start if approved.
            $table->string('change_type', 10)->nullable()->after('effective');
            $table->date('effective_on')->nullable()->after('change_type');

            // The terms the client agreed to when sending the request: wording version, text, when, and from where.
            $table->string('terms_version', 10)->nullable();
            $table->text('terms_text')->nullable();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->string('terms_accepted_ip', 45)->nullable();
            $table->text('terms_accepted_user_agent')->nullable();

            // What the Empower team tells the client when it asks for more information or rejects the request.
            $table->text('admin_comment')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plan_change_requests', function (Blueprint $table) {
            $table->dropColumn(['change_type', 'effective_on', 'terms_version', 'terms_text', 'terms_accepted_at', 'terms_accepted_ip', 'terms_accepted_user_agent', 'admin_comment', 'decided_at']);
        });
    }
};
