<?php

namespace App\Services;

use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Lead;
use App\Models\LmsMembership;
use App\Models\Order;
use App\Models\PaymentLog;
use App\Models\PlanChangeRequestEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Deletes a user together with their practice logo and order files, and logs it. */
class UserRemoval
{
    /** @return string "Name (email)" of the person who was removed */
    public function delete(User $user, User $by): string
    {
        if ($user->is($by)) {
            throw ValidationException::withMessages(['delete' => "You can't delete your own account."]);
        }

        $label = "{$user->name} ({$user->email})";

        // PROTECT_COMPLIANCE_RECORDS on (go-live): a user whose orders are compliance evidence is
        // deactivated, never deleted, and the admin is told why. Off (testing): everything goes.
        if ($user->orders->contains(fn (Order $order) => $order->isProtectedFromDeletion())) {
            throw ValidationException::withMessages(['protected' => true, 'delete' => "{$label} has orders and compliance records (a paid plan, a submitted intake or generated documents), so they can't be deleted. Deactivate the user instead."]);
        }

        if ($user->practice?->logo_path) {
            Storage::disk('local')->delete($user->practice->logo_path);
        }

        foreach ($user->orders as $order) {
            $order->deleteCascadingFiles();
        }

        $userId = $user->id;
        $email = $user->email;
        $orderIds = $user->orders->pluck('id');
        $accountId = $user->practice?->account_id;
        $membershipIds = $user->lmsMemberships()->pluck('id');

        DB::transaction(function () use ($user, $userId, $email, $orderIds, $accountId, $membershipIds) {
            // Before the user goes: deleting them blanks the user and order links these entries are found by.
            $this->purge($userId, $email, $orderIds, $membershipIds);
            $user->delete();

            if ($accountId !== null && ! DB::table('practices')->where('account_id', $accountId)->exists()) {
                Account::whereKey($accountId)->delete();
            }
        });

        ActivityLog::record('user.deleted', "{$label} was deleted.", user: $by);

        return $label;
    }

    /**
     * What the database does not remove on its own (it only blanks the link in payment logs, keeps LMS
     * memberships, and has no foreign key on notifications or sessions): the user's payment log entries,
     * notifications, sessions, reset tokens, LMS memberships, marketing lead and plan-change history. The
     * Activity Log is append-only by a database rule, so its entries stay; they no longer point at the user.
     */
    private function purge(int $userId, string $email, $orderIds, $membershipIds): void
    {
        PaymentLog::where(fn ($q) => $q->where('user_id', $userId)->orWhereIn('order_id', $orderIds))->delete();
        PlanChangeRequestEvent::where('user_id', $userId)->delete();
        LmsMembership::whereIn('id', $membershipIds)->delete();
        Lead::where('email', $email)->delete();
        DB::table('notifications')->where('notifiable_type', User::class)->where('notifiable_id', $userId)->delete();
        DB::table('sessions')->where('user_id', $userId)->delete();
        DB::table('password_reset_tokens')->where('email', $email)->delete();
    }
}
