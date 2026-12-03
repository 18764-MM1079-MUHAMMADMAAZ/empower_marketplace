<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-document AI generation: nothing is generated until an admin picks "Approve for generation"
 * (or "Regenerate") on that document. A client can only ask for an update, which flags the
 * document for the admin; it doesn't run the AI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generated_documents', function (Blueprint $table) {
            $table->timestamp('generation_approved_at')->nullable();
            $table->foreignId('generation_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('update_requested_at')->nullable();
            $table->foreignId('update_requested_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('generated_documents', function (Blueprint $table) {
            $table->dropForeign(['generation_approved_by']);
            $table->dropForeign(['update_requested_by']);
            $table->dropColumn(['generation_approved_at', 'generation_approved_by', 'update_requested_at', 'update_requested_by']);
        });
    }
};
