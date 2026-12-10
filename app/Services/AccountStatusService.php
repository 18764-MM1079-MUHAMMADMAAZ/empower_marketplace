<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Jobs\SyncLmsAccess;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Suspend, set inactive or reactivate an account (a practice and all its people). Every change needs
 * a reason (and a note for "Other") and is written to the Activity Log with the admin who made it.
 *
 *   Suspended: nobody in the account can sign in, they lose LMS access, and reminders pause.
 *   Inactive:  the same, and the account's subscriptions are no longer renewed.
 *   Active:    back to normal.
 */
class AccountStatusService
{
    /** The reasons an admin can pick for each status (the prototype's lists). */
    public const REASONS = [
        'suspended' => ['Payment failed', 'Fake or not genuine details', 'Compliance concern', 'Practice request', 'Other'],
        'inactive' => ['Practice closed', 'Subscription cancelled', 'Duplicate account', 'Moved to another account', 'Other'],
        'active' => ['Payment received', 'Issue resolved', 'Practice request', 'Other'],
    ];

    public function change(Account $account, AccountStatus $to, string $reason, ?string $note, User $admin): void
    {
        $from = $account->status;

        if ($from === $to) {
            throw ValidationException::withMessages(['status' => "The account is already {$to->label()}."]);
        }

        if (! in_array($reason, self::REASONS[$to->value], true)) {
            throw ValidationException::withMessages(['reason' => 'Choose a reason.']);
        }

        if ($reason === 'Other' && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Add a note when the reason is Other.']);
        }

        DB::transaction(function () use ($account, $from, $to, $reason, $note, $admin) {
            $account->update([
                'status' => $to,
                'status_reason' => $reason,
                'status_note' => filled($note) ? trim($note) : null,
                'status_changed_at' => now(),
                'status_changed_by' => $admin->id,
            ]);

            ActivityLog::record(
                'account.'.($to === AccountStatus::Active ? 'reactivated' : $to->value),
                match ($to) {
                    AccountStatus::Suspended => "Account {$account->displayName()} suspended: {$reason}.",
                    AccountStatus::Inactive => "Account {$account->displayName()} set to inactive: {$reason}.",
                    AccountStatus::Active => "Account {$account->displayName()} reactivated: {$reason}.",
                },
                user: $admin,
                subject: $account,
                metadata: ['account_id' => $account->id, 'from' => $from->value, 'to' => $to->value, 'reason' => $reason, 'note' => $account->status_note],
            );
        });

        // Their LMS accounts follow: off while the account is not active, back on afterwards.
        $account->users()->get()->filter(fn (User $user) => $user->touchesLms())
            ->each(fn (User $user) => SyncLmsAccess::dispatch($user));
    }
}
