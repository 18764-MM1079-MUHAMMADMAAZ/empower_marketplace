<?php

namespace Tests\Feature;

use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\LmsOffboarding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Phase 5 of the LMS practice onboarding: moving existing LMS companies and users onto practices. */
class LmsMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** The LMS companies, as on live: Empower (default), two practices without codes. */
    private array $companies = [
        1 => ['id' => 1, 'name' => 'Empower', 'code' => 'ehcp'],
        2 => ['id' => 2, 'name' => 'Hudson Pro Health', 'code' => ''],
        3 => ['id' => 3, 'name' => 'Testing Practice', 'code' => ''],
    ];

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.moodle.token' => 'test-token', 'services.moodle.base_url' => 'https://lms.test']);
        $this->csv = tempnam(sys_get_temp_dir(), 'lms').'.csv';

        Http::fake(function ($request) {
            return Http::response(match ($request['wsfunction']) {
                'block_iomad_company_admin_get_companies' => ['companies' => array_values(array_filter(
                    $this->companies,
                    fn ($c) => $request['criteria'][0]['key'] === 'name' || stripos($c['code'], $request['criteria'][0]['value']) !== false,
                ))],
                'block_iomad_company_admin_edit_companies' => $this->editCompany($request['companies'][0]),
                'core_user_get_users_by_field' => $request['field'] === 'id' ? [['id' => (int) $request['values'][0], 'idnumber' => '']] : [],
                'block_iomad_company_admin_assign_users' => ['users' => [['result' => true, 'message' => '']]],
                'block_iomad_company_admin_assign_courses' => 'true',
                default => null,
            });
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        parent::tearDown();
    }

    private function editCompany(array $fields): string
    {
        if (isset($fields['code'])) {
            $this->companies[$fields['id']]['code'] = $fields['code'];
        }

        return 'true';
    }

    private function mapping(array $rows): string
    {
        $lines = ['moodle_company_id,company_name,source,practice_id,licensed_outside_marketplace'];

        foreach ($rows as $row) {
            $lines[] = implode(',', $row);
        }

        file_put_contents($this->csv, "\u{FEFF}".implode("\n", $lines)."\n");

        return $this->csv;
    }

    /** A Marketplace user already provisioned on the LMS (the old way), at talkEHR practice $practiceId. */
    private function legacyUser(string $practiceId = '1011163', array $user = [], bool $buys = true): User
    {
        $client = User::factory()->create(['moodle_user_id' => 900 + User::count(), ...$user]);
        Practice::factory()->create(['user_id' => $client->id, 'source_system' => 'talkehr', 'external_practice_id' => $practiceId, 'name' => 'Testing Practice', 'address' => 'Austin, TX 78701']);

        if ($buys) {
            Order::factory()->create([
                'user_id' => $client->id, 'external_practice_id' => $practiceId,
                'package_id' => (Package::where('slug', 'professional')->first() ?? Package::factory()->create(['slug' => 'professional']))->id,
                'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
            ]);
        }

        return $client;
    }

    private function wrote(string $function): int
    {
        return Http::recorded(fn ($request) => $request['wsfunction'] === $function)->count();
    }

    // --- The mapping template ---

    public function test_the_template_lists_every_lms_company_with_suggestions(): void
    {
        $this->companies[2]['code'] = 'TEHR-555';
        Practice::factory()->create(['name' => 'Testing Practice', 'source_system' => 'cch', 'external_practice_id' => '77']);

        $this->artisan('lms:migrate-practices', ['--template' => $this->csv])
            ->expectsOutputToContain('3 LMS companies written')
            ->assertSuccessful();

        $rows = array_map('str_getcsv', file($this->csv, FILE_IGNORE_NEW_LINES));
        $this->assertSame(['moodle_company_id', 'company_name', 'current_code', 'source', 'practice_id', 'licensed_outside_marketplace', 'suggested_from'], $rows[0]);
        $this->assertSame(['1', 'Empower', 'ehcp', '', '', '', ''], $rows[1]);
        $this->assertSame(['talkehr', '555', 'company code'], [$rows[2][3], $rows[2][4], $rows[2][6]]);
        $this->assertSame(['cch', '77'], [$rows[3][3], $rows[3][4]]);
        Http::assertNotSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_edit_companies');
    }

    public function test_relative_paths_are_taken_from_the_app_folder_wherever_artisan_runs(): void
    {
        $relative = 'storage/framework/testing-lms-companies.csv';
        $cwd = getcwd();
        chdir(sys_get_temp_dir());

        try {
            $this->artisan('lms:migrate-practices', ['--template' => $relative])->assertSuccessful();
            $this->artisan('lms:migrate-practices', ['--mapping' => $relative, '--companies-only' => true])->assertSuccessful();
        } finally {
            chdir($cwd);
        }

        $this->assertFileExists(base_path($relative));
        @unlink(base_path($relative));

        $this->artisan('lms:migrate-practices', ['--mapping' => 'storage/app/missing.csv'])
            ->expectsOutputToContain('Create it first with --template=storage/app/missing.csv')
            ->assertFailed();
    }

    // --- Companies (SR-02) ---

    public function test_a_dry_run_shows_the_plan_and_changes_nothing(): void
    {
        $this->artisan('lms:migrate-practices', ['--mapping' => $this->mapping([[1, 'Empower', '', '', ''], [3, 'Testing', 'talkehr', '1011163', '']])])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('set code TEHR-1011163')
            ->assertSuccessful();

        $this->assertSame(0, $this->wrote('block_iomad_company_admin_edit_companies'));
        $this->assertSame(0, LmsPractice::count());
    }

    public function test_applying_links_each_company_and_keeps_practices_marketplace_doesnt_bill_on(): void
    {
        $this->legacyUser('1011163'); // Billed through Marketplace.

        $this->artisan('lms:migrate-practices', ['--mapping' => $this->mapping([
            [1, 'Empower', '', '', ''],
            [2, 'Hudson', 'cch', '4040', ''],
            [3, 'Testing', 'talkehr', '1011163', ''],
        ]), '--companies-only' => true, '--apply' => true])->assertSuccessful();

        $this->assertSame('CC-4040', $this->companies[2]['code']);
        $this->assertSame('TEHR-1011163', $this->companies[3]['code']);
        $this->assertSame('ehcp', $this->companies[1]['code'], 'Not a practice: left alone.');

        $hudson = LmsPractice::where('company_code', 'CC-4040')->sole();
        $this->assertSame(2, $hudson->moodle_company_id);
        $this->assertSame('Hudson Pro Health', $hudson->name);
        $this->assertTrue($hudson->licensed_outside_marketplace, 'No Marketplace order: kept on.');
        $this->assertFalse(LmsPractice::where('company_code', 'TEHR-1011163')->sole()->licensed_outside_marketplace);

        // Running it again does nothing.
        $edits = $this->wrote('block_iomad_company_admin_edit_companies');
        $this->artisan('lms:migrate-practices', ['--mapping' => $this->csv, '--companies-only' => true, '--apply' => true])->assertSuccessful();
        $this->assertSame($edits, $this->wrote('block_iomad_company_admin_edit_companies'));
    }

    public function test_a_practice_kept_on_is_never_suspended_and_its_staff_can_use_the_lms(): void
    {
        $this->artisan('lms:migrate-practices', ['--mapping' => $this->mapping([[2, 'Hudson', 'cch', '4040', 'yes']]), '--companies-only' => true, '--apply' => true]);
        $staff = User::factory()->create();
        Practice::factory()->create(['user_id' => $staff->id, 'source_system' => 'cch', 'external_practice_id' => '4040']);

        app(LmsOffboarding::class)->nightlyCheck();

        $this->assertFalse(LmsPractice::sole()->isSuspended());
        $this->assertTrue($staff->hasLmsAccess());
    }

    public function test_mapping_mistakes_stop_everything(): void
    {
        $this->companies[1]['code'] = 'TEHR-1011163';

        $this->artisan('lms:migrate-practices', ['--mapping' => $this->mapping([
            [2, 'Hudson', 'cch', '4040', ''],
            [3, 'Testing', 'talkehr', '1011163', ''], // code already on company 1
            [9, 'Gone', 'talkehr', '5', ''],
            [2, 'Hudson', 'athena', '6', ''],
        ]), '--apply' => true])
            ->expectsOutputToContain('Code TEHR-1011163 is already on LMS company #1.')
            ->expectsOutputToContain('No LMS company #9.')
            ->expectsOutputToContain('Source must be talkehr, cch or marketplace')
            ->expectsOutputToContain('3 mapping row(s) need fixing. Nothing was changed.')
            ->assertFailed();

        $this->assertSame(0, $this->wrote('block_iomad_company_admin_edit_companies'));
        $this->assertSame(0, LmsPractice::count());
    }

    // --- Existing LMS users ---

    public function test_existing_lms_users_join_their_practice_company_without_new_emails(): void
    {
        $admin = $this->legacyUser(user: ['is_practice_admin' => true, 'email' => 'wayne@testing.com']);
        $alsoAdmin = $this->legacyUser(user: ['is_practice_admin' => true], buys: false);
        $om = $this->legacyUser(user: ['title' => 'Office Manager'], buys: false);

        $this->artisan('lms:migrate-practices', ['--mapping' => $this->mapping([[3, 'Testing', 'talkehr', '1011163', '']]), '--apply' => true])
            ->expectsOutputToContain('Users moved: 3')
            ->assertSuccessful();

        $practice = LmsPractice::sole();
        $this->assertSame(3, $practice->moodle_company_id);
        Http::assertNotSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_create_companies');
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_users' && $request['users'][0]['companyid'] === 3 && $request['users'][0]['userid'] === $admin->moodle_user_id && $request['users'][0]['managertype'] === 1);

        $this->assertSame([LmsRole::Admin, LmsRole::MANAGER_COMPANY], [$admin->lmsMemberships()->sole()->role, $admin->lmsMemberships()->sole()->manager_type]);
        $this->assertSame(LmsRole::MANAGER_USER, $alsoAdmin->lmsMemberships()->sole()->manager_type, 'One admin per practice; others ask on the LMS.');
        $this->assertSame(LmsRole::OfficeManager, $om->lmsMemberships()->sole()->role);
        $this->assertSame(0, LmsMembership::whereNull('joined_at')->count());
        $this->assertSame(0, $om->notifications()->count(), 'Their training is not new.');
        // Office Manager: the role course is added (enrolling twice is harmless).
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'enrol_manual_enrol_users' && $request['enrolments'][0]['userid'] === $om->moodle_user_id && $request['enrolments'][0]['courseid'] === 13);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.migrated_user', 'user_id' => $om->id]);
    }

    public function test_users_without_access_are_recorded_and_left_alone_on_the_lms(): void
    {
        $lapsed = $this->legacyUser('2002', ['lms_suspended_at' => now()->subMonth()], buys: false);
        $noPractice = User::factory()->create(['moodle_user_id' => 950]);

        $this->artisan('lms:migrate-practices', ['--apply' => true])
            ->expectsOutputToContain('No practice on record')
            ->expectsOutputToContain('Recorded with access ended: 1')
            ->assertSuccessful();

        $membership = $lapsed->lmsMemberships()->sole();
        $this->assertNotNull($membership->suspended_at);
        $this->assertNull($membership->joined_at);
        Http::assertNotSent(fn ($request) => str_starts_with($request['wsfunction'], 'core_user') || str_contains($request['wsfunction'], 'assign_users'));
        $this->assertSame(0, $noPractice->lmsMemberships()->count());
    }

    public function test_a_user_dry_run_changes_nothing(): void
    {
        $this->legacyUser();

        $this->artisan('lms:migrate-practices')
            ->expectsOutputToContain('joins the practice company with its courses')
            ->expectsOutputToContain('Dry run finished')
            ->assertSuccessful();

        $this->assertSame(0, LmsMembership::count());
        $this->assertSame(0, LmsPractice::count());
        Http::assertNothingSent();
    }
}
