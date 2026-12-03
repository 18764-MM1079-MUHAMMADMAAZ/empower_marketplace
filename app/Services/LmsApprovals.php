<?php

namespace App\Services;

use App\Enums\LmsAccess;
use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Enums\UserRole;
use App\Mail\LmsAdminInviteMail;
use App\Models\ActivityLog;
use App\Models\LmsAccessRequest;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Practice;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Who approves the extra LMS rights and how (v6 PF-01 steps 10-12, PF-03, BR-13 to BR-17,
 * lms-practice-onboarding-plan.md Phase 3). A request goes to the practice admin, or to the
 * Empower team while the practice has none. Nothing is stored about who it is waiting on, so the
 * moment a practice gets an admin its waiting requests are theirs (BR-14).
 */
class LmsApprovals
{
    /** Day 7 with no admin: the invite goes again. Day 14: the Empower team calls the practice (BR-17). */
    public const REMIND_AFTER_DAYS = 7;

    public const ESCALATE_AFTER_DAYS = 14;

    public function __construct(private MoodleClient $moodle) {}

    /** The practice's active admins; empty means the Empower team decides (BR-13). */
    public function practiceAdmins(LmsPractice $practice): Collection
    {
        return $practice->memberships()
            ->where('manager_type', LmsRole::MANAGER_COMPANY)
            ->whereNull('suspended_at')
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter(fn (?User $user) => $user?->is_active);
    }

    public function canDecide(User $decider, LmsAccessRequest $request): bool
    {
        $membership = $request->membership;
        $practice = $membership->lmsPractice;

        if ($decider->id === $membership->user_id) {
            return false;
        }

        if ($decider->isAdmin()) {
            return ! $practice->hasAdmin();
        }

        return $this->practiceAdmins($practice)->contains('id', $decider->id);
    }

    /** Requests waiting on the Empower team: practices with no admin (screen C3). */
    public function empowerQueue(): Collection
    {
        return LmsAccessRequest::query()
            ->where('status', LmsAccessRequestStatus::Pending)
            ->whereHas('membership.lmsPractice', fn ($q) => $q->whereDoesntHave('memberships', fn ($m) => $m
                ->where('manager_type', LmsRole::MANAGER_COMPANY)->whereNull('suspended_at')))
            ->with('membership.user', 'membership.lmsPractice')
            ->oldest()
            ->get();
    }

    /**
     * PF-01 step 12: grants the right (Company manager, or Company report only) in IOMAD first,
     * so a failed LMS call changes nothing here, then tells the requester.
     */
    public function approve(LmsAccessRequest $request, User $decider): void
    {
        $membership = $request->membership;
        $managerType = $request->access === LmsAccess::Admin || $membership->manager_type === LmsRole::MANAGER_COMPANY
            ? LmsRole::MANAGER_COMPANY
            : LmsAccess::Reports->managerType();

        $this->applyRights($membership, $managerType);

        DB::transaction(function () use ($request, $membership, $managerType, $decider) {
            $membership->update(['manager_type' => $managerType]);
            $request->update(['status' => LmsAccessRequestStatus::Approved, 'decided_by' => $decider->id, 'decided_at' => now()]);
        });

        $practice = $membership->lmsPractice;
        ActivityLog::record(
            'lms.access_approved',
            "{$decider->name} approved {$request->access->label()} for {$membership->user->email} at {$practice->name}.",
            user: $membership->user,
            metadata: ['lms_access_request_id' => $request->id, 'decided_by' => $decider->id, 'manager_type' => $managerType],
        );

        $this->notify($membership->user, 'Your LMS access was approved', "You now have {$request->access->label()} for {$practice->name} in the Empower LMS.");

        if ($request->access === LmsAccess::Admin) {
            $this->handOverWaitingRequests($practice, $membership->user);
        }
    }

    /** Declined: learner access and courses stay (PF-01 decision after step 11). */
    public function decline(LmsAccessRequest $request, User $decider, ?string $note = null): void
    {
        $request->update([
            'status' => LmsAccessRequestStatus::Declined,
            'decided_by' => $decider->id,
            'decided_at' => now(),
            'decision_note' => filled($note) ? $note : null,
        ]);

        $membership = $request->membership;
        ActivityLog::record(
            'lms.access_declined',
            "{$decider->name} declined {$request->access->label()} for {$membership->user->email} at {$membership->lmsPractice->name}.",
            user: $membership->user,
            metadata: ['lms_access_request_id' => $request->id, 'decided_by' => $decider->id],
        );

        $this->notify(
            $membership->user,
            'Your LMS access request was declined',
            "Your request for {$request->access->label()} at {$membership->lmsPractice->name} was declined. Your training courses are not affected.",
        );
    }

