<?php

use App\Enums\IntakeSubmissionStatus;
use App\Models\IntakeSubmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table) {
            // Set when a package upgrade adds the workflow questions to an intake that was filled in without
            // them: every section is then open in the section menu, not only the ones already reached.
            $table->boolean('wizard_unlocked')->default(false)->after('wizard_skipped_screens');
        });

        // Intakes already upgraded before this: finished ("done") without ever reaching the team screens
        // the new package asks for. Reopen them there, with every section open in the menu.
        IntakeSubmission::query()
            ->where('status', IntakeSubmissionStatus::Draft)
            ->where('wizard_screen', 'done')
            ->with('order.package')
            ->get()
            ->filter(fn (IntakeSubmission $s) => $s->order?->package?->includesWorkflowQuestionnaire()
                && ! in_array('t_practice', $s->wizard_reached_screens ?? [], true))
            ->each(fn (IntakeSubmission $s) => $s->update(['wizard_screen' => 't_practice', 'wizard_unlocked' => true]));
    }

    public function down(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table) {
            $table->dropColumn('wizard_unlocked');
        });
    }
};
