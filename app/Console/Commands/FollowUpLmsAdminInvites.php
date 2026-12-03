<?php

namespace App\Console\Commands;

use App\Services\LmsApprovals;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** v6 BR-17: practices still without an LMS admin get the invite again on day 7; day 14 alerts the Empower team. */
#[Signature('lms:follow-up-admin-invites')]
#[Description('Resend Empower LMS admin invites after 7 days and flag practices with no admin after 14')]
class FollowUpLmsAdminInvites extends Command
{
    public function handle(LmsApprovals $approvals): int
    {
        $counts = $approvals->followUpInvites();

        $this->info("Invites resent: {$counts['reminded']}. Practices flagged for a call: {$counts['escalated']}.");

        return self::SUCCESS;
    }
}
