<?php

namespace App\Services;

use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Jobs\JoinLmsPractice;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\User;
use App\Notifications\ClientNotification;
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

    /**
     * Whether this user may take the Admin role: the first person to set the practice up is its
     * admin, and so is the admin on record while the practice still has none. Everyone who joins a
     * practice that already has an admin (or other members) picks one of the other three roles.
     */
    public function canPickAdmin(User $user, ?LmsPractice $practice): bool
    {
        if ($practice === null) {
            return false;
        }

        // Someone who already holds the role keeps it.
        if ($practice->memberships()->where('user_id', $user->id)->where('manager_type', LmsRole::MANAGER_COMPANY)->whereNull('suspended_at')->exists()) {
            return true;
        }

        if ($practice->hasAdmin()) {
            return false;
        }

        $others = $practice->memberships()->whereNotNull('joined_at')->where('user_id', '!=', $user->id)->exists();

        return ! $others || $this->isAdminOnRecord($user, $practice);
    }

    /**
     * The LMS role a partner user has no say in: it follows the role talkEHR / CareCloud sent
     * (Admin and Administrator -> Admin, Provider -> Provider, N.P/P.A -> NP, Office Manager -> Office
     * Manager, Other Staff -> Provider; but a CareCloud Office Manager is its practice admin -> Admin).
     * A talkEHR user sent with is_admin = true is always Admin, whatever their role. Null for anyone without a partner role, who still picks.
     * An Admin of a practice that already has an LMS admin gets the role their title suggests instead,
     * since a second admin is not allowed.
     */
    public function fixedRole(User $user, ?LmsPractice $practice): ?LmsRole
    {
        // talkEHR says the user is an administrator: that is the LMS Admin role, whatever their job role is.
        $role = $user->partner_is_admin === true ? LmsRole::Admin : null;

        // CareCloud can send several roles at once ("OFFICE MANAGER, CASE MANAGER"): the first one we know decides.
        foreach ($role === null ? explode(',', (string) $user->partner_role) : [] as $one) {
            $role = match (mb_strtolower(trim($one))) {
                'admin', 'administrator' => LmsRole::Admin,
                'provider', 'other staff' => LmsRole::Provider,
                'n.p/p.a' => LmsRole::Np,
                // CareCloud's Office Manager is its practice admin role; talkEHR's is a plain Office Manager.
                'office manager' => $user->practice?->source_system === 'cch' ? LmsRole::Admin : LmsRole::OfficeManager,
                default => null,
            };

            if ($role !== null) {
                break;
            }
        }

        if ($role === null) {
            return null;
        }

        if ($role === LmsRole::Admin && ! $this->canPickAdmin($user, $practice)) {
            return $this->roleFromTitle($user);
        }

        return $role;
    }

    /** BR-03: the source role, pre-selected on the role screen: the practice's admin, else from their title. */
    public function suggestedRole(User $user, ?LmsPractice $practice): LmsRole
    {
        if ($this->canPickAdmin($user, $practice)) {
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
            LmsRole::Admin => ! $this->canPickAdmin($user, $practice),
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
     * An Empower admin changes someone's role and access in a practice (Admin → Users). The LMS
     * is updated first (rights in the practice's company, the new role's courses, the "Practice
     * role" field), so a failed LMS call changes nothing here. Courses the old role added stay:
     * training records are never removed. Waiting requests are settled by this decision.
     *
     * @param  int  $managerType  LmsRole::MANAGER_USER, MANAGER_REPORTER or MANAGER_COMPANY
     */
    public function changeRoleAndAccess(LmsMembership $membership, LmsRole $role, int $managerType, User $admin): void
    {
        if (! in_array($managerType, [LmsRole::MANAGER_USER, LmsRole::MANAGER_REPORTER, LmsRole::MANAGER_COMPANY], true)) {
            throw new \InvalidArgumentException("Unknown LMS access level {$managerType}.");
        }

        $membership->loadMissing('user', 'lmsPractice');
        $practice = $membership->lmsPractice;
        $user = $membership->user;
        $wasAdmin = $membership->isPracticeAdmin();

        $moodle = app(MoodleClient::class);

        // Only once they're set up on the LMS; before that, setup applies the new role and access.
        if ($membership->joined_at !== null && $user->moodle_user_id !== null && filled(config('services.moodle.token'))) {
            $companyId = $moodle->ensureCompany($practice);
            $moodle->assignToCompany($user->moodle_user_id, $companyId, $managerType);

            $courseIds = $moodle->courseIdsForRole($role, $practice->state);
            $moodle->assignCoursesToCompany($companyId, $courseIds);

            if ($failed = $moodle->enrol($user->moodle_user_id, $courseIds)) {
                throw new \RuntimeException('Moodle enrolment failed for course(s) '.implode(', ', array_keys($failed)).': '.reset($failed));
            }

            $moodle->setPracticeRole($user->moodle_user_id, $role);
        }

        $before = "{$membership->role->label()}, ".$this->accessLabel($membership->manager_type);

        DB::transaction(function () use ($membership, $role, $managerType, $admin) {
            $membership->update(['role' => $role, 'manager_type' => $managerType]);

            $membership->accessRequests()->where('status', LmsAccessRequestStatus::Pending)->update([
                'status' => LmsAccessRequestStatus::Cancelled,
                'decided_by' => $admin->id,
                'decided_at' => now(),
                'decision_note' => 'Role and access set by the Empower team.',
            ]);
        });

        $after = "{$role->label()}, ".$this->accessLabel($managerType);

        ActivityLog::record(
            'lms.role_changed',
            "{$admin->name} changed {$user->email}'s LMS role at {$practice->name} from {$before} to {$after}.",
            user: $user,
            metadata: ['lms_membership_id' => $membership->id, 'role' => $role->value, 'manager_type' => $managerType, 'changed_by' => $admin->id],
        );

        try {
            $user->notify(new ClientNotification('Your LMS role was updated', "Your Empower LMS role at {$practice->name} is now {$after}.", route('lms.launch')));
        } catch (\Throwable $e) {
            report($e);
        }

        $approvals = app(LmsApprovals::class);

        if (! $wasAdmin && $managerType === LmsRole::MANAGER_COMPANY) {
            $approvals->handOverWaitingRequests($practice, $user);
        }
    }

    public function accessLabel(int $managerType): string
    {
        return match ($managerType) {
            LmsRole::MANAGER_COMPANY => 'practice admin',
            LmsRole::MANAGER_REPORTER => 'training reports',
            default => 'learner',
        };
    }

    /**
     * Runs the LMS setup now, so "Go to LMS" can open the dashboard straight after. If the LMS
     * is unreachable or slow it is queued to retry (60s, then 5 min) and the screen says so.
     */
    public function setUp(LmsMembership $membership): bool
    {
        try {
            // Run directly, not dispatchSync: a first failure here is retried from the queue, so
            // admins only hear about it (failed()) once every retry is used up.
            // At most 25 seconds here: a slow LMS must not hold the page past the web server's limit.
            (new JoinLmsPractice($membership))->handle(app(MoodleClient::class)->within(25));

            return $membership->fresh()->joined_at !== null;
        } catch (\Throwable $e) {
            report($e);
            JoinLmsPractice::dispatch($membership)->delay(now()->addMinute());

            return false;
        }
    }
}
