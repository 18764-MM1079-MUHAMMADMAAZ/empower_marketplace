<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Mail\WelcomeCredentialsMail;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Adds people to an existing account, and changes their role or sign-in from the account page. */
class AccountUsers
{
    /**
     * A new person joins the account: they get a practice row that points at it (copied from the
     * account's main practice, so the details stay shared) and a welcome email with a temporary password.
     */
    public function add(Account $account, string $name, string $email, bool $admin, User $by): User
    {
        $main = $account->practices()->orderBy('id')->first();
        $password = Str::password(16);

        $user = DB::transaction(function () use ($account, $main, $name, $email, $admin, $password) {
            $user = User::create([
                'name' => $name, 'email' => $email, 'password' => $password, 'role' => UserRole::Client, 'user_type' => 'actual',
                'is_active' => true, 'is_practice_admin' => $admin, 'must_change_password' => true,
            ]);

            Practice::create([
                'user_id' => $user->id,
                'account_id' => $account->id,
                'name' => $main?->name ?? $account->displayName(),
                'legal_practice_name' => $main?->legal_practice_name,
                'specialty' => $main?->specialty,
                'address' => $main?->address,
                'billable_providers_count' => $main?->billable_providers_count ?? 1,
                'source_system' => $main?->source_system,
                'external_practice_id' => $main?->external_practice_id,
            ]);

            return $user;
        });

        ActivityLog::record('account.user_added', "{$user->name} ({$user->email}) was added to {$account->displayName()} as ".($admin ? 'an admin' : 'a client').'.', user: $by, subject: $account, metadata: ['user_id' => $user->id]);
        Mail::to($user->email)->queue(new WelcomeCredentialsMail($user, $password));

        return $user;
    }

    public function setRole(User $user, bool $admin, User $by): void
    {
        if ((bool) $user->is_practice_admin === $admin) {
            return;
        }

        $user->forceFill(['is_practice_admin' => $admin])->save();
        $this->log($user, 'role', 'Role changed to '.($admin ? 'Admin' : 'Client').' by the Empower team', $by);
    }

    public function setActive(User $user, bool $active, User $by): void
    {
        if ((bool) $user->is_active === $active) {
            return;
        }

        $user->forceFill(['is_active' => $active])->save();

        // Turning a login off ends that person's sessions on every device straight away.
        if (! $active && config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
        $this->log($user, 'login', 'Login '.($active ? 'turned on' : 'turned off').' by the Empower team', $by);
    }

    private function log(User $user, string $what, string $message, User $by): void
    {
        $account = $user->account;

        // Shown to the client in My Account > Activity Log, and on the account's own log.
        ActivityLog::record("account.user_{$what}_changed", $message, user: $by, subject: $account ?? $user, metadata: ['user_id' => $user->id]);
    }
}
