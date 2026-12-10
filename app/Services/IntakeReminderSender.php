<?php

namespace App\Services;

use App\Enums\AccountStatus;
use App\Enums\ReminderCategory;
use App\Mail\IntakeReminderMail;
use App\Models\Account;
use App\Models\ReminderSetting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Sends intake reminders. Each email is filled in for its recipient and logged to the account's email
 * history when it goes out (see LogIntakeEmail), which is what the schedule counts from.
 */
class IntakeReminderSender
{
    public function __construct(
        private IntakeReminders $reminders,
        private AccountRecipients $recipients,
        private IntakeReminderEmail $email,
    ) {}

    /**
     * Sends the account's reminder now, whatever the schedule says (the Remind button).
     * Only while the intake is with the practice and someone active can be emailed.
     *
     * @return int how many emails were sent
     */
    public function send(Account $account): int
    {
        $state = $this->reminders->state($account);
        $category = ReminderCategory::tryFrom((string) $state->category);

        if (! $category || ! $state->canRemind) {
            return 0;
        }

        $setting = ReminderSetting::for($category);
        $sent = 0;

        foreach ($this->recipients->targets($account) as $user) {
            $this->deliver($user, $setting, $category, $account);
            $sent++;
        }

        return $sent;
    }

    /**
     * Sends the reminder now to the chosen people (bulk "Send reminder" on Users). Each one must be
     * someone the account's reminders go to and who can sign in, on an account that can be reminded.
     *
     * @param  Collection<int, User>  $users
     * @return int how many emails were sent
     */
    public function sendToUsers(Collection $users): int
    {
        $sent = 0;

        foreach ($users->filter(fn (User $u) => $u->account)->groupBy(fn (User $u) => $u->account->id) as $group) {
            $account = $group->first()->account;
            $state = $this->reminders->state($account);
            $category = ReminderCategory::tryFrom((string) $state->category);

            if (! $category || ! $state->canRemind) {
                continue;
            }

            $setting = ReminderSetting::for($category);

            foreach ($this->recipients->targets($account)->whereIn('id', $group->modelKeys()) as $user) {
                $this->deliver($user, $setting, $category, $account);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Sends every reminder that is due today (the daily job and "Send N due reminders").
     *
     * @param  ?ReminderCategory  $only  limit to one category
     * @return array{accounts: int, emails: int}
     */
    public function sendDue(?ReminderCategory $only = null): array
    {
        $accounts = 0;
        $emails = 0;

        Account::where('status', AccountStatus::Active)->each(function (Account $account) use ($only, &$accounts, &$emails) {
            $state = $this->reminders->state($account);

            if (! $state->due || ($only && $state->category !== $only->value)) {
                return;
            }

            $count = $this->send($account);
            $accounts += $count > 0 ? 1 : 0;
            $emails += $count;
        });

        return ['accounts' => $accounts, 'emails' => $emails];
    }

    /** A test of a draft that goes only to the admin who asked, and is not logged to any account. */
    public function sendTest(User $admin, ReminderCategory $category, string $subject, string $body, ?Account $sample = null): void
    {
        $values = $this->email->values($sample, $admin);

        Mail::to($admin->email)->send(new IntakeReminderMail(
            $this->email->fill($subject, $values), $this->email->paragraphs($body, $values), $category, isTest: true,
        ));
    }

    private function deliver(User $user, ReminderSetting $setting, ReminderCategory $category, Account $account): void
    {
        $values = $this->email->values($account, $user);

        Mail::to($user->email)->send(new IntakeReminderMail(
            $this->email->fill($setting->subject, $values), $this->email->paragraphs($setting->body, $values), $category,
        ));
    }
}
