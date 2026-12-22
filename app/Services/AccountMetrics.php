<?php

namespace App\Services;

use App\Enums\AccountIntakeStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Models\Account;
use App\Models\IntakeEmail;
use App\Models\Order;
use App\Models\PlanChangeRequest;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The figures behind the Accounts & Users dashboard: one row per account (plan, providers, people,
 * intake status, reminder state) and the totals the dashboard cards add up from those rows.
 *
 * A row is a plain array so the dashboard can group and count it without further queries:
 *   account, source, plan (package name or null), pkgRequest (waiting PlanChangeRequest or null), providers, users, admins, intake (AccountIntakeStatus),
 *   step (0-3 or null), state (IntakeReminderState), admin (User|null), lastEmail (IntakeEmail|null), sent
 */
class AccountMetrics
{
    public function __construct(
        private AccountIntake $intake,
        private AccountRecipients $recipients,
        private IntakeReminders $reminders,
    ) {}

    /**
     * @param  string|null  $source  limit to one domain (talkehr, cch, marketplace); null = all
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(?string $source = null): Collection
    {
        $accounts = Account::query()
            ->when($source, fn ($q) => $q->where('source', $source))
            // Whole rows: the Accounts search and export read the practice's address, specialty,
            // EIN and the rest from here, and a narrowed select left those blank.
            ->with('practices')
            ->orderBy('name')
            ->get();

        $people = User::query()
            ->join('practices', 'practices.user_id', '=', 'users.id')
            ->whereIn('practices.account_id', $accounts->modelKeys())
            ->selectRaw('practices.account_id, count(users.id) as users, sum(case when users.is_practice_admin then 1 else 0 end) as admins')
            ->groupBy('practices.account_id')
            ->get()
            ->keyBy('account_id');

        $requests = PlanChangeRequest::with(['from', 'to'])->whereIn('status', [PlanChangeRequest::PENDING, PlanChangeRequest::MORE_INFO])->whereIn('account_id', $accounts->modelKeys())->latest('id')->get()->unique('account_id')->keyBy('account_id');

        return $accounts->map(function (Account $account) use ($people, $requests) {
            $submission = $this->intake->submission($account);
            $status = $this->intake->status($account, $submission);
            $contacts = $this->recipients->contacts($account);
            $state = $this->reminders->state($account, $submission, $contacts);
            $emails = $state->emails;

            return [
                'account' => $account,
                'source' => $account->source,
                'plan' => $this->planOf($account),
                'pkgRequest' => $requests[$account->id] ?? null,
                'providers' => (int) $account->practices->max('billable_providers_count'),
                'users' => (int) ($people[$account->id]->users ?? 0),
                'admins' => (int) ($people[$account->id]->admins ?? 0),
                'intake' => $status,
                'step' => $submission?->status === IntakeSubmissionStatus::Draft ? $this->intake->step($submission) : null,
                'state' => $state,
                'admin' => $contacts->first(),
                'lastEmail' => $emails->first(),
                'sent' => $emails->where('kind', IntakeEmail::REMINDER)->count(),
            ];
        });
    }

    /** The package name on the account's newest live order, or null when it has none. */
    private function planOf(Account $account): ?string
    {
        return $account->orders()
            ->whereIn('payment_status', Order::PAID_STATUSES)
            ->where('status', '!=', OrderStatus::Cancelled)
            ->whereNull('cancelled_at')
            ->with('package:id,name')
            ->latest('orders.id')
            ->first()?->package?->name;
    }
}