    /** A new request: the practice admins are told, or the Empower team when there is none. */
    public function requestCreated(LmsAccessRequest $request): void
    {
        $membership = $request->membership;
        $practice = $membership->lmsPractice;
        $admins = $this->practiceAdmins($practice);
        $message = "{$membership->user->name} asked for {$request->access->label()} at {$practice->name}.";

        try {
            if ($admins->isNotEmpty()) {
                Notification::send($admins, new ClientNotification('LMS access request', $message, route('lms.team')));
            } else {
                Notification::send($this->empowerTeam(), new ClientNotification('LMS access request', $message.' The practice has no admin yet.', route('admin.lms-requests')));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * C2: the admin on record, already on the LMS, takes practice admin from the invite. Joining
     * fresh goes through the role screen instead, which makes them admin without approval.
     */
    public function claimAdmin(User $user, LmsMembership $membership): bool
    {
        $practice = $membership->lmsPractice;

        if ($membership->joined_at === null || $practice->hasAdmin() || ! app(LmsOnboarding::class)->isAdminOnRecord($user, $practice)) {
            return false;
        }

        $this->applyRights($membership, LmsRole::MANAGER_COMPANY);
        $membership->update(['manager_type' => LmsRole::MANAGER_COMPANY]);

        // Their own waiting admin request is settled by this.
        $membership->accessRequests()->where('status', LmsAccessRequestStatus::Pending)->update([
            'status' => LmsAccessRequestStatus::Approved, 'decided_by' => $user->id, 'decided_at' => now(),
            'decision_note' => 'Admin on record, from the invite.',
        ]);

        ActivityLog::record('lms.admin_claimed', "{$user->email} became practice admin of {$practice->name} from the invite.", user: $user, metadata: ['lms_practice_id' => $practice->id]);
        $this->handOverWaitingRequests($practice, $user);

        return true;
    }

    /** BR-14: a new practice admin hears about the requests that were waiting on the Empower team. */
    public function handOverWaitingRequests(LmsPractice $practice, User $admin): void
    {
        $waiting = LmsAccessRequest::where('status', LmsAccessRequestStatus::Pending)
            ->whereHas('membership', fn ($q) => $q->where('lms_practice_id', $practice->id)->where('user_id', '!=', $admin->id))
            ->count();

        if ($waiting > 0) {
            $this->notify($admin, 'LMS access requests are waiting', "You're now the practice admin of {$practice->name}. {$waiting} access ".str('request')->plural($waiting).' '.($waiting === 1 ? 'is' : 'are').' waiting for you.', route('lms.team'));
        }
    }

    /**
     * BR-15: the first user joined a practice with no admin, so its admin on record is invited.
     * Sent once; the day 7 reminder and manual resends go through sendInvite().
     */
    public function inviteAdminIfNeeded(LmsPractice $practice, User $joiner): void
    {
        $practice->refresh();

        if ($practice->admin_invite_sent_at !== null || $practice->admin_escalated_at !== null
            || $practice->hasAdmin() || app(LmsOnboarding::class)->isAdminOnRecord($joiner, $practice)) {
            return;
        }

        $this->sendInvite($practice, reminder: false);
    }

    /** Sends the C4 invite; false when there's no email to send it to (the Empower team is told). */
    public function sendInvite(LmsPractice $practice, bool $reminder): bool
    {
        $recipient = $this->inviteRecipient($practice);

        if ($recipient === null) {
            // Nobody to email: straight to the Empower team (as on day 14), once. The C3 page can
            // send the invite later, once an admin email is on record.
            if ($practice->admin_escalated_at === null) {
                $practice->update(['admin_escalated_at' => now()]);
                $this->notifyEmpowerTeam('No admin email for an LMS practice', "{$practice->name} ({$practice->company_code}) joined the Empower LMS with no admin and no email to invite one. Please contact the practice.");
            }

            return false;
        }

        $copied = $this->officeManagerEmails($practice, except: $recipient['email']);
        Mail::to($recipient['email'])->cc($copied)->queue(new LmsAdminInviteMail($practice, $recipient['name'], $reminder));

        $practice->update($reminder ? ['admin_invite_reminded_at' => now()] : ['admin_invite_sent_at' => now()]);

        ActivityLog::record(
            $reminder ? 'lms.admin_invite_resent' : 'lms.admin_invite_sent',
            ($reminder ? 'Resent' : 'Sent')." the Empower LMS admin invite for {$practice->name} to {$recipient['email']}.",
            metadata: ['lms_practice_id' => $practice->id, 'to' => $recipient['email']],
        );

        return true;
    }

    /**
     * v6 open point: the practice's Office Managers (people who picked that role and still have
     * access) are copied on the invite, so someone at the practice can chase the admin.
     *
     * @return array<int, string>
     */
    public function officeManagerEmails(LmsPractice $practice, ?string $except = null): array
    {
        if (! config('services.moodle.invite_cc_office_managers')) {
            return [];
        }

        return $practice->memberships()
            ->where('role', LmsRole::OfficeManager)
            ->whereNull('suspended_at')
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->with('user')
            ->get()
            ->map(fn (LmsMembership $membership) => strtolower($membership->user->email))
            ->reject(fn (string $email) => $except !== null && $email === strtolower($except))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * BR-15: the admin on record, else the practice's main email. A practice that signed up on
     * Marketplace: its owner.
     *
     * @return array{email: string, name: ?string}|null
     */
    public function inviteRecipient(LmsPractice $practice): ?array
    {
        if (filled($practice->admin_on_record_email)) {
            return ['email' => $practice->admin_on_record_email, 'name' => $practice->admin_on_record_name];
        }

        if ($practice->source === LmsPractice::SOURCE_MARKETPLACE) {
            $owner = Practice::find($practice->external_practice_id)?->user;

            return $owner ? ['email' => $owner->email, 'name' => $owner->name] : null;
        }

        $mainEmail = Practice::where('source_system', $practice->source)
            ->where('external_practice_id', $practice->external_practice_id)
            ->whereNotNull('main_email')
            ->value('main_email');

        return filled($mainEmail) ? ['email' => $mainEmail, 'name' => null] : null;
    }

    /**
     * BR-17, run daily: day 7 resends the invite, day 14 asks the Empower team to call. Only for
     * practices still without an admin.
     *
     * @return array{reminded: int, escalated: int}
     */
    public function followUpInvites(): array
    {
        $counts = ['reminded' => 0, 'escalated' => 0];

        LmsPractice::whereNotNull('admin_invite_sent_at')
            ->whereNull('suspended_at')
            ->where(fn ($q) => $q->whereNull('admin_invite_reminded_at')->orWhereNull('admin_escalated_at'))
            ->each(function (LmsPractice $practice) use (&$counts) {
                if ($practice->hasAdmin()) {
                    return;
                }

                $days = $practice->admin_invite_sent_at->diffInDays(now());

                if ($practice->admin_invite_reminded_at === null && $days >= self::REMIND_AFTER_DAYS && $this->sendInvite($practice, reminder: true)) {
                    $counts['reminded']++;
                }

                if ($practice->admin_escalated_at === null && $days >= self::ESCALATE_AFTER_DAYS) {
                    $practice->update(['admin_escalated_at' => now()]);
                    $this->notifyEmpowerTeam(
                        'LMS practice has no admin after 14 days',
                        "{$practice->name} ({$practice->company_code}) still has no practice admin. Please call the practice.",
                    );
                    ActivityLog::record('lms.admin_escalated', "{$practice->name} has no LMS admin after ".self::ESCALATE_AFTER_DAYS.' days.', metadata: ['lms_practice_id' => $practice->id]);
                    $counts['escalated']++;
                }
            });

        return $counts;
    }

    /** Sets the user's rights in the practice's IOMAD company. Before setup finished, setup applies them. */
    private function applyRights(LmsMembership $membership, int $managerType): void
    {
        $moodleUserId = $membership->user->moodle_user_id;

        if ($membership->joined_at === null || $moodleUserId === null || blank(config('services.moodle.token'))) {
            return;
        }

        $companyId = $this->moodle->ensureCompany($membership->lmsPractice);
        $this->moodle->assignToCompany($moodleUserId, $companyId, $managerType);
    }

    private function notify(User $user, string $title, string $message, ?string $url = null): void
    {
        try {
            $user->notify(new ClientNotification($title, $message, $url ?? route('lms.launch')));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function notifyEmpowerTeam(string $title, string $message): void
    {
        try {
            Notification::send($this->empowerTeam(), new ClientNotification($title, $message, route('admin.lms-requests')));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function empowerTeam(): Collection
    {
        return User::where('role', UserRole::Admin)->where('is_active', true)->get();
    }
}
