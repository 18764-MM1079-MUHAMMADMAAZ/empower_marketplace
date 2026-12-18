<?php

use App\Enums\IntakeSubmissionStatus;
use App\Models\IntakeSubmission;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Upgrades applied by an admin from the account page (not as a new order) left the intake finished
     * ("done") although the package now asks for the team and workflow sections. Reopen those the same way
     * the earlier repair did: back at the first new section, every section open in the menu.
     */
    public function up(): void
    {
        IntakeSubmission::query()
            ->whereIn('status', [IntakeSubmissionStatus::Draft, IntakeSubmissionStatus::Pending])
            ->where('wizard_screen', 'done')
            ->with('order.package')
            ->get()
            ->filter(fn (IntakeSubmission $s) => $s->order?->package?->includesWorkflowQuestionnaire()
                && ! in_array('t_practice', $s->wizard_reached_screens ?? [], true))
            ->each(fn (IntakeSubmission $s) => $s->update(['wizard_screen' => 't_practice', 'wizard_unlocked' => true]));
    }

    public function down(): void
    {
        // Nothing to undo: the intake simply carries on from where it was reopened.
    }
};
