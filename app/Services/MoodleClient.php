<?php

namespace App\Services;

use App\Enums\LmsRole;
use App\Models\ActivityLog;
use App\Models\LmsPractice;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/** Thin client for the Empower LMS (Moodle) REST web services. */
class MoodleClient
{
    /** US state abbreviation => full name, for the states that have their own course. */
    private const STATE_NAMES = ['TX' => 'texas', 'NC' => 'north carolina', 'NY' => 'new york', 'IL' => 'illinois', 'CO' => 'colorado'];

    /** When set, the moment (microtime) after which no further LMS call is started. */
    private ?float $deadline = null;

    /**
     * A copy of this client that stops once $seconds have passed. A setup is 8 to 10 calls of up
     * to 30 seconds each; inside a web request that would outlast the web server's own limit, so
     * the page uses a budget and hands whatever is left to the queue.
     */
    public function within(int $seconds): static
    {
        $client = clone $this;
        $client->deadline = microtime(true) + $seconds;

        return $client;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<mixed>
     */
    public function call(string $function, array $params = []): array
    {
        $timeout = 30;

        if ($this->deadline !== null) {
            $left = $this->deadline - microtime(true);

            if ($left < 1) {
                throw new RuntimeException("Moodle {$function} not started: the time allowed for this request was used up.");
            }

            $timeout = (int) min(30, ceil($left));
        }

        $response = Http::asForm()->connectTimeout(10)->timeout($timeout)->post(rtrim(config('services.moodle.base_url'), '/').'/webservice/rest/server.php', [
            'wstoken' => config('services.moodle.token'),
            'wsfunction' => $function,
            'moodlewsrestformat' => 'json',
        ] + $params)->throw()->json() ?? [];

        if (isset($response['exception'])) {
            throw new RuntimeException("Moodle {$function} failed: ".($response['errorcode'] ?? 'error').' — '.($response['message'] ?? '').(filled($response['debuginfo'] ?? null) ? ' ('.$response['debuginfo'].')' : ''));
        }

        // Some IOMAD functions (assign_courses, edit_companies) answer with a bare true/false.
        return is_array($response) ? $response : ['result' => $response];
    }

    /**
     * The IOMAD company whose code is exactly $code. IOMAD's own filter is a LIKE '%code%' search,
     * so TEHR-101 would also return TEHR-1011163: only an exact (case-insensitive) match counts.
     *
     * @return array<string, mixed>|null
     */
    public function findCompanyByCode(string $code): ?array
    {
        $companies = $this->call('block_iomad_company_admin_get_companies', [
            'criteria' => [['key' => 'code', 'value' => $code]],
        ])['companies'] ?? [];

        foreach ($companies as $company) {
            if (strcasecmp((string) ($company['code'] ?? ''), $code) === 0) {
                return $company;
            }
        }

        return null;
    }

    /**
     * Every IOMAD company (Phase 5 migration). IOMAD wants at least one criterion: an empty name
     * matches all of them.
     *
     * @return array<int, array<string, mixed>> keyed by company id
     */
    public function allCompanies(): array
    {
        $companies = $this->call('block_iomad_company_admin_get_companies', [
            'criteria' => [['key' => 'name', 'value' => '']],
        ])['companies'] ?? [];

        return collect($companies)->filter(fn ($company) => isset($company['id']))->keyBy('id')->all();
    }

    /** A practice renamed at its partner: the company in the LMS gets the new name (IOMAD allows 50 characters). */
    public function renameCompany(int $companyId, string $name): void
    {
        $this->call('block_iomad_company_admin_edit_companies', ['companies' => [['id' => $companyId, 'name' => mb_substr(trim($name), 0, 50)]]]);
    }

    /** SR-02: stores the source + practice ID on an existing practice company (backfill before go-live). */
    public function setCompanyCode(int $companyId, string $code): void
    {
        $this->call('block_iomad_company_admin_edit_companies', ['companies' => [['id' => $companyId, 'code' => $code]]]);
    }

    /**
     * Creates the practice's IOMAD company with its code (v6 SR-02). IOMAD refuses names over 50
     * characters and short names over 25, so both are cut to fit; the short name comes from the
     * code, which IOMAD already keeps unique. A clashing name is retried once with the code added.
     */
    /** What the last createCompany() was told, for the error when its id looks wrong. */
    private string $lastCreateNote = '';

    public function createCompany(string $name, string $code, ?string $city = null): int
    {
        $shortname = substr(strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '_', $code), '_')), 0, 25);
        $name = trim($name) !== '' ? trim($name) : $code;
        $attempt = fn (string $companyName) => $this->call('block_iomad_company_admin_create_companies', ['companies' => [[
            'name' => mb_substr($companyName, 0, 50),
            'shortname' => $shortname,
            'code' => $code,
            'city' => filled($city) ? mb_substr($city, 0, 120) : 'Not set',
            'country' => 'US',
        ]]]);

        $this->lastCreateNote = '';

        try {
            $created = $attempt($name);
        } catch (RuntimeException $e) {
            $this->lastCreateNote = 'first create attempt refused: '.$e->getMessage().'; ';
            $suffix = ' ('.$code.')';
            $created = $attempt(mb_substr($name, 0, 50 - mb_strlen($suffix)).$suffix);
        }

        $this->lastCreateNote .= 'create reply: '.json_encode($created);

        return (int) ($created[0]['id'] ?? throw new RuntimeException("IOMAD did not return an id for company {$code}."));
    }

    /**
     * The practice's IOMAD company id: the saved one, else an existing company with the practice's
     * code (e.g. one backfilled before go-live), else a new company (v6 BR-02: one per practice).
     */
    public function ensureCompany(LmsPractice $practice): int
    {
        if ($practice->moodle_company_id !== null) {
            return $practice->moodle_company_id;
        }

        $companyId = (int) ($this->findCompanyByCode($practice->company_code)['id'] ?? 0);
        $how = 'Moodle already has a company with this code';
        $foundByCode = $companyId !== 0;

        if ($companyId === 0) {
            $companyId = $this->createCompany($practice->name, $practice->company_code);

            // Trust the company that really carries this code over the id in the create reply.
            $found = $this->findCompanyByCode($practice->company_code);
            $how = $this->lastCreateNote.'; looked up by code afterwards: '.($found ? 'found #'.$found['id'] : 'none');
            $companyId = (int) ($found['id'] ?? $companyId);
        }

        // One Moodle company per practice: never point two practices at the same one.
        $owner = LmsPractice::where('moodle_company_id', $companyId)->whereKeyNot($practice->id)->first();

        // The company carries THIS practice's code (IOMAD keeps codes unique), so a link to it from
        // another practice is stale: that practice's code is different. Typically a test company was
        // recoded in Moodle, or the two systems were reset separately. The code is the source of
        // truth: release the stale link so this practice can use its own company. The other
        // practice gets (or finds) a company of its own on its next setup.
        if ($owner && $foundByCode) {
            $owner->update(['moodle_company_id' => null]);
            Log::warning('Moodle company relinked by code', [
                'company_id' => $companyId, 'now' => $practice->company_code, 'was_linked_to' => $owner->company_code,
            ]);
            ActivityLog::record(
                'lms.company_relinked',
                "Moodle company #{$companyId} carries the code {$practice->company_code}, so it was moved from {$owner->name} ({$owner->company_code}) to {$practice->name}.",
                metadata: ['company_id' => $companyId, 'from' => $owner->company_code, 'to' => $practice->company_code],
            );
            $owner = null;
        }

        if ($owner) {
            throw new RuntimeException("Moodle company #{$companyId} for {$practice->name} ({$practice->company_code}) is already linked to {$owner->name} ({$owner->company_code}). Check company #{$companyId} in Moodle (IOMAD › Companies) before re-running setup. [{$how}]");
        }

        $practice->update(['moodle_company_id' => $companyId]);

        return $companyId;
    }

    /**
     * Adds the user to the company with an IOMAD manager type (0 user, 1 company manager,
     * 4 company reporter). Calling it again with another type changes their type.
     */
    public function assignToCompany(int $moodleUserId, int $companyId, int $managerType): void
    {
        $result = $this->call('block_iomad_company_admin_assign_users', ['users' => [[
            'userid' => $moodleUserId,
            'companyid' => $companyId,
            'managertype' => $managerType,
        ]]])['users'][0] ?? null;

        if (! ($result['result'] ?? false)) {
            throw new RuntimeException("IOMAD did not add Moodle user #{$moodleUserId} to company #{$companyId}: ".($result['message'] ?? 'no result'));
        }
    }

    /** @param  array<int, int>  $courseIds */
    public function assignCoursesToCompany(int $companyId, array $courseIds): void
    {
        if ($courseIds === []) {
            return;
        }

        $this->call('block_iomad_company_admin_assign_courses', [
            'courses' => array_map(fn (int $id) => ['courseid' => $id, 'companyid' => $companyId], array_values($courseIds)),
        ]);
    }

    /**
     * Marks the company suspended or active. IOMAD's web service only flags the company: it does
     * not suspend the company's users, so callers suspend each member as well (v6 BR-10).
     */
    public function setCompanySuspended(int $companyId, bool $suspended): void
    {
        $this->call('block_iomad_company_admin_edit_companies', ['companies' => [[
            'id' => $companyId,
            'suspended' => $suspended ? 1 : 0,
        ]]]);
    }

    /**
     * The courses for a role in the practice-based LMS (v6 BR-06): the standard courses, the
     * role's extra courses and the state course, each once.
     *
     * @return array<int, int>
     */
    public function courseIdsForRole(LmsRole $role, ?string $state): array
    {
        $stateCourseId = $state !== null ? (config('services.moodle.state_course_ids')[$state] ?? null) : null;

        return collect(config('services.moodle.standard_course_ids', []))
            ->merge($role->courseIds())
            ->when($stateCourseId !== null, fn ($ids) => $ids->push($stateCourseId))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Finds the Moodle account that belongs to this Marketplace user, without ever guessing (spec §5,
     * "Preventing Duplicate Accounts"). The two records point to each other: Marketplace keeps the
     * Moodle user id (users.moodle_user_id) and Moodle keeps the Marketplace user id (ID number).
     *
     *  1. The saved Moodle user id (unique in Moodle), confirmed by its ID number.
     *  2. ID number = Marketplace user id (the spec's lookup). Moodle doesn't force it to be
     *     unique, so two matches stop provisioning instead of picking one.
     *  3. Username mp_{id}: accounts the OpenID Connect plugin created at sign-in (no ID number yet).
     *  4. Email: only for accounts made before single sign-on, and never one that already carries
     *     another Marketplace user's ID number.
     *
     * @return array{id: int|null, warning: string|null} id null = no account yet (create one)
     */
    public function findLinkedUser(User $user): array
    {
        $ownId = (string) $user->id;
        $warning = null;

        if ($user->moodle_user_id !== null) {
            $saved = $this->usersBy('id', (string) $user->moodle_user_id)[0] ?? null;

            // No ID number in the reply means the web-service user can't see it: rely on step 2.
            if ($saved && in_array((string) ($saved['idnumber'] ?? $ownId), ['', $ownId], true)) {
                return ['id' => (int) $saved['id'], 'warning' => null];
            }

            $warning = $saved
                ? "The saved Moodle user #{$user->moodle_user_id} has ID number {$saved['idnumber']}, not {$ownId}, so it was not used."
                : "The saved Moodle user #{$user->moodle_user_id} no longer exists in Moodle.";
        }

        $matches = $this->usersBy('idnumber', $ownId);

        if (count($matches) > 1) {
            throw new RuntimeException(count($matches)." Moodle users have ID number {$ownId} (Moodle users #".implode(', #', array_column($matches, 'id')).'). Keep one, clear the ID number on the others in Moodle, then re-run provisioning.');
        }

        if ($matches !== []) {
            return ['id' => (int) $matches[0]['id'], 'warning' => $warning];
        }

        foreach (['username' => $user->lmsUsername(), 'email' => strtolower($user->email)] as $field => $value) {
            $found = $this->usersBy($field, $value)[0] ?? null;

            if (! $found) {
                continue;
            }

            $claimedBy = (string) ($found['idnumber'] ?? '');

            // The ID number names a Marketplace user that does not exist here (deleted and re-added,
            // or made by another Marketplace environment sharing this Moodle) and the email is this
            // user's own: same person, so take the account over. The update that follows writes this
            // user's ID number onto it (v6 BR-11, widened).
            if ($claimedBy !== '' && $claimedBy !== $ownId && $field === 'email' && ctype_digit($claimedBy)
                && ! User::whereKey((int) $claimedBy)->exists()) {
                return ['id' => (int) $found['id'], 'warning' => "Moodle user #{$found['id']} had ID number {$claimedBy} (no such Marketplace user here); linked to {$ownId} by email."];
            }

            if ($claimedBy !== '' && $claimedBy !== $ownId) {
                throw new RuntimeException("Moodle user #{$found['id']} ({$field} {$value}) belongs to Marketplace user {$claimedBy}, not {$ownId}. Check both accounts in Moodle before re-running provisioning.");
            }

            return ['id' => (int) $found['id'], 'warning' => $warning];
        }

        return ['id' => null, 'warning' => $warning];
    }

    /**
     * Creates the learner's account to sign in through Marketplace (OpenID Connect), so it has no
     * password of its own: the random one only satisfies Moodle's API and is never used or sent.
     * Username and idnumber come from the Marketplace user id (spec §4), never the email.
     */
    public function createUser(User $user): int
    {
        $fields = [
            'username' => $user->lmsUsername(),
            'auth' => config('services.moodle.auth'),
            'idnumber' => (string) $user->id,
            ...$this->profileFields($user),
            // Moodle rejects a new user whose language pack isn't installed (staging has no en_us).
            ...(filled(config('services.moodle.user_lang')) ? ['lang' => config('services.moodle.user_lang')] : []),
        ];

        try {
            $created = $this->call('core_user_create_users', ['users' => [['password' => Str::password(32)] + $fields]]);
        } catch (RuntimeException $e) {
            // Moodle's own message names no field; say what was sent (never the password).
            throw new RuntimeException($e->getMessage().' [sent '.json_encode($fields).']', previous: $e);
        }

        return $created[0]['id'];
    }

    /** Copies a Marketplace email or name change onto the same Moodle user (spec §5: never a new one). */
    public function updateProfile(int $moodleUserId, User $user): void
    {
        $this->call('core_user_update_users', ['users' => [['id' => $moodleUserId, ...$this->profileFields($user)]]]);
    }

    /** @return array{firstname: string, lastname: string, email: string} */
    private function profileFields(User $user): array
    {
        $parts = preg_split('/\s+/', trim($user->name), 2);

        return [
            'firstname' => $parts[0] !== '' ? $parts[0] : 'Learner',
            'lastname' => $parts[1] ?? '-',
            'email' => strtolower($user->email),
        ];
    }

    /** Ties a found account to the Marketplace user (username mp_{id}, OpenID Connect login, ID
     *  number), including accounts made before single sign-on, so the plugin signs the user into
     *  it instead of creating a second one. */
    public function linkToMarketplace(int $moodleUserId, User $user): void
    {
        // Spec §5: "If found, it updates that user": the link fields plus the latest email and name.
        // Joining means they have access, so the account is active again too (v6 BR-11: a user
        // deleted and re-added on Marketplace gets the same account back).
        $this->call('core_user_update_users', ['users' => [[
            'id' => $moodleUserId,
            'username' => $user->lmsUsername(),
            'auth' => config('services.moodle.auth'),
            'idnumber' => (string) $user->id,
            'suspended' => 0,
            ...$this->profileFields($user),
        ]]]);
    }

    /** Suspended users can't sign in, but Moodle keeps their enrolments, grades and certificates. */
    public function setSuspended(int $moodleUserId, bool $suspended): void
    {
        $this->call('core_user_update_users', ['users' => [[
            'id' => $moodleUserId,
            'suspended' => $suspended ? 1 : 0,
        ]]]);
    }

    /** @return array<int, array<string, mixed>> */
    private function usersBy(string $field, string $value): array
    {
        try {
            $users = $this->call('core_user_get_users_by_field', ['field' => $field, 'values' => [$value]]);
        } catch (RuntimeException $e) {
            // Asked for a Moodle user id that was deleted in Moodle, it answers "Invalid user"
            // instead of an empty list: the same as "no such user".
            if ($field === 'id' && str_contains($e->getMessage(), 'invaliduser')) {
                return [];
            }

            throw $e;
        }

        return array_values(array_filter($users, fn ($user) => is_array($user) && isset($user['id'])));
    }

    /**
     * v6 SR-03: shows the role picked on the role screen in the LMS user's "Practice role" profile
     * field. Only when MOODLE_ROLE_PROFILE_FIELD names a field that exists in Moodle.
     */
    public function setPracticeRole(int $moodleUserId, LmsRole $role): void
    {
        $field = config('services.moodle.role_profile_field');

        if (blank($field)) {
            return;
        }

        $this->call('core_user_update_users', ['users' => [[
            'id' => $moodleUserId,
            'customfields' => [['type' => $field, 'value' => $role->label()]],
        ]]]);
    }

    /**
     * Enrols one course at a time so a single misconfigured course (e.g. manual enrolment switched
     * off) doesn't block the rest; enrolling twice is a harmless no-op in Moodle.
     *
     * @param  array<int, int>  $courseIds
     * @return array<int, string> course id => error message, for the courses that failed
     */
    public function enrol(int $userId, array $courseIds): array
    {
        $failed = [];

        foreach ($courseIds as $courseId) {
            try {
                $this->call('enrol_manual_enrol_users', ['enrolments' => [[
                    'roleid' => (int) config('services.moodle.student_role_id'),
                    'userid' => $userId,
                    'courseid' => $courseId,
                ]]]);
            } catch (RuntimeException $e) {
                $failed[$courseId] = $e->getMessage();
            }
        }

        return $failed;
    }

    /** Accepts a bare state ("TX", "Texas") or a full address line ("1 Main St, Austin, TX 78701"). */
    public function stateOf(?string $addressOrState): ?string
    {
        $text = strtolower(trim((string) $addressOrState));

        if ($text === '') {
            return null;
        }

        if (preg_match('/\b([a-z]{2})\b[\s,]*\d{5}/', $text, $match) || preg_match('/^([a-z]{2})$/', $text, $match)) {
            $code = strtoupper($match[1]);

            if (array_key_exists($code, self::STATE_NAMES)) {
                return $code;
            }
        }

        foreach (self::STATE_NAMES as $code => $name) {
            if (str_contains($text, $name)) {
                return $code;
            }
        }

        // No state in the address: the ZIP code decides (v6 BR-07).
        if (preg_match('/\b(\d{5})(?:-\d{4})?\b/', $text, $match)) {
            return $this->stateOfZip($match[1]);
        }

        return null;
    }

    /** USPS ZIP prefixes (first three digits) for the states that have their own course. */
    private const ZIP_PREFIX_RANGES = [
        'NY' => [[5, 5], [100, 149]],
        'NC' => [[270, 289]],
        'TX' => [[733, 733], [750, 799], [885, 885]],
        'IL' => [[600, 629]],
        'CO' => [[800, 816]],
    ];

    public function stateOfZip(string $zip): ?string
    {
        if (! preg_match('/^\d{5}/', $zip)) {
            return null;
        }

        $prefix = (int) substr($zip, 0, 3);

        foreach (self::ZIP_PREFIX_RANGES as $state => $ranges) {
            foreach ($ranges as [$from, $to]) {
                if ($prefix >= $from && $prefix <= $to) {
                    return $state;
                }
            }
        }

        return null;
    }
}
