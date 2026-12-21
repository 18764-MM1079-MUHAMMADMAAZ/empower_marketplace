<?php

namespace App\Console\Commands;

use App\Casts\EncryptedWhenStored;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('security:encrypt-stored-values {--dry-run : Count the rows that would change, and change nothing}')]
#[Description('Encrypt saved card tokens and tax ids that were stored before these columns were encrypted')]
class EncryptStoredValues extends Command
{
    /** table => column. Both are read through App\Casts\EncryptedWhenStored. */
    private const COLUMNS = ['orders' => 'clover_card_token', 'practices' => 'tax_id'];

    /**
     * New and edited values are encrypted as they are saved; this command does the rows nobody
     * has touched. Take a database backup first. It can be run again at any time: a value that is
     * already encrypted is left alone, and timestamps are not changed.
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        foreach (self::COLUMNS as $table => $column) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }

            $changed = 0;

            DB::table($table)->whereNotNull($column)->where($column, '!=', '')->orderBy('id')
                ->chunkById(200, function ($rows) use ($table, $column, $dryRun, &$changed): void {
                    foreach ($rows as $row) {
                        if (EncryptedWhenStored::isEncrypted((string) $row->{$column})) {
                            continue;
                        }

                        $changed++;

                        if (! $dryRun) {
                            DB::table($table)->where('id', $row->id)->update([$column => Crypt::encryptString((string) $row->{$column})]);
                        }
                    }
                });

            $this->line(sprintf('%s.%s: %d %s', $table, $column, $changed, $dryRun ? 'would be encrypted' : 'encrypted'));
        }

        return self::SUCCESS;
    }
}
