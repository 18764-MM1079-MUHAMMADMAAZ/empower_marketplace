<?php

namespace App\Notifications;

use App\Models\SpecialistCallRequest;
use Illuminate\Notifications\Notification;

/** Database-only — the matching email (NewSpecialistCallRequestMail) is sent separately at the
 *  same call site; this just also surfaces the event in the admin notification bell. */
class NewSpecialistCallRequestNotification extends Notification
{
    public function __construct(public SpecialistCallRequest $callRequest) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Call requested',
            'message' => $this->callRequest->callerName().' requested a specialist call'.($this->callRequest->callTime() ? ': '.$this->callRequest->callTime().'.' : '.'),
            'url' => route('admin.specialist-calls'),
            'icon' => 'call',
        ];
    }
}
