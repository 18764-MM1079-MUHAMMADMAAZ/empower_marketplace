<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;

/**
 * Stamps users.last_login_at on every Marketplace sign-in (password, SSO or the post-payment
 * sign-in), for the Accounts & Users admin. A plain query, so updated_at is left alone.
 * Laravel finds this listener on its own from the type-hint on handle().
 */
class RecordLastLogin
{
    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            User::whereKey($event->user->getKey())->toBase()->update(['last_login_at' => now()]);
        }
    }
}
