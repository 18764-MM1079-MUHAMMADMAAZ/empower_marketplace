<?php

namespace App\Services;

use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Jobs\JoinLmsPractice;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The rules behind the first Empower LMS screen (v6 PF-01, lms-practice-onboarding-plan.md
 * Phase 2): a user joins their practice with the role they pick, training starts at once, and
 * only the extra rights (Admin, Office Manager reports) can wait for approval.
 */
class LmsOnboarding
{
    /** The practice the user is working in (the one picked at sign-in), created on first use. */
    public function practiceFor(User $user): ?LmsPractice
    {
        $practice = LmsPractice::resolveFor($user, session('sso_active_practice'));

        // SR-10: the admins the partner sent for the practice picked at this sign-in.
        if ($practice !== null && is_array($admins = session('sso_practice_admins'))) {
            $practice->rememberAdminOnRecord($admins);
        }

        return $practice;
    }

    /** The user's place in that practice, once they've picked a role. */
    public function membershipFor(User $user, ?LmsPractice $practice = null): ?LmsMembership
    {
        $practice ??= $this->practiceFor($user);

        return $practice ? $user->lmsMemberships()->where('lms_practice_id', $practice->id)->first() : null;
    }

    /** Whether "Go to LMS" can go straight to the LMS (BR-08): the user's setup in this practice finished. */
    public function isReady(User $user): bool
    {
        return $this->membershipFor($user)?->joined_at !== null;
    }

    /**
     * BR-04: the admin on record of the practice. Partner practices: the admin talkEHR / CareCloud
     * listed for the practice (SR-10), or a user they flag as practice admin. A practice that
     * signed up on Marketplace directly: its owner, the person who registered it.
     */
    public function isAdminOnRecord(User $user, LmsPractice $practice): bool
    {
        if ($practice->source === LmsPractice::SOURCE_MARKETPLACE) {
            return (string) $user->practice?->id === $practice->external_practice_id;
        }

        if (filled($practice->admin_on_record_external_id) && filled($user->external_id)
            && $practice->admin_on_record_external_id === (string) $user->external_id) {
            return true;
        }

        if (filled($practice->admin_on_record_email) && strcasecmp($practice->admin_on_record_email, $user->email) === 0) {
            return true;
        }

        return (bool) $user->is_practice_admin;
    }

    /** BR-03: the source role, pre-selected on the role screen: admin on record, else from their title. */
    public function suggestedRole(User $user, ?LmsPractice $practice): LmsRole
    {
        if ($practice !== null && $this->isAdminOnRecord($user, $practice)) {
            return LmsRole::Admin;
        }

        return $this->roleFromTitle($user);
    }

    public function roleFromTitle(User $user): LmsRole
    {
        $title = strtolower((string) $user->title);

        return match (true) {
            str_contains($title, 'office manager') || str_contains($title, 'practice manager') => LmsRole::OfficeManager,
            preg_match('/\b(np|fnp|nurse practitioner)\b/', $title) === 1 => LmsRole::Np,
            default => LmsRole::Provider,
        };
    }

    /** Whether picking $role needs someone's approval, as the role screen explains it (BR-04/BR-05). */
    public function needsApproval(User $user, LmsPractice $practice, LmsRole $role): bool
    {
        return match ($role) {
            LmsRole::Admin => ! ($this->isAdminOnRecord($user, $practice) && ! $practice->hasAdmin()),
            LmsRole::OfficeManager => true,
            default => false,
        };
    }

    /**
     * Joins the practice with the picked role: records the membership, opens a request for any
     * extra right that needs approval, and sets the LMS up (account, practice, role, courses).
     * Picking again before setup finished replaces the earlier pick.
     */
    public function join(User $user, LmsPractice $practice, LmsRole $role): LmsMembership
    {
        $existing = $user->lmsMemberships()->where('lms_practice_id', $practice->id)->first();

        if ($existing?->joined_at !== null) {
            return $existing;
        }

        [$membership, $request, $autoAdmin] = DB::transaction(function () use ($user, $practice, $role) {
            $existing = $user->lmsMemberships()->where('lms_practice_id', $practice->id)->lockForUpdate()->first()
                ?? $this->formerMembership($user, $practice);

            $autoAdmin = $role === LmsRole::Admin && ! $this->needsApproval($user, $practice, $role);

            $membership = $existing ?? new LmsMembership(['user_id' => $user->id, 'lms_practice_id' => $practice->id]);
            $membership->fill([
                'role' => $role,
                'manager_type' => $autoAdmin ? LmsRole::MANAGER_COMPANY : LmsRole::MANAGER_USER,
            ])->save();

            // A changed pick replaces the earlier request.
            $membership->accessRequests()->where('status', LmsAccessRequestStatus::Pending)
                ->update(['status' => LmsAccessRequestStatus::Cancelled]);

            $request = ! $autoAdmin && ($access = $role->extraAccess()) !== null
                ? $membership->accessRequests()->create(['access' => $access, 'status' => LmsAccessRequestStatus::Pending])
                : null;

            return [$membership, $request, $autoAdmin];
        });

        if ($membership->wasRecentlyCreated || $membership->wasChanged()) {
            ActivityLog::record(
                'lms.role_picked',
                "Picked {$role->label()} for {$practice->name} in the Empower LMS.",
                user: $user,
                metadata: ['lms_practice_id' => $practice->id, 'role' => $role->value, 'manager_type' => $membership->manager_type],
            );
        }

        $approvals = app(LmsApprovals::class);

        if ($request !== null) {
            $approvals->requestCreated($request);
        }

        if ($autoAdmin) {
            $approvals->handOverWaitingRequests($practice, $user);
        }

        if ($membership->joined_at === null) {
            $this->setUp($membership);
        }

        // BR-15: the first user of a practice with no admin: invite its admin on record.
        $approvals->inviteAdminIfNeeded($practice, $user);

        return $membership->fresh();
    }

    /**
     * BR-11: a user deleted on Marketplace and re-added takes back their old place in the practice
     * (kept as "Access ended"), so the practice shows one person, not two.
     */
    private function formerMembership(User $user, LmsPractice $practice): ?LmsMembership
    {
        $former = LmsMembership::whereNull('user_id')
            ->where('lms_practice_id', $practice->id)
            ->whereRaw('lower(former_email) = ?', [strtolower($user->email)])
            ->lockForUpdate()
            ->first();

        // former_email stays: it is how the LMS account of the deleted user is recognised as
        // theirs (MoodleClient::findLinkedUser()).
        $former?->fill(['user_id' => $user->id, 'joined_at' => null, 'suspended_at' => null]);

        return $former;
    }

    /**
     * Runs the LMS setup now, so "Go to LMS" can open the dashboard straight after. If the LMS
     * is unreachable it is queued to retry (60s, then 5 min) and the screen says so.
     */
    public function setUp(LmsMembership $membership): bool
    {
        try {
            // Run directly, not dispatchSync: a first failure here is retried from the queue, so
            // admins only hear about it (failed()) once every retry is used up.
            (new JoinLmsPractice($membership))->handle(app(MoodleClient::class));

            return $membership->fresh()->joined_at !== null;
        } catch (\Throwable $e) {
            report($e);
            JoinLmsPractice::dispatch($membership)->delay(now()->addMinute());

            return false;
        }
    }
}
