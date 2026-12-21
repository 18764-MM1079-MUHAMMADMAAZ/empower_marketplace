<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\PlanChangeApprover;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who decides on plan change requests, and how many of them must approve. The list and the rule are set
 * in Settings > Approvers; every change is written to the Activity Log with the person's name. Until the
 * first approver is added, any staff admin can act so that requests are never stuck.
 */
class PlanChangeApprovers
{
    public const RULES = [
        'any' => ['Any one approver', 'The first approver to act decides.'],
        'two' => ['Two approvers', 'Two different approvers must approve.'],
        'all' => ['All approvers', 'Every approver in the list must approve.'],
    ];

    /** @return Collection<int, PlanChangeApprover> */
    public function list(): Collection
    {
        return PlanChangeApprover::with('user')->whereHas('user', fn ($q) => $q->where('role', UserRole::Admin))->orderBy('id')->get();
    }

    /** The approvers as users (the active ones). @return Collection<int, User> */
    public function users(): Collection
    {
        return $this->list()->map->user->filter(fn (User $u) => $u->is_active)->values();
    }

    /** Whoever the bell and the email for a new request go to: the approvers, or every active staff admin while there are none. @return Collection<int, User> */
    public function notifiables(): Collection
    {
        $users = $this->users();

        return $users->isNotEmpty() ? $users : User::where('role', UserRole::Admin)->where('is_active', true)->get();
    }

    public function isConfigured(): bool
    {
        return $this->users()->isNotEmpty();
    }

    public function canAct(User $user): bool
    {
        if (! $user->isAdmin()) {
            return false;
        }

        return ! $this->isConfigured() || $this->users()->contains('id', $user->id);
    }

    public function rule(): string
    {
        $rule = Setting::read('plan_change_approval_rule');

        return array_key_exists((string) $rule, self::RULES) ? $rule : 'any';
    }

    /** The number of approvals a request made now needs. */
    public function required(): int
    {
        $count = max(1, $this->users()->count());

        return match ($this->rule()) {
            'two' => min(2, $count),
            'all' => $count,
            default => 1,
        };
    }

    /** Staff admins who are not approvers yet. @return Collection<int, User> */
    public function candidates(): Collection
    {
        return User::where('role', UserRole::Admin)->where('is_active', true)->whereNotIn('id', PlanChangeApprover::pluck('user_id'))->orderBy('name')->get();
    }

    public function add(int $userId, User $by): void
    {
        $user = User::where('role', UserRole::Admin)->where('is_active', true)->find($userId);

        if (! $user) {
            throw ValidationException::withMessages(['approver' => 'Choose a staff admin (Empower team) user.']);
        }
        if (PlanChangeApprover::where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['approver' => "{$user->name} is already an approver."]);
        }

        PlanChangeApprover::create(['user_id' => $user->id, 'added_by' => $by->id]);

        ActivityLog::record('plan_change.approver_added', "{$by->name} added {$user->name} as a plan change approver.", user: $by, metadata: ['approver_id' => $user->id]);
    }

    public function remove(int $approverId, User $by): void
    {
        $approver = PlanChangeApprover::with('user')->find($approverId);

        if (! $approver) {
            return;
        }

        $approver->delete();

        ActivityLog::record('plan_change.approver_removed', "{$by->name} removed {$approver->user?->name} as a plan change approver.", user: $by, metadata: ['approver_id' => $approver->user_id]);
    }

    public function setRule(string $rule, User $by): void
    {
        if (! array_key_exists($rule, self::RULES)) {
            throw ValidationException::withMessages(['rule' => 'Choose an approval rule.']);
        }

        $old = $this->rule();
        Setting::write('plan_change_approval_rule', $rule);

        if ($old !== $rule) {
            ActivityLog::record('plan_change.rule_changed', "{$by->name} changed the plan change approval rule from \"".self::RULES[$old][0].'" to "'.self::RULES[$rule][0].'". It applies to new requests.', user: $by);
        }
    }
}
