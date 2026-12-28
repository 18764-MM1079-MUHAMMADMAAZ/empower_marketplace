<?php

namespace App\Services;

use App\Enums\LmsAccessRequestStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * v6 PF-02, offboarding and reactivation (lms-practice-onboarding-plan.md Phase 4). Access stops
 * and every record stays: Moodle accounts are suspended, never deleted (BR-11), and the same
 * account comes back when the user is re-added or the plan renewed.
 *
 * - A user deactivated or deleted on Marketplace: their LMS access ends (BR-09).
 * - A practice's subscription ends: the practice company and each of its users are suspended,
 *   since IOMAD's company suspension doesn't reach the users (BR-10).
 * - The nightly check runs the same sync for everyone (BR-12).
 *
 * Everything reads the current state, so running it again changes nothing.
 */
class LmsOffboarding
{
    public function __construct(private MoodleClient $moodle) {}

    /** A user changed (deactivated, reactivated, an order changed): every practice they affect, then them. */
    public function syncUserAndPractices(User $user): void
    {
        foreach (LmsPractice::affectedBy($user) as $practice) {
            $this->syncPractice($practice);
        }

        $this->syncUser($user);
    }

    /** BR-10: the practice follows its subscription and its account's status; then each member follows the practice. */
    public function syncPractice(LmsPractice $practice): void
    {
        $blocked = $practice->accountIsBlocked();
        $live = ! $blocked && $practice->hasLivePurchase();

        if ($live === $practice->isSuspended()) {
            if ($practice->moodle_company_id !== null && filled(config('services.moodle.token'))) {
                $this->moodle->setCompanySuspended($practice->moodle_company_id, ! $live);
            }

            $practice->update(['suspended_at' => $live ? null : now()]);

            ActivityLog::record(
                $live ? 'lms.practice_reactivated' : 'lms.practice_suspended',
                $live
                    ? "{$practice->name} ({$practice->company_code}) is back on the Empower LMS."
                    : "{$practice->name} ({$practice->company_code}): ".($blocked ? 'the account is suspended or inactive' : 'the LMS subscription ended').', so the practice and its users are suspended. Training records are kept.',
                metadata: ['lms_practice_id' => $practice->id],
            );
        }

        $practice->memberships()->whereNotNull('user_id')->with('user')->get()
            ->each(fn (LmsMembership $membership) => $this->syncUser($membership->user));
    }

    /**
     * BR-09: each of the user's memberships is on while they're an active client, their account is
     * not suspended or inactive, and the practice has its subscription. Their Moodle account (one per person) is suspended once none is.
     */
    public function syncUser(User $user): void
    {
        $user = $user->fresh();

        if ($user === null) {
            return;
        }

        $memberships = $user->lmsMemberships()->with('lmsPractice')->get();

        // Set up before practices existed (moved over in Phase 5): their own access decides.
        if ($memberships->isEmpty()) {
            $this->applyMoodleState($user, $user->hasLmsAccess());

            return;
        }

        $allowed = $user->is_active && $user->lms_blocked_at === null && ! $user->isAdmin() && $user->accountBlockMessage() === null;

        foreach ($memberships as $membership) {
            $active = $allowed && ! $membership->lmsPractice->isSuspended();

            if ($active === ($membership->suspended_at === null)) {
                continue;
            }

            $wasAdmin = $membership->isPracticeAdmin();
            $membership->update(['suspended_at' => $active ? null : now()]);

            if (! $active) {
                $this->cancelPendingRequests($membership);

                if ($wasAdmin) {
                    $this->alertIfPracticeLostItsAdmin($membership->lmsPractice);
                }
            }
        }

        $this->applyMoodleState($user, $memberships->contains(fn (LmsMembership $m) => $m->suspended_at === null && $m->joined_at !== null));
    }

