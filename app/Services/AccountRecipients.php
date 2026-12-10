<?php

namespace App\Services;

use App\Enums\LmsRole;
use App\Models\Account;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who an account's intake emails go to: its practice admins and its office manager. An account with
 * neither sends to everyone in it. Only people who can still sign in actually get an email.
 */
class AccountRecipients
{
    /** Everyone the emails are meant for, including inactive people (they count towards the "last email" record). */
    public function contacts(Account $account): Collection
    {
        $users = $account->users()->get();
        $officeManagers = $this->officeManagerIds($account);

        $contacts = $users->filter(fn (User $u) => $u->is_practice_admin || $officeManagers->contains($u->id));

        return $contacts->isNotEmpty() ? $contacts->values() : $users->values();
    }

    /** The people who actually get the emails: contacts who can sign in. */
    public function targets(Account $account): Collection
    {
        return $this->contacts($account)->filter(fn (User $u) => $u->is_active)->values();
    }

    /** "Admin" or "Office manager", for the Sent to lists. */
    public function roleLabel(Account $account, User $user): string
    {
        return match (true) {
            (bool) $user->is_practice_admin => 'Admin',
            $this->officeManagerIds($account)->contains($user->id) => 'Office manager',
            default => 'Client',
        };
    }

    /** @return Collection<int, int> */
    private function officeManagerIds(Account $account): Collection
    {
        $lmsPractice = LmsPractice::where('source', $account->source)
            ->where('external_practice_id', (string) $account->external_practice_id)
            ->first();

        if (! $lmsPractice) {
            return collect();
        }

        return LmsMembership::where('lms_practice_id', $lmsPractice->id)
            ->where('role', LmsRole::OfficeManager)
            ->pluck('user_id');
    }
}
