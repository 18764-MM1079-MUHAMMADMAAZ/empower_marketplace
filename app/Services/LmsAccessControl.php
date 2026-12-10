<?php

namespace App\Services;

use App\Jobs\SyncLmsAccess;
use App\Models\ActivityLog;
use App\Models\User;

/** The admin's switch for a person's Empower LMS access, separate from their Marketplace login. */
class LmsAccessControl
{
    /** @return bool whether anything changed */
    public function set(User $user, bool $enabled, User $by): bool
    {
        if ($enabled === ($user->lms_blocked_at === null)) {
            return false;
        }

        $user->update(['lms_blocked_at' => $enabled ? null : now()]);

        ActivityLog::record($enabled ? 'lms.access_enabled' : 'lms.access_disabled', 'Empower LMS access turned '.($enabled ? 'on' : 'off')." for {$user->email} by {$by->name}.", user: $user, metadata: ['changed_by' => $by->id]);

        // The LMS account follows: suspended, or brought back with all training history.
        SyncLmsAccess::dispatch($user);

        return true;
    }
}