    /**
     * BR-09, a user deleted on Marketplace (called before the row goes): their memberships stay as
     * "Access ended" with their name, and their Moodle account is suspended, not deleted.
     */
    public function userDeleting(User $user): void
    {
        // The saved LMS account may be newer than the copy being deleted.
        $user = $user->fresh() ?? $user;
        $memberships = $user->lmsMemberships()->with('lmsPractice')->get();

        foreach ($memberships as $membership) {
            $wasAdmin = $membership->isPracticeAdmin();

            $membership->update([
                'former_name' => $user->name,
                'former_email' => $user->email,
                'suspended_at' => $membership->suspended_at ?? now(),
            ]);
            $this->cancelPendingRequests($membership);

            if ($wasAdmin) {
                $this->alertIfPracticeLostItsAdmin($membership->lmsPractice);
            }
        }

        if ($user->moodle_user_id !== null && $user->lms_suspended_at === null && filled(config('services.moodle.token'))) {
            try {
                $this->moodle->setSuspended($user->moodle_user_id, true);
                ActivityLog::record('lms.suspended', "Empower LMS access turned off for {$user->email} (deleted on Marketplace). Training records are kept.", metadata: ['moodle_user_id' => $user->moodle_user_id]);
            } catch (Throwable $e) {
                // The nightly check can't find a deleted user, so the Empower team has to.
                report($e);
                $this->notifyEmpowerTeam('Suspend an LMS account by hand', "{$user->email} was deleted on Marketplace but the Empower LMS didn't answer. Please suspend Moodle user #{$user->moodle_user_id}.");
            }
        }
    }

    /**
     * BR-12, nightly: every practice and every user with an LMS account, in case an event was missed.
     *
     * @return array{practices: int, users: int, failed: int}
     */
    public function nightlyCheck(): array
    {
        $counts = ['practices' => 0, 'users' => 0, 'failed' => 0];

        LmsPractice::query()->each(function (LmsPractice $practice) use (&$counts) {
            try {
                $this->syncPractice($practice);
                $counts['practices']++;
            } catch (Throwable $e) {
                report($e);
                $counts['failed']++;
            }
        });

        // Accounts set up before practices existed.
        User::whereNotNull('moodle_user_id')->whereDoesntHave('lmsMemberships')->each(function (User $user) use (&$counts) {
            try {
                $this->syncUser($user);
                $counts['users']++;
            } catch (Throwable $e) {
                report($e);
                $counts['failed']++;
            }
        });

        return $counts;
    }

    /** One Moodle account per person: suspended or not, only when that changes. */
    private function applyMoodleState(User $user, bool $active): void
    {
        if ($user->moodle_user_id === null || blank(config('services.moodle.token'))) {
            return;
        }

        $suspend = ! $active;

        if ($suspend === ($user->lms_suspended_at !== null)) {
            return;
        }

        // Only ever the account confirmed as theirs (saved id checked against its ID number).
        $moodleUserId = $this->moodle->findLinkedUser($user)['id'];

        if ($moodleUserId === null) {
            return;
        }

        $this->moodle->setSuspended($moodleUserId, $suspend);
        $user->update(['lms_suspended_at' => $suspend ? now() : null, 'moodle_user_id' => $moodleUserId]);

        ActivityLog::record(
            $suspend ? 'lms.suspended' : 'lms.reactivated',
            $suspend
                ? "Empower LMS access turned off for {$user->email}. Training records are kept."
                : "Empower LMS access turned back on for {$user->email}, with all their training history.",
            user: $user,
            metadata: ['moodle_user_id' => $moodleUserId],
        );
    }

    private function cancelPendingRequests(LmsMembership $membership): void
    {
        $membership->accessRequests()->where('status', LmsAccessRequestStatus::Pending)->update([
            'status' => LmsAccessRequestStatus::Cancelled,
            'decision_note' => 'Access ended.',
        ]);
    }

    /** PF-02 step 7: the practice's only admin left, so its requests go to the Empower team again. */
    private function alertIfPracticeLostItsAdmin(LmsPractice $practice): void
    {
        $practice->refresh();

        if ($practice->isSuspended() || $practice->hasAdmin()) {
            return;
        }

        ActivityLog::record('lms.admin_lost', "{$practice->name} ({$practice->company_code}) no longer has a practice admin on the Empower LMS.", metadata: ['lms_practice_id' => $practice->id]);
        $this->notifyEmpowerTeam(
            'LMS practice lost its admin',
            "{$practice->name} ({$practice->company_code}) no longer has a practice admin. Its access requests now come to the Empower team until a new admin is set.",
        );
    }

    private function notifyEmpowerTeam(string $title, string $message): void
    {
        try {
            Notification::send(
                User::where('role', UserRole::Admin)->where('is_active', true)->get(),
                new ClientNotification($title, $message, route('admin.lms-requests')),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
