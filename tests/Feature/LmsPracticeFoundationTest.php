<?php

namespace Tests\Feature;

use App\Enums\LmsAccess;
use App\Enums\LmsRole;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Practice;
use App\Models\User;
use App\Services\MoodleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Phase 1 of the LMS practice onboarding (lms-practice-onboarding-plan.md): data and IOMAD calls. */
class LmsPracticeFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.moodle.token' => 'test-token', 'services.moodle.base_url' => 'https://lms.test']);
    }

    public function test_courses_are_the_standard_set_plus_role_and_state_courses(): void
    {
        $moodle = new MoodleClient;

        // Providers and NPs: 6 standard + state. Course 13 only for Admin and Office Manager.
        $this->assertSame([6, 12, 14, 15, 16, 18, 9], $moodle->courseIdsForRole(LmsRole::Provider, 'NY'));
        $this->assertSame([6, 12, 14, 15, 16, 18], $moodle->courseIdsForRole(LmsRole::Np, null));
        $this->assertSame([6, 12, 14, 15, 16, 18, 13, 7], $moodle->courseIdsForRole(LmsRole::Admin, 'TX'));
        $this->assertSame([6, 12, 14, 15, 16, 18, 13], $moodle->courseIdsForRole(LmsRole::OfficeManager, 'NJ'));
    }

    public function test_the_zip_code_decides_the_state_when_the_address_has_none(): void
    {
        $moodle = new MoodleClient;

        // v6 example: Testing Practice, ZIP 12345, is New York.
        $this->assertSame('NY', $moodle->stateOf('1 Main Street, Schenectady 12345'));
        $this->assertSame('TX', $moodle->stateOf('75001'));
        $this->assertSame('IL', $moodle->stateOfZip('60601'));
        $this->assertSame('CO', $moodle->stateOfZip('80202'));
        $this->assertSame('NC', $moodle->stateOfZip('27601'));
        // A state in the address still wins; other states have no course.
        $this->assertSame('TX', $moodle->stateOf('Austin, TX 12345'));
        $this->assertNull($moodle->stateOf('1 Clyde Rd, Somerset, NJ 08873'));
    }

    public function test_roles_map_to_the_extra_access_they_ask_for(): void
    {
        $this->assertSame(LmsAccess::Admin, LmsRole::Admin->extraAccess());
        $this->assertSame(LmsAccess::Reports, LmsRole::OfficeManager->extraAccess());
        $this->assertNull(LmsRole::Provider->extraAccess());
        $this->assertNull(LmsRole::Np->extraAccess());
        $this->assertSame(1, LmsAccess::Admin->managerType());
        $this->assertSame(4, LmsAccess::Reports->managerType());
    }

    public function test_a_talkehr_users_practice_is_identified_by_source_and_practice_id(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'talkehr', 'external_practice_id' => '1011163',
            'name' => 'Testing Practice', 'address' => '1 Main St, Albany, NY 12207',
        ]);

        $practice = LmsPractice::resolveFor($user);

        $this->assertSame('talkehr', $practice->source);
        $this->assertSame('TEHR-1011163', $practice->company_code);
        $this->assertSame('Testing Practice', $practice->name);
        $this->assertSame('NY', $practice->state);

        // A colleague at the same practice gets the same LMS practice (BR-02).
        $colleague = User::factory()->create();
        Practice::factory()->create(['user_id' => $colleague->id, 'source_system' => 'talkehr', 'external_practice_id' => '1011163']);

        $this->assertTrue(LmsPractice::resolveFor($colleague)->is($practice));
        $this->assertSame(1, LmsPractice::count());
    }

    public function test_the_practice_picked_at_sign_in_decides_the_lms_practice(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'external_practice_id' => '500', 'name' => 'Home Practice']);

        $picked = LmsPractice::resolveFor($user, ['id' => '777', 'name' => 'Second Practice']);

        $this->assertSame('CC-777', $picked->company_code);
        $this->assertSame('Second Practice', $picked->name);
        // Only the user's own practice comes with an address.
        $this->assertNull($picked->state);
    }

    public function test_a_practice_that_signed_up_on_marketplace_gets_an_mp_code(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id, 'name' => 'Direct Clinic']);

        $this->assertSame('MP-'.$practice->id, LmsPractice::resolveFor($user)->company_code);
        $this->assertNull(LmsPractice::resolveFor(User::factory()->create()), 'No practice record, no LMS practice.');
    }

    public function test_an_existing_company_is_found_by_its_exact_code_not_a_partial_match(): void
    {
        Http::fake(fn ($request) => Http::response(match ($request['wsfunction']) {
            // IOMAD's LIKE search returns both for "TEHR-101".
            'block_iomad_company_admin_get_companies' => ['companies' => [
                ['id' => 40, 'code' => 'TEHR-1011163'],
                ['id' => 41, 'code' => 'tehr-101'],
            ]],
            default => null,
        }));

        $this->assertSame(41, (new MoodleClient)->findCompanyByCode('TEHR-101')['id']);
    }

    public function test_ensure_company_reuses_a_backfilled_company_before_creating_one(): void
    {
        Http::fake(fn ($request) => Http::response(match ($request['wsfunction']) {
            'block_iomad_company_admin_get_companies' => ['companies' => [['id' => 12, 'code' => 'TEHR-55']]],
            default => null,
        }));
        $practice = LmsPractice::create(['source' => 'talkehr', 'external_practice_id' => '55', 'company_code' => 'TEHR-55', 'name' => 'Backfilled']);

        $this->assertSame(12, (new MoodleClient)->ensureCompany($practice));
        $this->assertSame(12, $practice->fresh()->moodle_company_id);
        Http::assertNotSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_create_companies');

        // Saved id: no more lookups.
        Http::assertSentCount(1);
        $this->assertSame(12, (new MoodleClient)->ensureCompany($practice->fresh()));
        Http::assertSentCount(1);
    }

    public function test_a_new_company_fits_iomads_name_and_short_name_limits(): void
    {
        Http::fake(fn ($request) => Http::response(match ($request['wsfunction']) {
            'block_iomad_company_admin_get_companies' => ['companies' => []],
            'block_iomad_company_admin_create_companies' => [['id' => 99]],
            default => null,
        }));
        $practice = LmsPractice::create([
            'source' => 'talkehr', 'external_practice_id' => '1011163', 'company_code' => 'TEHR-1011163',
            'name' => 'Northeast Orthopedics and Sports Medicine of Greater New Jersey LLC',
        ]);

        $this->assertSame(99, (new MoodleClient)->ensureCompany($practice));

        Http::assertSent(function ($request) {
            if ($request['wsfunction'] !== 'block_iomad_company_admin_create_companies') {
                return false;
            }
            $company = $request['companies'][0];

            return mb_strlen($company['name']) === 50
                && $company['shortname'] === 'tehr_1011163'
                && $company['code'] === 'TEHR-1011163'
                && $company['country'] === 'US';
        });
    }

    public function test_a_clashing_company_name_is_retried_with_the_code_added(): void
    {
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts) {
            if ($request['wsfunction'] !== 'block_iomad_company_admin_create_companies') {
                return Http::response(null);
            }

            return Http::response(++$attempts === 1
                ? ['exception' => 'dml_write_exception', 'errorcode' => 'dmlwriteexception', 'message' => 'Error writing to database']
                : [['id' => 7]]);
        });

        $this->assertSame(7, (new MoodleClient)->createCompany('Family Medicine', 'CC-9'));
        Http::assertSent(fn ($request) => ($request['companies'][0]['name'] ?? null) === 'Family Medicine (CC-9)');
    }

    public function test_assigning_a_user_checks_iomads_result(): void
    {
        Http::fake(fn ($request) => Http::response(['users' => [['userid' => 5, 'companyid' => 3, 'result' => true, 'message' => '']]]));
        (new MoodleClient)->assignToCompany(5, 3, LmsRole::MANAGER_REPORTER);

        Http::assertSent(fn ($request) => $request['users'][0]['managertype'] === 4);
    }

    public function test_assigning_a_user_fails_loudly_when_iomad_reports_no_result(): void
    {
        Http::fake(fn ($request) => Http::response(['users' => []]));

        $this->expectException(RuntimeException::class);
        (new MoodleClient)->assignToCompany(5, 3, LmsRole::MANAGER_USER);
    }

    public function test_courses_and_suspension_accept_iomads_bare_true_answer(): void
    {
        Http::fake(fn () => Http::response('true'));
        $moodle = new MoodleClient;

        $moodle->assignCoursesToCompany(3, [12, 13]);
        $moodle->setCompanySuspended(3, true);

        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_courses'
            && count($request['courses']) === 2 && $request['courses'][1]['courseid'] === 13);
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_edit_companies'
            && $request['companies'][0]['suspended'] === 1);
    }

    public function test_new_lms_users_get_the_configured_language(): void
    {
        Http::fake(fn ($request) => Http::response([['id' => 1]]));
        $user = User::factory()->create();

        (new MoodleClient)->createUser($user);
        Http::assertSent(fn ($request) => ! isset($request['users'][0]['lang']));

        config(['services.moodle.user_lang' => 'en']);
        (new MoodleClient)->createUser($user);
        Http::assertSent(fn ($request) => ($request['users'][0]['lang'] ?? null) === 'en');
    }

    public function test_a_practice_knows_whether_it_has_an_active_admin(): void
    {
        $practice = LmsPractice::create(['source' => 'talkehr', 'external_practice_id' => '1', 'company_code' => 'TEHR-1', 'name' => 'P']);
        $staff = LmsMembership::create(['user_id' => User::factory()->create()->id, 'lms_practice_id' => $practice->id, 'role' => LmsRole::Provider]);

        $this->assertFalse($practice->hasAdmin());

        $admin = LmsMembership::create(['user_id' => User::factory()->create()->id, 'lms_practice_id' => $practice->id, 'role' => LmsRole::Admin, 'manager_type' => 1]);
        $this->assertTrue($practice->hasAdmin());
        $this->assertTrue($admin->isPracticeAdmin());
        $this->assertFalse($staff->isPracticeAdmin());

        $admin->update(['suspended_at' => now()]);
        $this->assertFalse($practice->hasAdmin());
    }
}
