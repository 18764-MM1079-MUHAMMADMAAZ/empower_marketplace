<?php

namespace App\Jobs;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Models\User;
use App\Notifications\ClientNotification;
use App\Services\MoodleClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/**
 * Sets a user up in their practice's Empower LMS account (v6 PF-01 steps 6-9): their Moodle
 * account (found and linked, or created), the practice's IOMAD company (found by its code, or
 * created), their place in it with the IOMAD manager type, and their courses: the standard ones,
 * the role's and the state's (BR-06, never waiting for approval).
 *
 * Safe to run again: each step finds what already exists, and enrolling twice is a no-op.
 */
class JoinLmsPractice implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    /** @param  bool  $notify  false when moving an existing LMS user over (Phase 5): their training is not new. */
    public function __construct(public LmsMembership $membership, public bool $notify = true) {}

    public function failed(Throwable $e): void
    {
        $user = $this->membership->user;

        ActivityLog::record(
            'lms.failed',
            "Empower LMS setup failed for {$user->email} in {$this->membership->lmsPractice->name}: ".$e->getMessage(),
            user: $user,
            metadata: ['error' => $e->getMessage(), 'lms_membership_id' => $this->membership->id],
        );

        try {
            Notification::send(
                User::where('role', UserRole::Admin)->get(),
                new ClientNotification(
                    'LMS setup failed',
                    "Empower LMS setup for {$user->email} could not finish. Use \"Retry LMS setup\" on their submission, or ask them to click Go to LMS again.",
                    route('admin.activity-log'),
                ),
            );
        } catch (Throwable $notifyError) {
            report($notifyError);
        }
    }

    public function handle(MoodleClient $moodle): void
    {
        $membership = $this->membership->fresh(['user', 'lmsPractice']);

        if (! $membership || blank(config('services.moodle.token'))) {
            return;
        }

        $user = $membership->user;
        $practice = $membership->lmsPractice;

        // 1. The user's Moodle account: never a second one (spec §5).
        $found = $moodle->findLinkedUser($user);

        if ($found['warning'] !== null) {
            ActivityLog::record('lms.link_warning', $found['warning'], user: $user, metadata: ['moodle_user_id' => $user->moodle_user_id]);
        }

        if ($found['id'] === null) {
            $moodleUserId = $moodle->createUser($user);
        } else {
            $moodleUserId = $found['id'];
            // Also lifts any suspension: the same account comes back, with its history (BR-11).
            $moodle->linkToMarketplace($moodleUserId, $user);
        }

        $user->update(['moodle_user_id' => $moodleUserId, 'lms_suspended_at' => null]);

        // 2. The practice account, 3. the user's place and rights in it.
        $companyId = $moodle->ensureCompany($practice);
        $moodle->assignToCompany($moodleUserId, $companyId, $membership->manager_type);
        $moodle->setPracticeRole($moodleUserId, $membership->role);

        // 4. Courses: linked to the practice, then enrolled.
        $courseIds = $moodle->courseIdsForRole($membership->role, $practice->state);
        $moodle->assignCoursesToCompany($companyId, $courseIds);
        $failed = $moodle->enrol($moodleUserId, $courseIds);

        if ($failed !== []) {
            // Retried; what's already done stays done.
            throw new RuntimeException('Moodle enrolment failed for course(s) '.implode(', ', array_keys($failed)).': '.reset($failed));
        }

        $firstJoin = $membership->joined_at === null;
        $membership->update(['joined_at' => $membership->joined_at ?? now(), 'suspended_at' => null]);

        ActivityLog::record(
            'lms.joined',
            "Joined {$practice->name} in the Empower LMS as {$membership->role->label()} (Moodle user #{$moodleUserId}, company #{$companyId}): ".count($courseIds).' courses enrolled.',
            user: $user,
            metadata: [
                'moodle_user_id' => $moodleUserId,
                'moodle_company_id' => $companyId,
                'lms_practice_id' => $practice->id,
                'role' => $membership->role->value,
                'manager_type' => $membership->manager_type,
                'course_ids' => $courseIds,
            ],
        );

        if ($firstJoin && $this->notify) {
            $user->notify(new ClientNotification(
                'Your training is ready',
                "You're enrolled in ".count($courseIds)." training courses in the Empower LMS for {$practice->name}.",
                route('lms.launch'),
            ));
        }
    }
}
