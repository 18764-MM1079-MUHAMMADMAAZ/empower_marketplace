<?php

namespace App\Services;

use App\Enums\LmsRole;
use App\Enums\UserRole;
use App\Jobs\JoinLmsPractice;
use App\Models\ActivityLog;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Phase 5 of lms-practice-onboarding-plan.md: moves what is already on the Empower LMS onto
 * practices, before go-live.
 *
 * 1. Companies (SR-02): each existing practice company gets its company code (source + practice
 *    ID) from a mapping the Empower team fills in, so it's matched and never created twice.
 * 2. Users: Marketplace users who already have an LMS account join their practice with a role,
 *    the same way the role screen would, but without emails or approval requests.
 *
 * Everything is planned first (dry run) and only done with apply. Running it again skips what's done.
 */
class LmsMigration
{
    /** Sources accepted in the mapping file. */
    private const SOURCES = [
        'talkehr' => LmsPractice::SOURCE_TALKEHR,
        'cch' => LmsPractice::SOURCE_CARECLOUD,
        'carecloud' => LmsPractice::SOURCE_CARECLOUD,
        'marketplace' => LmsPractice::SOURCE_MARKETPLACE,
    ];

    public function __construct(private MoodleClient $moodle, private LmsOnboarding $onboarding) {}

