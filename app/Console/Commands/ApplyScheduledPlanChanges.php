<?php

namespace App\Console\Commands;

use App\Services\AccountPlanChange;
use App\Services\PackageChangeOrders;
use App\Services\PlanChangeRequests;
use App\Services\TrialBillingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Puts plan changes an admin scheduled "for the next billed date" into effect, before the renewal run. */
#[Signature('plans:apply-scheduled')]
#[Description('Applies scheduled package, billing period and provider changes whose next billed date has come')]
class ApplyScheduledPlanChanges extends Command
{
    public function handle(AccountPlanChange $changes, TrialBillingService $billing, PlanChangeRequests $requests, PackageChangeOrders $orders): int
    {
        $this->components->info('Applied '.$changes->applyDue($billing).' scheduled plan change(s).');
        $this->components->info('Reminded approvers about '.$requests->remindDue().' waiting request(s).');
        $this->components->info('Started '.$requests->applyDue($orders).' approved package change request(s).');

        return self::SUCCESS;
    }
}
