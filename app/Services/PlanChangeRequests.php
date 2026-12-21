<?php

namespace App\Services;

use App\Enums\AdminEmail;
use App\Enums\UserRole;
use App\Mail\ClientPlanChangeDecisionMail;
use App\Mail\PackageChangeRequestMail;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\User;
use App\Notifications\ClientNotification;
use App\Notifications\PackageChangeRequestedNotification;
use App\Notifications\PlanChangeRequestedNotification;
use Illuminate\Support\Collection;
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

    /** The account's request that is still open: waiting, with a question for the client, or approved and not yet in effect. */
    public function open(Account $account): ?PlanChangeRequest
    {
        return PlanChangeRequest::with(['from', 'to', 'requestedBy'])->where('account_id', $account->id)->whereIn('status', [PlanChangeRequest::PENDING, PlanChangeRequest::MORE_INFO, PlanChangeRequest::APPROVED])->latest('id')->first();
    }

    /**
     * @param  ?Package  $current  the package on the account's newest live order, if any
     */
    public function request(Account $account, ?Package $current, int $toPackageId, ?string $cycle, string $effective, string $reason, ?string $note, User $by, bool $notify = true, array $agreement = []): PlanChangeRequest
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
        if ($this->open($account)) {
            throw ValidationException::withMessages(['pkg' => 'There is already a package change request waiting. Cancel it or mark it done first.']);
        }

        $request = PlanChangeRequest::create([
            'account_id' => $account->id, 'requested_by' => $by->id, 'from_package_id' => $current?->id, 'to_package_id' => $to->id,
            'billing_cycle' => in_array($cycle, ['monthly', 'annual'], true) ? $cycle : null, 'effective' => $effective === 'next' ? 'next' : 'now',
            'reason' => $reason, 'note' => filled($note) ? trim($note) : null,
            'approvals_required' => app(PlanChangeApprovers::class)->required(),
            ...$agreement,
        ]);
        $this->log($request, 'requested', ($request->change_type ? 'Requested '.$request->change_type.' ' : 'Requested ')."{$current?->name} → {$to->name}".($request->terms_version ? "; agreed to {$request->change_type} terms {$request->terms_version}" : ''), $by);

        $summary = ($current ? "{$current->name} → " : 'To ')."{$to->name}, ".($request->effective_on ? 'from '.$request->effective_on->format('M j, Y') : ($request->effective === 'next' ? 'on the next billed date' : 'now'));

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
        if (! ($request->isOpen() || $request->isApproved()) || ! in_array($status, [PlanChangeRequest::DONE, PlanChangeRequest::CANCELLED], true)) {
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

    /** One line in the request's history. */
    public function log(PlanChangeRequest $request, string $kind, string $message, ?User $by = null): void
    {
        $request->events()->create(['user_id' => $by?->id, 'kind' => $kind, 'message' => $message]);
    }

    /** The bell for a new request, to the approvers (or every staff admin while there are none), opening the request itself. */
    public function announce(PlanChangeRequest $request, string $summary): Collection
    {
        $recipients = app(PlanChangeApprovers::class)->notifiables();

        try {
            Notification::send($recipients, new PlanChangeRequestedNotification($request->requestedBy, $summary, $request->account, $request));
        } catch (Throwable $e) {
            report($e);
        }

        $this->log($request, 'system', 'Notified approvers: '.$recipients->pluck('name')->implode(', '));

        return $recipients;
    }

    /** Records that an approver opened the request (once in a while per person, not on every refresh). */
    public function viewed(PlanChangeRequest $request, User $by): void
    {
        $recent = $request->events()->where('kind', 'viewed')->where('user_id', $by->id)->where('created_at', '>=', now()->subMinutes(30))->exists();

        if (! $recent) {
            $this->log($request, 'viewed', 'Viewed the request', $by);
        }
    }

    /**
     * An approver's answer to a client's request: approve it (when enough approvers have, it starts on its
     * date), ask the client for more information, or reject it. The client sees the answer and any comment on
     * the Plan card, in the bell and by email. Nothing is charged here.
     *
     * @param  'approve'|'more_info'|'reject'  $decision
     */
    public function decide(PlanChangeRequest $request, string $decision, ?string $comment, User $by): PlanChangeRequest
    {
        $status = ['approve' => PlanChangeRequest::APPROVED, 'more_info' => PlanChangeRequest::MORE_INFO, 'reject' => PlanChangeRequest::REJECTED][$decision] ?? null;
        $comment = filled($comment) ? trim($comment) : null;

        if (! app(PlanChangeApprovers::class)->canAct($by)) {
            throw ValidationException::withMessages(['decision' => 'Only plan change approvers can decide on requests.']);
        }
        if ($status === null || ! $request->change_type || ! $request->isOpen()) {
            throw ValidationException::withMessages(['decision' => 'This request has already been handled.']);
        }
        if ($status !== PlanChangeRequest::APPROVED && $comment === null) {
            throw ValidationException::withMessages(['comment' => $status === PlanChangeRequest::REJECTED ? 'Say why the request is rejected. The practice will see this.' : 'Say what you need from the practice. They will see this.']);
        }
        if ($comment !== null && mb_strlen($comment) > 1000) {
            throw ValidationException::withMessages(['comment' => 'Keep the comment under 1,000 characters.']);
        }

        $account = $request->account;
        $order = app(PackageChangeOrders::class)->currentOrder($request);
        $quote = $comment ? " Comment: “{$comment}”" : '';
        $route = "{$request->from?->name} → {$request->to->name}";

        if ($status === PlanChangeRequest::APPROVED) {
            app(PackageChangeOrders::class)->assertCanApply($request);

            if ($request->approvals()->where('user_id', $by->id)->exists()) {
                throw ValidationException::withMessages(['decision' => 'You have already approved this request.']);
            }

            $request->approvals()->create(['user_id' => $by->id, 'comment' => $comment]);
            $have = $request->approvals()->count();
            $need = $request->approvalsNeeded();

            // Not enough approvers yet: it stays pending and shows "1 of 2".
            if ($have < $need) {
                $this->log($request, 'approval', "Approved ({$have} of {$need}).{$quote}", $by);
                ActivityLog::record('plan.change_approved', "{$by->name} approved the plan change {$route} ({$have} of {$need} approvals).{$quote}", user: $by, order: $order, subject: $account, metadata: ['account_id' => $account->id, 'request_id' => $request->id]);

                return $request->refresh();
            }
        }

        // Only the first of two approvers acting at once decides; the second finds it already answered.
        $claimed = PlanChangeRequest::whereKey($request->id)->where('status', $request->status)->update([
            'status' => $status, 'admin_comment' => $comment, 'decided_at' => now(), 'resolved_by' => $by->id,
            'resolved_at' => $status === PlanChangeRequest::REJECTED ? now() : null,
        ]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['decision' => 'This request has already been handled.']);
        }

        $request->refresh();
        $on = $request->effective_on?->format('M j, Y');
        $label = ['approved' => 'Approved', 'more_info' => 'Requested more information', 'rejected' => 'Rejected'][$status];

        $this->log($request, 'decision', $label.($status === PlanChangeRequest::APPROVED && $on ? ". Scheduled for {$on}" : '').".{$quote}", $by);
        ActivityLog::record(
            ['approved' => 'plan.change_approved', 'more_info' => 'plan.change_info_requested', 'rejected' => 'plan.change_rejected'][$status],
            "{$by->name} ".strtolower($label)." the plan change {$route}".($status === PlanChangeRequest::APPROVED && $on ? ", starts {$on}" : '').".{$quote}",
            user: $by, order: $order, subject: $account, metadata: ['account_id' => $account->id, 'request_id' => $request->id],
        );

        $this->tellClient($request, applied: false);

        return $request;
    }

    /** An approver cancels a change that was approved but has not started; the practice is told. */
    public function cancelScheduled(PlanChangeRequest $request, User $by): void
    {
        if (! app(PlanChangeApprovers::class)->canAct($by)) {
            throw ValidationException::withMessages(['decision' => 'Only plan change approvers can cancel a scheduled change.']);
        }

        $claimed = PlanChangeRequest::whereKey($request->id)->where('status', PlanChangeRequest::APPROVED)
            ->update(['status' => PlanChangeRequest::CANCELLED, 'resolved_by' => $by->id, 'resolved_at' => now()]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['decision' => 'This change is no longer scheduled.']);
        }

        $request->refresh();
        $account = $request->account;

        $this->log($request, 'decision', "Cancelled the scheduled {$request->change_type}.", $by);
        ActivityLog::record('plan.change_cancelled', "{$by->name} cancelled the scheduled {$request->change_type} {$request->from?->name} → {$request->to->name}. The plan stays as it is.", user: $by, order: app(PackageChangeOrders::class)->currentOrder($request), subject: $account, metadata: ['account_id' => $account->id, 'request_id' => $request->id]);

        $this->tellClient($request, applied: false);
    }

    /** Requests still waiting for an approver for two days or more get a reminder (the bell) every two days. */
    public function remindDue(): int
    {
        $count = 0;

        PlanChangeRequest::where('status', PlanChangeRequest::PENDING)->whereNotNull('change_type')->where('created_at', '<=', now()->subDays(2))
            ->eachById(function (PlanChangeRequest $request) use (&$count) {
                if ($request->events()->where('kind', 'reminder')->where('created_at', '>', now()->subDays(2))->exists()) {
                    return;
                }

                $days = (int) $request->created_at->diffInDays(now());
                $to = app(PlanChangeApprovers::class)->notifiables();

                try {
                    Notification::send($to, new ClientNotification('Plan change still waiting', "{$request->account->displayName()}: {$request->change_type} to {$request->to->name} has waited {$days} days.", route('admin.plan-changes.show', $request)));
                } catch (Throwable $e) {
                    report($e);
                }

                $this->log($request, 'reminder', "Reminder to approvers: request pending for {$days} days");
                $count++;
            });

        return $count;
    }

    /** The bell and the email for the person who asked. A failed notice never undoes the decision. */
    public function tellClient(PlanChangeRequest $request, bool $applied): void
    {
        $client = $request->requestedBy;

        if (! $client) {
            return;
        }

        $kind = $request->change_type === 'downgrade' ? 'Downgrade' : 'Upgrade';
        $to = $request->to->name;
        $on = $request->effective_on?->format('M j, Y');

        [$title, $message] = match (true) {
            $applied => ["{$kind} to {$to} is now in effect", "Your plan is now {$to}."],
            $request->status === PlanChangeRequest::APPROVED => ["{$kind} to {$to} approved", "It starts on {$on}. Until then you keep your current package."],
            $request->status === PlanChangeRequest::CANCELLED => ["{$kind} to {$to} cancelled", 'The scheduled change was cancelled. Your plan stays as it is.'],
            $request->status === PlanChangeRequest::REJECTED => ["{$kind} to {$to} not approved", $request->admin_comment ?: 'Your plan stays as it is.'],
            default => ["More information needed for your {$kind} to {$to}", $request->admin_comment ?: 'Open Plan to read what the Empower team asked.'],
        };

        try {
            $client->notify(new ClientNotification($title, $message, route('account').'#plan'));
        } catch (Throwable $e) {
            report($e);
        }

        try {
            Mail::to($client->email)->queue(new ClientPlanChangeDecisionMail($request, $applied));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Approved requests whose start date has come become the new order, ready for the next renewal. */
    public function applyDue(PackageChangeOrders $orders): int
    {
        $count = 0;

        PlanChangeRequest::where('status', PlanChangeRequest::APPROVED)->whereDate('effective_on', '<=', now(config('app.timezone'))->toDateString())
            ->eachById(function (PlanChangeRequest $request) use ($orders, &$count) {
                try {
                    $admin = User::find($request->resolved_by) ?? User::where('role', UserRole::Admin)->where('is_active', true)->orderBy('id')->first();
                    $orders->approve($request, $admin);
                    $this->tellClient($request->refresh(), applied: true);
                    $this->log($request, 'system', 'The '.$request->change_type.' started: the account is now on '.$request->to->name);
                    $count++;
                } catch (ValidationException $e) {
                    if (PlanChangeRequest::whereKey($request->id)->where('status', PlanChangeRequest::APPROVED)->update(['status' => PlanChangeRequest::PENDING, 'decided_at' => null])) {
                        $request->approvals()->delete();
                        $this->log($request, 'system', 'It could not start on its date, so it is waiting for an approver again: '.collect($e->errors())->flatten()->first());
                    }
                    // It cannot be applied any more (package withdrawn, account already moved): the Empower team sees it and decides.
                    ActivityLog::record('plan.change_apply_failed', 'The approved plan change could not start on its date: '.collect($e->errors())->flatten()->first(), subject: $request->account, metadata: ['account_id' => $request->account_id, 'request_id' => $request->id]);
                    Notification::send(User::where('role', UserRole::Admin)->where('is_active', true)->get(), new ClientNotification('Approved plan change could not start', "{$request->account->displayName()}: ".collect($e->errors())->flatten()->first(), route('admin.accounts.show', $request->account).'#plan-change'));
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $count;
    }
}
