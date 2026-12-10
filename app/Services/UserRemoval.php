<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;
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

        if ($user->practice?->logo_path) {
            Storage::disk('local')->delete($user->practice->logo_path);
        }

        foreach ($user->orders as $order) {
            $order->deleteCascadingFiles();
        }

        $user->delete();

        ActivityLog::record('user.deleted', "{$label} was deleted.", user: $by);

        return $label;
    }
}
