<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviewer_questions', function (Blueprint $table) {
            // Set when the submission is approved with the question still unanswered: it no longer waits on the client.
            $table->timestamp('closed_at')->nullable()->after('replied_at');
        });

        // Questions left open on a submission that was approved anyway stop waiting on the client.
        $approved = DB::table('intake_submissions')->where('status', 'approved')->pluck('id');

        DB::table('reviewer_questions')->whereIn('intake_submission_id', $approved)->whereNull('reply')->whereNull('closed_at')
            ->update(['closed_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('reviewer_questions', function (Blueprint $table) {
            $table->dropColumn('closed_at');
        });
    }
};
