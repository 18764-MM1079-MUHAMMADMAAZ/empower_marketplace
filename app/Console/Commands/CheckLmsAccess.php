<?php

namespace App\Console\Commands;

use App\Services\LmsOffboarding;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** v6 BR-12: the nightly check that suspends (or reactivates) anyone an event missed. */
#[Signature('lms:check-access')]
#[Description('Bring every Empower LMS practice and account in line with its Marketplace access')]
class CheckLmsAccess extends Command
{
    public function handle(LmsOffboarding $offboarding): int
    {
        $counts = $offboarding->nightlyCheck();

        $this->info("Practices checked: {$counts['practices']}. Older accounts checked: {$counts['users']}. Failed: {$counts['failed']}.");

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
