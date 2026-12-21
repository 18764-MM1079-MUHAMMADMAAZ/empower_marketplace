<?php

namespace App\Notifications;

use App\Models\Account;
use App\Models\PlanChangeRequest;
use App\Models\User;
use Illuminate\Notifications\Notification;

/** Database-only — the admin bell for a My Account "Request a change"; the email
 *  (PlanChangeRequestMail) is sent separately at the same call site. */
class PlanChangeRequestedNotification extends Notification
{
    public function __construct(public User $client, public string $summary, public ?Account $account = null, public ?PlanChangeRequest $request = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Plan change requested',
            'message' => "{$this->client->name}: {$this->summary}",
            // A package change lands on the request in the account's Plan card; the other changes on the user.
            'url' => $this->request ? route('admin.plan-changes.show', $this->request) : ($this->account ? route('admin.accounts.show', $this->account).'#plan-change' : route('admin.users.edit', $this->client)),
            'icon' => 'payment',
        ];
    }
}