    /**
     * The mapping to fill in: every IOMAD company, with a suggestion where a Marketplace practice
     * has the same name or the company already has a practice code.
     *
     * @return array<int, array<string, string|int>>
     */
    public function template(): array
    {
        return collect($this->moodle->allCompanies())->map(function (array $company) {
            $suggestion = $this->suggestFor($company);

            return [
                'moodle_company_id' => $company['id'],
                'company_name' => $company['name'],
                'current_code' => (string) ($company['code'] ?? ''),
                'source' => $suggestion['source'] ?? '',
                'practice_id' => $suggestion['practice_id'] ?? '',
                'licensed_outside_marketplace' => '',
                'suggested_from' => $suggestion['from'] ?? '',
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, string>>  $rows  the filled-in mapping
     * @return array<int, array{row: int, company_id: ?int, company: string, code: ?string, practice: ?LmsPractice, licensed: bool, action: string, note: string}>
     */
    public function planCompanies(array $rows): array
    {
        $companies = $this->moodle->allCompanies();
        $codesInUse = collect($companies)->mapWithKeys(fn ($c) => [strtoupper((string) ($c['code'] ?? '')) => $c['id']])->forget('');
        $plan = [];

        foreach ($rows as $index => $row) {
            $line = $index + 2;
            $companyId = (int) ($row['moodle_company_id'] ?? 0);
            $company = $companies[$companyId] ?? null;
            $source = self::SOURCES[strtolower(trim($row['source'] ?? ''))] ?? null;
            $practiceId = trim($row['practice_id'] ?? '');
            $item = ['row' => $line, 'company_id' => $companyId ?: null, 'company' => $company['name'] ?? '?', 'code' => null, 'practice' => null, 'licensed' => false, 'action' => 'error', 'note' => ''];

            if (blank($row['source'] ?? null) && $practiceId === '') {
                $plan[] = ['action' => 'skip', 'note' => 'Not a practice (no source or practice ID).'] + $item;

                continue;
            }

            if ($company === null) {
                $plan[] = ['note' => "No LMS company #{$companyId}."] + $item;

                continue;
            }

            if ($source === null || $practiceId === '') {
                $plan[] = ['note' => 'Source must be talkehr, cch or marketplace, with a practice ID.'] + $item;

                continue;
            }

            $code = LmsPractice::companyCodeFor($source, $practiceId);
            $item['code'] = $code;
            $owner = $codesInUse->get(strtoupper($code));

            if ($owner !== null && $owner !== $companyId) {
                $plan[] = ['note' => "Code {$code} is already on LMS company #{$owner}."] + $item;

                continue;
            }

            $practice = LmsPractice::where('source', $source)->where('external_practice_id', $practiceId)->first();

            if ($practice?->moodle_company_id !== null && $practice->moodle_company_id !== $companyId) {
                $plan[] = ['note' => "This practice is already linked to LMS company #{$practice->moodle_company_id}."] + $item;

                continue;
            }

            $practice ??= new LmsPractice([
                'source' => $source,
                'external_practice_id' => $practiceId,
                'company_code' => $code,
                'name' => $this->marketplacePractice($source, $practiceId)?->name ?: $company['name'],
                'state' => $this->moodle->stateOf($this->marketplacePractice($source, $practiceId)?->address),
            ]);

            // Blank means "decide for me": kept on unless Marketplace already bills the practice,
            // so no existing customer is ever suspended by the nightly check.
            $flag = strtolower(trim($row['licensed_outside_marketplace'] ?? ''));
            $licensed = $flag === '' ? ! $practice->hasMarketplacePurchase() : in_array($flag, ['1', 'yes', 'y', 'true'], true);

            $done = $practice->exists && $practice->moodle_company_id === $companyId
                && strcasecmp((string) $company['code'], $code) === 0 && $practice->licensed_outside_marketplace === $licensed;

            $plan[] = [
                'practice' => $practice,
                'licensed' => $licensed,
                'action' => $done ? 'done' : 'link',
                'note' => collect([
                    strcasecmp((string) $company['code'], $code) === 0 ? null : 'set code '.$code.(filled($company['code']) ? " (was {$company['code']})" : ''),
                    $practice->exists ? null : 'new practice record',
                    $licensed ? 'licensed outside Marketplace' : 'billed through Marketplace',
                ])->filter()->implode('; '),
            ] + $item;
        }

        return $plan;
    }

    /** @param  array<int, array<string, mixed>>  $plan  from planCompanies() */
    public function applyCompanies(array $plan): int
    {
        $done = 0;

        foreach ($plan as $item) {
            if ($item['action'] !== 'link') {
                continue;
            }

            $this->moodle->setCompanyCode($item['company_id'], $item['code']);

            $practice = $item['practice'];
            $practice->fill(['moodle_company_id' => $item['company_id'], 'licensed_outside_marketplace' => $item['licensed']])->save();

            ActivityLog::record('lms.migrated_company', "LMS company #{$item['company_id']} ({$item['company']}) linked to {$practice->name} as {$item['code']}.", metadata: ['lms_practice_id' => $practice->id, 'moodle_company_id' => $item['company_id']]);
            $done++;
        }

        return $done;
    }

    /**
     * Marketplace users with an LMS account and no practice membership yet.
     *
     * @return array<int, array{user: User, practice: ?LmsPractice, role: ?LmsRole, manager_type: int, action: string, note: string}>
     */
    public function planUsers(): array
    {
        $adminsPlanned = [];
        $plan = [];

        $users = User::whereNotNull('moodle_user_id')
            ->where('role', '!=', UserRole::Admin)
            ->whereDoesntHave('lmsMemberships')
            ->with('practice')
            ->orderBy('id')
            ->get();

        foreach ($users as $user) {
            $identity = LmsPractice::identityFor($user);

            if ($identity === null) {
                $plan[] = ['user' => $user, 'practice' => null, 'role' => null, 'manager_type' => 0, 'action' => 'skip', 'note' => 'No practice on record: an Empower admin needs to add one.'];

                continue;
            }

            $practice = LmsPractice::where('source', $identity['source'])->where('external_practice_id', $identity['external_practice_id'])->first()
                ?? new LmsPractice([
                    'source' => $identity['source'],
                    'external_practice_id' => $identity['external_practice_id'],
                    'company_code' => LmsPractice::companyCodeFor($identity['source'], $identity['external_practice_id']),
                    'name' => $identity['name'],
                ]);

            $key = $practice->company_code;
            $hasAdmin = isset($adminsPlanned[$key]) || ($practice->exists && $practice->hasAdmin());
            $makeAdmin = ! $hasAdmin && $this->onboarding->isAdminOnRecord($user, $practice);

            if ($makeAdmin) {
                $adminsPlanned[$key] = true;
            }

            $active = $user->is_active && $user->lms_suspended_at === null && $practice->hasLivePurchase();

            $plan[] = [
                'user' => $user,
                'practice' => $practice,
                'role' => $makeAdmin ? LmsRole::Admin : $this->onboarding->roleFromTitle($user),
                'manager_type' => $makeAdmin ? LmsRole::MANAGER_COMPANY : LmsRole::MANAGER_USER,
                'action' => $active ? 'join' : 'record',
                'note' => $active
                    ? 'joins the practice company with its courses'
                    : 'no LMS access now: recorded as access ended, nothing changes in the LMS',
            ];
        }

        return $plan;
    }

    /**
     * @param  array<int, array<string, mixed>>  $plan  from planUsers()
     * @return array{joined: int, recorded: int, failed: array<int, string>}
     */
    public function applyUsers(array $plan): array
    {
        $result = ['joined' => 0, 'recorded' => 0, 'failed' => []];

        foreach ($plan as $item) {
            if (! in_array($item['action'], ['join', 'record'], true)) {
                continue;
            }

            $user = $item['user'];
            $practice = $item['practice']->exists ? $item['practice'] : LmsPractice::resolveFor($user);

            $membership = DB::transaction(fn () => LmsMembership::firstOrCreate(
                ['user_id' => $user->id, 'lms_practice_id' => $practice->id],
                [
                    'role' => $item['role'],
                    'manager_type' => $item['manager_type'],
                    'suspended_at' => $item['action'] === 'record' ? ($user->lms_suspended_at ?? now()) : null,
                ],
            ));

            if ($item['action'] === 'record') {
                $result['recorded']++;

                continue;
            }

            try {
                // Their courses and history are already there: no "training is ready" message.
                (new JoinLmsPractice($membership, notify: false))->handle($this->moodle);

                if ($membership->fresh()->joined_at === null) {
                    throw new RuntimeException('Setup did not finish (no LMS token?).');
                }

                ActivityLog::record('lms.migrated_user', "{$user->email} moved onto {$practice->name} ({$practice->company_code}) as {$item['role']->label()}.", user: $user, metadata: ['lms_practice_id' => $practice->id]);
                $result['joined']++;
            } catch (Throwable $e) {
                report($e);
                // Left unfinished: their next "Go to LMS" finishes it on the role screen.
                $result['failed'][] = "{$user->email}: {$e->getMessage()}";
            }
        }

        return $result;
    }

    /** @return array{source: string, practice_id: string, from: string}|null */
    private function suggestFor(array $company): ?array
    {
        if (preg_match('/^(TEHR|CC|MP)-(.+)$/i', (string) ($company['code'] ?? ''), $match)) {
            return ['source' => ['TEHR' => 'talkehr', 'CC' => 'cch', 'MP' => 'marketplace'][strtoupper($match[1])], 'practice_id' => $match[2], 'from' => 'company code'];
        }

        $practice = Practice::whereRaw('lower(name) = ?', [mb_strtolower(trim((string) $company['name']))])->first();

        if ($practice === null) {
            return null;
        }

        return in_array($practice->source_system, [LmsPractice::SOURCE_TALKEHR, LmsPractice::SOURCE_CARECLOUD], true) && filled($practice->external_practice_id)
            ? ['source' => $practice->source_system, 'practice_id' => (string) $practice->external_practice_id, 'from' => 'same name on Marketplace: check']
            : ['source' => 'marketplace', 'practice_id' => (string) $practice->id, 'from' => 'same name on Marketplace: check'];
    }

    private function marketplacePractice(string $source, string $practiceId): ?Practice
    {
        return $source === LmsPractice::SOURCE_MARKETPLACE
            ? Practice::find($practiceId)
            : Practice::where('source_system', $source)->where('external_practice_id', $practiceId)->first();
    }
}
