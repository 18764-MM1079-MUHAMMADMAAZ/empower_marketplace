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
            ...$agreement,
        ]);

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

    /**
     * The Empower team's answer to a client's request: approve it (it then starts on its own date), ask the
     * client for more information, or reject it. The client sees the answer and any comment on the Plan card,
     * in the bell and by email. Nothing is charged here.
     *
     * @param  'approve'|'more_info'|'reject'  $decision
     */
    public function decide(PlanChangeRequest $request, string $decision, ?string $comment, User $by): PlanChangeRequest
    {
        $status = ['approve' => PlanChangeRequest::APPROVED, 'more_info' => PlanChangeRequest::MORE_INFO, 'reject' => PlanChangeRequest::REJECTED][$decision] ?? null;
        $comment = filled($comment) ? trim($comment) : null;

        if ($status === null || ! $request->change_type || ! $request->isOpen()) {
            throw ValidationException::withMessages(['decision' => 'This request has already been handled.']);
        }
        if ($status !== PlanChangeRequest::APPROVED && $comment === null) {
            throw ValidationException::withMessages(['comment' => $status === PlanChangeRequest::REJECTED ? 'Say why the request is rejected. The client will see this.' : 'Say what you need from the client. They will see this.']);
        }
        if ($comment !== null && mb_strlen($comment) > 1000) {
            throw ValidationException::withMessages(['comment' => 'Keep the comment under 1,000 characters.']);
        }
        if ($status === PlanChangeRequest::APPROVED) {
            app(PackageChangeOrders::class)->assertCanApply($request);
        }

        // Only the first of two admins acting at once decides; the second finds it already answered.
        $claimed = PlanChangeRequest::whereKey($request->id)->where('status', $request->status)->update([
            'status' => $status, 'admin_comment' => $comment, 'decided_at' => now(), 'resolved_by' => $by->id,
            'resolved_at' => $status === PlanChangeRequest::REJECTED ? now() : null,
        ]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['decision' => 'This request has already been handled.']);
        }

        $request->refresh();
        $account = $request->account;
        $on = $request->effective_on?->format('M j, Y');
        $label = ['approved' => 'approved', 'more_info' => 'more information requested', 'rejected' => 'rejected'][$status];

        ActivityLog::record(
            ['approved' => 'plan.change_approved', 'more_info' => 'plan.change_info_requested', 'rejected' => 'plan.change_rejected'][$status],
            "Plan change {$label}: {$request->from?->name} → {$request->to->name}".($status === PlanChangeRequest::APPROVED && $on ? ", starts {$on}" : '').($comment ? ". Comment: {$comment}" : '').'.',
            user: $by, order: app(PackageChangeOrders::class)->currentOrder($request), subject: $account, metadata: ['account_id' => $account->id, 'request_id' => $request->id],
        );

        $this->tellClient($request, applied: false);

        return $request;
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
                    $count++;
                } catch (ValidationException $e) {
                    PlanChangeRequest::whereKey($request->id)->where('status', PlanChangeRequest::APPROVED)->update(['status' => PlanChangeRequest::PENDING, 'decided_at' => null]);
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
