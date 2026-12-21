<?php

namespace App\Notifications;

use App\Models\Account;
use App\Models\User;
use Illuminate\Notifications\Notification;

/** Database-only: the admin bell for a request to change an account's package. */
class PackageChangeRequestedNotification extends Notification
{
    public function __construct(public Account $account, public User $by, public string $summary) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Package change requested',
            'message' => "{$this->account->displayName()}: {$this->summary} (requested by {$this->by->name})",
            'url' => route('admin.accounts.show', $this->account).'#plan-change',
            'icon' => 'payment',
        ];
    }
}
