<?php

namespace App\Jobs;

use App\Models\LmsPractice;
use App\Services\MoodleClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** A practice's name changed at talkEHR / CareCloud: its company in the Empower LMS gets the new name. */
class SyncLmsPracticeName implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public int $lmsPracticeId) {}

    public function failed(Throwable $e): void
    {
        Log::warning('LMS practice name sync failed', ['lms_practice_id' => $this->lmsPracticeId, 'error' => $e->getMessage()]);
    }

    public function handle(MoodleClient $moodle): void
    {
        $practice = LmsPractice::find($this->lmsPracticeId);

        // Nothing to rename until the practice has a company in the LMS (it is created with the current name).
        if (! $practice || $practice->moodle_company_id === null || blank(config('services.moodle.token'))) {
            return;
        }

        $moodle->renameCompany($practice->moodle_company_id, $practice->name);
    }
}
