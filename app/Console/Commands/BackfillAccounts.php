<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Practice;
use App\Services\AccountResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Accounts & Users admin: files every existing practice row under its account. Safe to run again
 * (rows that already have the right account are left alone). Use --dry-run first to see the result.
 */
#[Signature('accounts:backfill {--dry-run : Show what would be created without writing anything}')]
#[Description('Group existing practices into accounts (one per partner practice or Marketplace sign-up)')]
class BackfillAccounts extends Command
{
    public function handle(AccountResolver $resolver): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            return $this->preview($resolver);
        }

        $filed = 0;

        Practice::query()->orderBy('id')->chunkById(200, function ($practices) use ($resolver, &$filed) {
            foreach ($practices as $practice) {
                $before = $practice->account_id;
                $account = $resolver->sync($practice);

                if ($before !== $account->id) {
                    $filed++;
                }
            }
        });

        $this->info("Practices filed under an account: {$filed}. Accounts now: ".Account::count().'.');
        $this->report();

        return self::SUCCESS;
    }

    private function preview(AccountResolver $resolver): int
    {
        $keys = [];
        $users = [];

        Practice::query()->orderBy('id')->each(function (Practice $practice) use ($resolver, &$keys, &$users) {
            $key = implode('|', $resolver->keyFor($practice));
            $keys[$key] = true;
            $users[$key] = ($users[$key] ?? 0) + 1;
        });

        $existing = Account::query()->get()->mapWithKeys(fn (Account $a) => [$a->source.'|'.$a->external_practice_id => true]);
        $new = collect($keys)->keys()->reject(fn ($key) => isset($existing[$key]))->count();

        $this->info('Dry run, nothing written.');
        $this->line('Practices: '.Practice::count().'. Accounts they form: '.count($keys).". Accounts that would be created: {$new}.");
        $this->line('Accounts with more than one user: '.collect($users)->filter(fn ($n) => $n > 1)->count().'.');

        return self::SUCCESS;
    }

    private function report(): void
    {
        $this->table(['Domain', 'Accounts', 'Users'], collect(Account::DOMAINS)->map(fn ($label, $source) => [
            $label,
            Account::where('source', $source)->count(),
            Practice::whereIn('account_id', Account::where('source', $source)->select('id'))->count(),
        ])->values()->all());

        $withoutAccount = Practice::whereNull('account_id')->count();
        $this->line($withoutAccount === 0 ? 'Every practice is in an account.' : "Practices still without an account: {$withoutAccount}.");
    }
}
