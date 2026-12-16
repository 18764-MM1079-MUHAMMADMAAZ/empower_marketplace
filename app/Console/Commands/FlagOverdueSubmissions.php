<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\IntakeSubmission;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

#[Signature('submissions:flag-overdue')]
#[Description('Tell the admins about submissions still waiting for review after the 5 business days the client was promised')]
class FlagOverdueSubmissions extends Command
{
    public function handle(): int
    {
        // Each submission is flagged once (a resubmission starts a new wait, so it can be flagged again).
        $overdue = IntakeSubmission::query()->overdue()
            ->where(fn ($q) => $q->whereNull('overdue_notified_at')->orWhereColumn('overdue_notified_at', '<', 'submitted_at'))
            ->with('order.user.practice')
            ->get();

        if ($overdue->isEmpty()) {
            $this->components->info('No overdue submissions.');

            return self::SUCCESS;
        }

        $names = $overdue->map(fn (IntakeSubmission $s) => $s->order?->user?->practice?->name ?: ($s->order?->user?->email ?? "Order #{$s->order_id}"))->take(5)->implode(', ');
        $more = $overdue->count() > 5 ? ' and '.($overdue->count() - 5).' more' : '';

        Notification::send(
            User::where('role', UserRole::Admin)->get(),
            new ClientNotification(
                'Submissions overdue for review',
                "{$overdue->count()} ".str('submission')->plural($overdue->count()).' past the '.IntakeSubmission::REVIEW_BUSINESS_DAYS." business day target: {$names}{$more}.",
                route('admin.submissions', ['status' => 'overdue']),
            ),
        );

        IntakeSubmission::whereKey($overdue->modelKeys())->update(['overdue_notified_at' => now()]);

        $this->components->info("Flagged {$overdue->count()} overdue submissions.");

        return self::SUCCESS;
    }
}
