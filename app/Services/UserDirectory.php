<?php

namespace App\Services;

use App\Models\IntakeEmail;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The rows behind Accounts & Users > Users: every user with their account's plan and intake status,
 * their Empower LMS role, and the intake emails they received. A row is a plain array so the page
 * can filter, group and sort it without more queries:
 *
 *   user, account (the AccountMetrics row, or null), role (staff|admin|client), lmsOn, lmsRole,
 *   lmsText, lastEmail (CarbonInterface|null), sent, due, canRemind
 */
class UserDirectory
{
    public function __construct(private AccountMetrics $metrics, private AccountRecipients $recipients) {}

    /** @return Collection<int, array<string, mixed>> */
    public function rows(): Collection
    {
        $accounts = $this->metrics->rows()->keyBy(fn (array $r) => $r['account']->id);

        $users = User::query()->with(['practice', 'account', 'lmsMemberships'])->get();

        $emails = IntakeEmail::query()
            ->selectRaw('user_id, max(sent_at) as last_at, sum(case when kind = ? then 1 else 0 end) as reminders', [IntakeEmail::REMINDER])
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        // Who an account's reminders actually reach, worked out once per account that can be reminded.
        $targets = [];

        return $users->map(function (User $user) use ($accounts, $emails, &$targets) {
            $row = $user->account ? ($accounts[$user->account->id] ?? null) : null;
            $live = $user->lmsMemberships->whereNull('suspended_at');
            $membership = $live->first();
            $e = $emails[$user->id] ?? null;

            $canRemind = false;
            if ($row && $row['state']->canRemind && $user->is_active) {
                $targets[$row['account']->id] ??= $this->recipients->targets($row['account'])->modelKeys();
                $canRemind = in_array($user->id, $targets[$row['account']->id], true);
            }

            return [
                'user' => $user,
                'account' => $row,
                'role' => $user->isAdmin() ? 'staff' : ($user->is_practice_admin ? 'admin' : 'client'),
                'lmsOn' => $membership !== null,
                'lmsRole' => $membership?->role,
                'lmsText' => $membership ? $membership->role->label().' · '.app(LmsOnboarding::class)->accessLabel($membership->manager_type)
                    : ($user->lmsMemberships->isNotEmpty() ? 'Disabled' : 'Not set up'),
                'lastEmail' => $e?->last_at ? Carbon::parse($e->last_at) : null,
                'sent' => (int) ($e->reminders ?? 0),
                'canRemind' => $canRemind,
                'due' => $canRemind && $row['state']->due,
            ];
        });
    }
}
