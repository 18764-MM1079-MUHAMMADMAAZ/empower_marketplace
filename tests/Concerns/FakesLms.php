<?php

namespace Tests\Concerns;

use App\Enums\LmsRole;
use App\Jobs\JoinLmsPractice;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Practice;
use App\Models\User;
use App\Services\MoodleClient;
use Illuminate\Support\Facades\Http;

/** Fakes the Empower LMS (Moodle + IOMAD web services) for the practice onboarding tests. */
trait FakesLms
{
    /**
     * Every LMS call succeeds: no existing Moodle user or company, so both are created.
     *
     * @param  array<string, array<int, array<string, mixed>>>  $usersByField  Moodle users returned per lookup field
     * @param  array<string, mixed>  $responses  wsfunction => response, overriding the defaults
     */
    protected function fakeLms(array $usersByField = [], array $responses = []): void
    {
        config(['services.moodle.token' => 'test-token', 'services.moodle.base_url' => 'https://lms.test']);

        Http::fake(function ($request) use ($usersByField, $responses) {
            $function = $request['wsfunction'];

            if (array_key_exists($function, $responses)) {
                return Http::response($responses[$function]);
            }

            return Http::response(match ($function) {
                'core_user_get_users_by_field' => $usersByField[$request['field']] ?? [],
                'core_user_create_users' => [['id' => 5000]],
                'block_iomad_company_admin_get_companies' => ['companies' => []],
                'block_iomad_company_admin_create_companies' => [['id' => 300]],
                'block_iomad_company_admin_assign_users' => ['users' => [['userid' => 1, 'companyid' => 300, 'result' => true, 'message' => '']]],
                // IOMAD answers these with a bare JSON true.
                'block_iomad_company_admin_assign_courses', 'block_iomad_company_admin_edit_companies' => 'true',
                default => null,
            });
        });
    }

    /** The user's membership of their own practice (a Marketplace-direct one unless given), not set up yet. */
    protected function membershipFor(User $user, LmsRole $role = LmsRole::Provider, ?LmsPractice $practice = null, int $managerType = LmsRole::MANAGER_USER): LmsMembership
    {
        if ($practice === null) {
            $user->practice ?? Practice::factory()->create(['user_id' => $user->id, 'address' => '12 Main St, Austin, TX 78701']);
            $practice = LmsPractice::resolveFor($user->fresh());
        }

        return LmsMembership::create(['user_id' => $user->id, 'lms_practice_id' => $practice->id, 'role' => $role, 'manager_type' => $managerType]);
    }

    /** Runs the LMS setup for the user's membership straight away, as the role screen does. */
    protected function runJoin(LmsMembership $membership): void
    {
        (new JoinLmsPractice($membership))->handle(new MoodleClient);
    }
}
