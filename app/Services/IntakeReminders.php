<?php

namespace App\Services;

use App\Enums\AccountIntakeStatus;
use App\Enums\AccountStatus;
use App\Enums\ReminderCategory;
use App\Models\Account;
use App\Models\IntakeEmail;
use App\Models\IntakeSubmission;
use App\Models\ReminderSetting;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The reminder rules of the Accounts & Users admin (guide section 4.3). Only Incomplete and Sent back
 * intakes are chased (an intake nobody has opened yet is Incomplete) and finished intakes get nothing.
 *
 *   start   = when it was sent back (Sent back), else the first invitation, else when the account was made
 *   every   = the first period's interval while the intake is younger than the window, else the later one
 *   since   = days since the last email of any kind to the account's contacts
 *   due     = the schedule is on and (nothing sent yet, or since >= every)
 */
class IntakeReminders
{
    public function __construct(
        private AccountIntake $intake,
        private AccountRecipients $recipients,
    ) {}

    /** The category's schedule, with the account's own days replacing the default ones if it has them. */
    public function scheduleFor(Account $account, ReminderSetting $setting): IntakeReminderSchedule
    {
        return new IntakeReminderSchedule(
            $account->reminder_window_days ?? $setting->window_days,
            $account->reminder_every_days ?? $setting->every_days,
            $account->reminder_after_every_days ?? $setting->after_every_days,
        );
    }

    /**
     * @param  IntakeSubmission|null|false  $submission  the account's submission when the caller already has it (null = none), false to look it up
     * @param  Collection<int, User>|null  $contacts  the account's contacts when the caller already has them
     */
    public function state(Account $account, IntakeSubmission|null|false $submission = false, ?Collection $contacts = null): IntakeReminderState
    {
        $submission = $submission === false ? $this->intake->submission($account) : $submission;
        $status = $this->intake->status($account, $submission);
        $category = ReminderCategory::tryFrom((string) $status->reminderCategory());
        $contacts ??= $this->recipients->contacts($account);

        $emails = IntakeEmail::whereIn('user_id', $contacts->modelKeys())->orderByDesc('sent_at')->orderByDesc('id')->get();
        $last = $emails->first()?->sent_at;
        $started = $this->startedAt($account, $status, $submission?->reviewed_at, $emails);
        $age = $this->daysSince($started);
        $since = $last ? $this->daysSince($last) : null;

        $canRemind = $category !== null
            && $account->status === AccountStatus::Active
            && $contacts->contains(fn ($u) => $u->is_active);

        $setting = $category ? ReminderSetting::for($category) : null;
        $schedule = $setting ? $this->scheduleFor($account, $setting) : null;
        $every = $schedule?->everyAt($age) ?? 0;
        $scheduled = $canRemind && $setting->enabled && $every > 0;
        $due = $scheduled && ($since === null || $since >= $every);

        return new IntakeReminderState(
            category: $category?->value,
            canRemind: $canRemind,
            scheduled: $scheduled,
            due: $due,
            nextInDays: ! $scheduled ? null : ($since === null ? 0 : max(0, $every - $since)),
            startedAt: $started,
            ageDays: $age,
            everyDays: $every,
            lastEmailAt: $last,
            daysSinceLastEmail: $since,
            emails: $emails,
        );
    }

    private function startedAt(Account $account, AccountIntakeStatus $status, ?CarbonInterface $reviewedAt, $emails): CarbonInterface
    {
        if ($status === AccountIntakeStatus::SentBack) {
            $sentBack = $emails->firstWhere('kind', IntakeEmail::SENT_BACK)?->sent_at ?? $reviewedAt;

            if ($sentBack) {
                return $sentBack;
            }
        }

        // The first invitation (the list is newest first, so the last one).
        return $emails->where('kind', IntakeEmail::INVITATION)->last()?->sent_at ?? $account->created_at;
    }

    private function daysSince(CarbonInterface $date): int
    {
        return (int) abs(now()->startOfDay()->diffInDays($date->copy()->startOfDay()));
    }
}
