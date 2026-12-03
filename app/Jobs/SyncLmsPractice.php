<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\LmsPractice;
use App\Services\LmsOffboarding;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** A practice's subscription may have changed (its buyer was deleted): suspend or reactivate it (v6 BR-10). */
class SyncLmsPractice implements ShouldQueue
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
        ActivityLog::record('lms.sync_failed', "Couldn't update Empower LMS practice #{$this->lmsPracticeId}: ".$e->getMessage(), metadata: ['lms_practice_id' => $this->lmsPracticeId]);
    }

    public function handle(LmsOffboarding $offboarding): void
    {
        if ($practice = LmsPractice::find($this->lmsPracticeId)) {
            $offboarding->syncPractice($practice);
        }
    }
}
