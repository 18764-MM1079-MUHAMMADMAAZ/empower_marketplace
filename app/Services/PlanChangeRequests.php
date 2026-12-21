<?php

namespace App\Services;

use App\Enums\AdminEmail;
use App\Enums\UserRole;
use App\Mail\PackageChangeRequestMail;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\User;
use App\Notifications\PackageChangeRequestedNotification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Requests to move an account to another package. Nothing is charged or changed here. */
class PlanChangeRequests
{
    public function pending(Account $account): ?PlanChangeRequest
    {
        return PlanChangeRequest::with(['from', 'to', 'requestedBy'])->where('account_id', $account->id)->where('status', PlanChangeRequest::PENDING)->latest('id')->first();
    }

    /**
     * @param  ?Package  $current  the package on the account's newest live order, if any
     */
    public function request(Account $account, ?Package $current, int $toPackageId, ?string $cycle, string $effective, string $reason, ?string $note, User $by, bool $notify = true): PlanChangeRequest
    {
        $to = Package::where('is_active', true)->find($toPackageId);

        if (! $to) {
            throw ValidationException::withMessages(['pkg' => 'Pick a package.']);
        }
        if ($current && $current->id === $to->id) {
            throw ValidationException::withMessages(['pkg' => 'Pick a different package.']);
        }
        if (! in_array($reason, PlanChangeRequest::REASONS, true)) {
            throw ValidationException::withMessages(['reason' => 'Choose a reason.']);
        }
        if ($reason === 'Other' && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Add a note when the reason is Other.']);
        }
        if ($this->pending($account)) {
            throw ValidationException::withMessages(['pkg' => 'There is already a package change request waiting. Cancel it or mark it done first.']);
        }

        $request = PlanChangeRequest::create([
            'account_id' => $account->id, 'requested_by' => $by->id, 'from_package_id' => $current?->id, 'to_package_id' => $to->id,
            'billing_cycle' => in_array($cycle, ['monthly', 'annual'], true) ? $cycle : null, 'effective' => $effective === 'next' ? 'next' : 'now',
            'reason' => $reason, 'note' => filled($note) ? trim($note) : null,
        ]);

        $summary = ($current ? "{$current->name} → " : 'To ')."{$to->name}, ".($request->effective === 'next' ? 'on the next billed date' : 'now');

        ActivityLog::record('account.plan_change_requested', "Package change requested: {$summary}. Reason: {$reason}".($request->note ? " ({$request->note})" : '').'.', user: $by, subject: $account, metadata: ['account_id' => $account->id, 'request_id' => $request->id, 'to_package_id' => $to->id]);

        // The client's own My Account request already tells the admins (its email carries the package too).
        if (! $notify) {
            return $request;
        }

        $admins = User::where('role', UserRole::Admin)->where('is_active', true)->get();

        try {
            Notification::send($admins, new PackageChangeRequestedNotification($account, $by, $summary));
        } catch (Throwable $e) {
            report($e);
        }

        // Everyone who has not turned off the "Plan change requests" email.
        $admins->filter(fn (User $admin) => $admin->wantsEmail(AdminEmail::PlanChangeRequests))->each(function (User $admin) use ($request) {
            try {
                Mail::to($admin->email)->send(new PackageChangeRequestMail($request));
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $request;
    }

    public function resolve(PlanChangeRequest $request, string $status, User $by): void
    {
        if (! $request->isPending() || ! in_array($status, [PlanChangeRequest::DONE, PlanChangeRequest::CANCELLED], true)) {
            return;
        }

        // Only the first of two admins acting at once resolves it; the second finds it already closed.
        $claimed = PlanChangeRequest::whereKey($request->id)->where('status', $request->status)
            ->update(['status' => $status, 'resolved_by' => $by->id, 'resolved_at' => now()]);

        if ($claimed === 0) {
            return;
        }

        $request->refresh();

        $account = $request->account;
        ActivityLog::record($status === PlanChangeRequest::DONE ? 'account.plan_change_done' : 'account.plan_change_cancelled',
            ($status === PlanChangeRequest::DONE ? 'Package change marked as done' : 'Package change request cancelled').": {$request->from?->name} → {$request->to->name}.", user: $by, subject: $account, metadata: ['account_id' => $account->id, 'request_id' => $request->id]);
    }
}
