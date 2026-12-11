<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Mail\WelcomeCredentialsMail;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\LmsPractice;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Creates an account from the admin's New account form. An account lives on its practice row, and a
 * practice row belongs to a person, so the first admin is created with it: they get the Practice
 * administrator profile and an invitation email with a temporary password.
 */
class AccountCreator
{
    /**
     * @param  array<string, mixed>  $d  domain, pid, name, dba, ptype, spec, prov, npi, ein, phone, email, addr, locs,
     *                                   extPlan, adminName, adminEmail
     */
    public function create(array $d, User $admin): Account
    {
        $partner = $d['domain'] !== LmsPractice::SOURCE_MARKETPLACE;
        $password = Str::password(16);

        [$user, $account] = DB::transaction(function () use ($d, $partner, $password) {
            $user = User::create([
                'name' => $d['adminName'],
                'email' => $d['adminEmail'],
                'password' => $password,
                'role' => UserRole::Client,
                'user_type' => 'actual',
                'is_active' => true,
                'is_practice_admin' => true,
                'must_change_password' => true,
            ]);

            $practice = Practice::create([
                'user_id' => $user->id,
                'name' => $d['name'],
                'legal_practice_name' => $d['name'],
                'dba_name' => $d['dba'] ?: null,
                'practice_type' => $d['ptype'] ?: null,
                'specialty' => $d['spec'] ?: null,
                'billable_providers_count' => (int) $d['prov'],
                'npi_number' => $d['npi'] ?: null,
                'tax_id' => $this->formatEin((string) $d['ein']),
                'main_phone' => $d['phone'] ?: null,
                'main_email' => $d['email'] ?: null,
                'address' => $d['addr'] ?: null,
                'practice_locations' => Practice::parseLocations($d['locs']),
                'partner_plan' => $d['extPlan'] ?: null,
                'source_system' => $partner ? $d['domain'] : null,
                'external_practice_id' => $partner ? $d['pid'] : null,
            ]);

            $account = $practice->fresh()->account;

            // A Marketplace practice ID is numbered automatically; the admin may have chosen another.
            if (! $partner && filled($d['pid']) && $account->pid !== $d['pid']) {
                $account->update(['pid' => $d['pid']]);
            }

            return [$user, $account];
        });

        ActivityLog::record(
            'account.created',
            "Account {$account->displayName()} ({$account->pid}) created by the Empower team.",
            user: $admin,
            subject: $account,
            metadata: ['account_id' => $account->id, 'domain' => $account->source, 'first_admin' => $user->email],
        );

        Mail::to($user->email)->queue(new WelcomeCredentialsMail($user, $password));

        return $account;
    }

    /**
     * Saves the edit form: the practice's details, and the account's name and (Marketplace only) practice ID.
     *
     * @param  array<string, mixed>  $d
     */
    public function update(Account $account, array $d, User $admin): void
    {
        $practice = $account->practices()->orderBy('id')->first();
        $before = $practice?->only(['legal_practice_name', 'dba_name', 'practice_type', 'specialty', 'billable_providers_count', 'npi_number', 'tax_id', 'main_phone', 'main_email', 'address', 'practice_locations', 'partner_plan']) ?? [];

        $new = [
            'legal_practice_name' => $d['name'], 'dba_name' => $d['dba'] ?: null, 'practice_type' => $d['ptype'] ?: null, 'specialty' => $d['spec'] ?: null,
            'billable_providers_count' => (int) $d['prov'], 'npi_number' => $d['npi'] ?: null, 'tax_id' => $this->formatEin((string) $d['ein']),
            'main_phone' => $d['phone'] ?: null, 'main_email' => $d['email'] ?: null, 'address' => $d['addr'] ?: null,
            'practice_locations' => Practice::parseLocations($d['locs']), 'partner_plan' => $d['extPlan'] ?: null,
        ];

        $text = fn ($v) => is_array($v) ? implode('
', $v) : (string) $v;
        $before['practice_locations'] = implode('
', $practice?->locationsList() ?? []);
        $changed = collect($new)->filter(fn ($v, $k) => $text($before[$k] ?? '') !== $text($v))->keys();

        if ($practice) {
            // The name on the practice rows follows the legal name, which also names the account.
            $practice->update($new + ['name' => $d['name']]);
        }

        $account->update(['name' => $d['name']] + (! $account->isPartner() ? ['pid' => $d['pid']] : []));

        if ($changed->isNotEmpty() || $account->wasChanged()) {
            ActivityLog::record('account.updated', 'Account details changed: '.$changed->map(fn ($k) => str_replace('_', ' ', $k))->implode(', ').'.', user: $admin, subject: $account, metadata: ['account_id' => $account->id, 'fields' => $changed->all(), 'reason' => 'Edited on the account form']);
        }
    }

    /** 123456789 becomes 12-3456789. */
    public function formatEin(string $ein): ?string
    {
        $ein = trim($ein);

        return $ein === '' ? null : preg_replace('/^(\d{2})(\d{7})$/', '$1-$2', $ein);
    }

    /** The next free Marketplace practice ID, to prefill the form. */
    public function nextMarketplacePid(): string
    {
        $highest = Account::where('source', LmsPractice::SOURCE_MARKETPLACE)->pluck('pid')
            ->filter(fn ($pid) => ctype_digit((string) $pid))->map(fn ($pid) => (int) $pid)->max();

        return (string) max(AccountResolver::MARKETPLACE_FIRST_PID, ($highest ?? 0) + 1);
    }
}
