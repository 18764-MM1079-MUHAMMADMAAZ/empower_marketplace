<?php

namespace App\Console\Commands;

use App\Services\LmsMigration;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Phase 5 of lms-practice-onboarding-plan.md, run before go-live: staging first, then live.
 *
 *   1. php artisan lms:migrate-practices --template=lms-companies.csv
 *      Writes every LMS company to a CSV. The Empower team fills in source + practice ID per row
 *      (blank for companies that aren't practices, such as Empower itself).
 *   2. php artisan lms:migrate-practices --mapping=lms-companies.csv
 *      Dry run: shows what would happen to each company and each existing LMS user.
 *   3. The same with --apply to do it. Safe to run again.
 */
#[Signature('lms:migrate-practices
    {--template= : Write every LMS company to this CSV to fill in, then stop}
    {--mapping= : The filled-in CSV (moodle_company_id, source, practice_id, licensed_outside_marketplace)}
    {--companies-only : Leave existing LMS users for a later run}
    {--apply : Make the changes (without it, nothing is changed)}')]
#[Description('Move existing Empower LMS companies and users onto practices (dry run unless --apply)')]
class MigrateLmsPractices extends Command
{
    public function handle(LmsMigration $migration): int
    {
        if (blank(config('services.moodle.token'))) {
            $this->error('No MOODLE_TOKEN: nothing to migrate.');

            return self::FAILURE;
        }

        if ($path = $this->pathOption('template')) {
            return $this->writeTemplate($migration, $path);
        }

        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Applying the migration to '.config('services.moodle.base_url') : 'Dry run against '.config('services.moodle.base_url').': nothing will be changed.');

        if ($path = $this->pathOption('mapping')) {
            $rows = $this->readMapping($path);

            if ($rows === null) {
                return self::FAILURE;
            }

            $plan = $migration->planCompanies($rows);
            $this->newLine();
            $this->line('<options=bold>Companies</>');
            $this->table(['Row', 'LMS company', 'Code', 'Action', 'Note'], array_map(fn ($item) => [
                $item['row'], $item['company_id'] ? "#{$item['company_id']} {$item['company']}" : '?', $item['code'] ?? '', $item['action'], $item['note'],
            ], $plan));

            $errors = count(array_filter($plan, fn ($item) => $item['action'] === 'error'));

            if ($errors > 0) {
                $this->error("{$errors} mapping row(s) need fixing. Nothing was changed.");

                return self::FAILURE;
            }

            if ($apply) {
                $this->info($migration->applyCompanies($plan).' companies linked.');
            }
        }

        if ($this->option('companies-only')) {
            return self::SUCCESS;
        }

        // Planned after the companies are linked, so users join those practices.
        $users = $migration->planUsers();
        $this->newLine();
        $this->line('<options=bold>Existing LMS users</>');
        $this->table(['User', 'Practice', 'Role', 'Action', 'Note'], array_map(fn ($item) => [
            $item['user']->email,
            $item['practice'] ? "{$item['practice']->name} ({$item['practice']->company_code})" : '',
            $item['role'] ? $item['role']->label().($item['manager_type'] === 1 ? ' (practice admin)' : '') : '',
            $item['action'],
            $item['note'],
        ], $users));

        if (! $apply) {
            $this->comment('Dry run finished. Run again with --apply to make these changes.');

            return self::SUCCESS;
        }

        $result = $migration->applyUsers($users);
        $this->info("Users moved: {$result['joined']}. Recorded with access ended: {$result['recorded']}. Failed: ".count($result['failed']).'.');

        foreach ($result['failed'] as $failure) {
            $this->warn(" - {$failure}");
        }

        return $result['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** A relative path is taken from the app's root folder, whatever folder artisan runs from (Plesk). */
    private function pathOption(string $name): ?string
    {
        $path = $this->option($name);

        if (blank($path)) {
            return null;
        }

        return preg_match('#^([a-zA-Z]:)?[\\\\/]#', $path) === 1 ? $path : base_path($path);
    }

    private function writeTemplate(LmsMigration $migration, string $path): int
    {
        $rows = $migration->template();
        $handle = @fopen($path, 'w');

        if ($handle === false) {
            $this->error("Can't write {$path}.");

            return self::FAILURE;
        }

        fputcsv($handle, ['moodle_company_id', 'company_name', 'current_code', 'source', 'practice_id', 'licensed_outside_marketplace', 'suggested_from']);

        foreach ($rows as $row) {
            fputcsv($handle, array_values($row));
        }

        fclose($handle);

        $this->info(count($rows)." LMS companies written to {$path}. Fill in source (talkehr, cch or marketplace) and practice_id per practice; leave both blank for companies that aren't practices. licensed_outside_marketplace: yes, no, or blank to keep a practice on when Marketplace doesn't bill it.");

        return self::SUCCESS;
    }

    /** @return array<int, array<string, string>>|null */
    private function readMapping(string $path): ?array
    {
        if (! is_readable($path) || ($handle = fopen($path, 'r')) === false) {
            $this->error("Can't read {$path}. Create it first with --template={$this->option('mapping')}, then fill it in.");

            return null;
        }

        $header = array_map(fn ($column) => strtolower(trim((string) $column, " \t\n\r\0\x0B\u{FEFF}")), fgetcsv($handle) ?: []);

        if (! in_array('moodle_company_id', $header, true) || ! in_array('source', $header, true) || ! in_array('practice_id', $header, true)) {
            $this->error('The mapping needs the columns moodle_company_id, source and practice_id. Use --template to get one.');

            return null;
        }

        $rows = [];

        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null]) {
                continue;
            }

            $rows[] = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), ''));
        }

        fclose($handle);

        return $rows;
    }
}
