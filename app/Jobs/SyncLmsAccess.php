<?php

namespace App\Jobs;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\LmsOffboarding;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Keeps the Empower LMS in step after a user or order change (v6 PF-02): the practices the user
 * affects follow their subscription, and the user's own access follows their account. Suspending
 * keeps every enrolment, grade and certificate; reactivating brings the same account back.
 *
 * Safe to run any number of times: it reads the current access, not the event that queued it.
 */
class SyncLmsAccess implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(public User $user) {}

    public function failed(Throwable $e): void
    {
        ActivityLog::record(
            'lms.sync_failed',
            "Couldn't update Empower LMS access for {$this->user->email}: ".$e->getMessage(),
            user: $this->user,
            metadata: ['error' => $e->getMessage()],
        );
    }

    public function handle(LmsOffboarding $offboarding): void
    {
        $offboarding->syncUserAndPractices($this->user);
    }
}
