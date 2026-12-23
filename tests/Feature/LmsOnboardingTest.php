<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\LmsAccess;
use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PackageTier;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Jobs\JoinLmsPractice;
use App\Jobs\SyncLmsPracticeName;
use App\Models\IntakeSubmission;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\LmsOnboarding;
use App\Services\MoodleClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\FakesLms;
use Tests\TestCase;

/** Phase 2 of the LMS practice onboarding (lms-practice-onboarding-plan.md, v6 PF-01, A1/B1). */
class LmsOnboardingTest extends TestCase
{
    use FakesLms, RefreshDatabase;

    /** A client at talkEHR practice $practiceId; with $buy, they hold a live Professional order. */
    private function talkehrClient(string $practiceId = '1011163', bool $buy = true, array $user = [], array $practice = []): User
    {
        $client = User::factory()->create(['name' => 'Wayne Best', ...$user]);
        Practice::factory()->create([
            'user_id' => $client->id, 'source_system' => 'talkehr', 'external_practice_id' => $practiceId,
            'name' => 'Testing Practice', 'address' => '1 Main St, Albany, NY 12207', ...$practice,
        ]);

        if ($buy) {
            $package = Package::where('slug', 'professional')->first() ?? Package::factory()->create(['slug' => 'professional', 'is_active' => true]);
            Order::factory()->create([
                'user_id' => $client->id, 'package_id' => $package->id, 'external_practice_id' => $practiceId,
                'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
            ]);
        }

        return $client;
    }

    public function test_only_non_essential_tiers_include_lms_access(): void
    {
        $this->assertFalse(PackageTier::Essential->includesLmsAccess());
        $this->assertTrue(PackageTier::Professional->includesLmsAccess());
        $this->assertTrue(PackageTier::Advanced->includesLmsAccess());
        $this->assertTrue(PackageTier::Complete->includesLmsAccess());
    }

    public function test_state_is_read_from_an_address_or_a_state_name(): void
    {
        $moodle = new MoodleClient;

        $this->assertSame('TX', $moodle->stateOf('12 Main St, Austin, TX 78701'));
        $this->assertSame('NY', $moodle->stateOf('NY'));
        $this->assertSame('CO', $moodle->stateOf('Denver, Colorado'));
        $this->assertNull($moodle->stateOf(null));
    }

    // --- LMS access per practice (decision 2026-12-03) ---

    public function test_one_purchase_gives_lms_access_to_every_staff_member_of_the_practice(): void
    {
        $this->talkehrClient('1011163');
        $colleague = $this->talkehrClient('1011163', buy: false);
        $elsewhere = $this->talkehrClient('999', buy: false);

        $this->assertTrue($colleague->hasLmsAccess());
        $this->assertFalse($elsewhere->hasLmsAccess());
    }

    public function test_a_colleague_loses_access_when_the_buyer_is_deactivated_or_the_order_is_cancelled(): void
    {
        $buyer = $this->talkehrClient('1011163');
        $colleague = $this->talkehrClient('1011163', buy: false);

        $buyer->forceFill(['is_active' => false])->saveQuietly();
        $this->assertFalse($colleague->fresh()->hasLmsAccess());

        $buyer->forceFill(['is_active' => true])->saveQuietly();
        $buyer->orders()->update(['status' => OrderStatus::Cancelled]);
        $this->assertFalse($colleague->fresh()->hasLmsAccess());
    }

    public function test_the_same_practice_id_from_the_other_partner_is_a_different_practice(): void
    {
        $this->talkehrClient('500');
        $careCloudUser = $this->talkehrClient('500', buy: false, practice: ['source_system' => 'cch']);

        $this->assertFalse($careCloudUser->hasLmsAccess());
    }

    // --- The onboarding rules (BR-03 to BR-06) ---

    public function test_a_provider_joins_with_no_request_and_training_straight_away(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient();
        $onboarding = app(LmsOnboarding::class);

        $membership = $onboarding->join($client, $onboarding->practiceFor($client), LmsRole::Provider);

        $this->assertNotNull($membership->joined_at);
        $this->assertSame(LmsRole::MANAGER_USER, $membership->manager_type);
        $this->assertSame(0, $membership->accessRequests()->count());
    }

    public function test_the_admin_on_record_becomes_practice_admin_without_approval_while_there_is_none(): void
    {
        $this->fakeLms();
        $admin = $this->talkehrClient(user: ['is_practice_admin' => true]);
        $onboarding = app(LmsOnboarding::class);
        $practice = $onboarding->practiceFor($admin);

        $this->assertFalse($onboarding->needsApproval($admin, $practice, LmsRole::Admin));
        $membership = $onboarding->join($admin, $practice, LmsRole::Admin);

        $this->assertSame(LmsRole::MANAGER_COMPANY, $membership->manager_type);
        $this->assertSame(0, $membership->accessRequests()->count());
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_users' && $request['users'][0]['managertype'] === 1);
    }

    public function test_anyone_else_asking_for_admin_gets_training_now_and_a_pending_request(): void
    {
        $this->fakeLms();
        $onboarding = app(LmsOnboarding::class);
        $first = $this->talkehrClient();
        $onboarding->join($first, $onboarding->practiceFor($first), LmsRole::Provider);
        $staff = $this->talkehrClient('1011163', buy: false);

        $membership = $onboarding->join($staff, $onboarding->practiceFor($staff), LmsRole::Admin);

        $this->assertNotNull($membership->joined_at, 'Training never waits for approval.');
        $this->assertSame(LmsRole::MANAGER_USER, $membership->manager_type);
        $request = $membership->accessRequests()->sole();
        $this->assertSame(LmsAccess::Admin, $request->access);
        $this->assertSame(LmsAccessRequestStatus::Pending, $request->status);
    }

    public function test_once_a_practice_has_an_admin_even_the_admin_on_record_needs_approval(): void
    {
        $this->fakeLms();
        $first = $this->talkehrClient(user: ['is_practice_admin' => true]);
        $second = $this->talkehrClient('1011163', buy: false, user: ['is_practice_admin' => true]);
        $onboarding = app(LmsOnboarding::class);
        $practice = $onboarding->practiceFor($first);
        $onboarding->join($first, $practice, LmsRole::Admin);

        $this->assertTrue($onboarding->needsApproval($second, $practice->fresh(), LmsRole::Admin));
    }

    public function test_an_office_manager_asks_for_reports(): void
    {
        $this->fakeLms();
        $om = $this->talkehrClient();
        $onboarding = app(LmsOnboarding::class);

        $membership = $onboarding->join($om, $onboarding->practiceFor($om), LmsRole::OfficeManager);

        $this->assertSame(LmsAccess::Reports, $membership->accessRequests()->sole()->access);
        $this->assertSame(LmsRole::MANAGER_USER, $membership->manager_type);
    }

    public function test_the_owner_of_a_practice_that_signed_up_on_marketplace_is_its_admin_on_record(): void
    {
        $owner = User::factory()->create();
        Practice::factory()->create(['user_id' => $owner->id]);
        $onboarding = app(LmsOnboarding::class);

        $this->assertTrue($onboarding->isAdminOnRecord($owner, $onboarding->practiceFor($owner)));
    }

    public function test_when_the_lms_is_unreachable_the_role_is_kept_and_setup_is_queued(): void
    {
        Queue::fake();
        $this->fakeLms(responses: ['core_user_get_users_by_field' => ['exception' => 'x', 'errorcode' => 'servicenotavailable', 'message' => 'Down']]);
        $client = $this->talkehrClient();
        $onboarding = app(LmsOnboarding::class);

        $membership = $onboarding->join($client, $onboarding->practiceFor($client), LmsRole::Np);

        $this->assertNull($membership->joined_at);
        $this->assertSame(LmsRole::Np, $membership->role);
        Queue::assertPushed(JoinLmsPractice::class, fn (JoinLmsPractice $job) => $job->membership->is($membership));
    }

    public function test_the_lms_practice_follows_a_name_change_made_at_the_partner_and_renames_its_lms_company(): void
    {
        Queue::fake();
        $this->fakeLms();
        $client = $this->talkehrClient();
        $onboarding = app(LmsOnboarding::class);
        $lmsPractice = $onboarding->practiceFor($client);
        $lmsPractice->update(['moodle_company_id' => 77]);
        $this->assertSame('Testing Practice', $lmsPractice->name);

        // talkEHR renames the practice; the next sign-in saves it, and setup shows the new name.
        $client->practice->update(['name' => 'Neighborhood Physicians Practice']);
        $this->actingAs($client);

        Livewire::test('lms.onboarding')->assertSee('Neighborhood Physicians Practice')->assertDontSee('Testing Practice');

        $this->assertSame('Neighborhood Physicians Practice', $lmsPractice->fresh()->name);
        Queue::assertPushed(SyncLmsPracticeName::class, fn ($job) => $job->lmsPracticeId === $lmsPractice->id);

        // The job renames the company in the LMS.
        config(['services.moodle.token' => 'test-token']);
        (new SyncLmsPracticeName($lmsPractice->id))->handle(app(MoodleClient::class));
        Http::assertSent(fn ($request) => ($request['wsfunction'] ?? null) === 'block_iomad_company_admin_edit_companies'
            && $request['companies'][0]['id'] === 77 && $request['companies'][0]['name'] === 'Neighborhood Physicians Practice');
    }

    // --- The setup job (PF-01 steps 6-9) ---

    public function test_the_job_creates_the_account_practice_role_and_courses(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient();
        $membership = $this->membershipFor($client, LmsRole::OfficeManager);

        $this->runJoin($membership);

        Http::assertSent(fn ($request) => $request['wsfunction'] === 'core_user_create_users' && $request['users'][0]['username'] === 'mp_'.$client->id);
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_create_companies'
            && $request['companies'][0]['code'] === 'TEHR-1011163' && $request['companies'][0]['name'] === 'Testing Practice');
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_users'
            && $request['users'][0]['userid'] === 5000 && $request['users'][0]['companyid'] === 300 && $request['users'][0]['managertype'] === 0);
        // 6 standard + course 13 (Office Manager) + New York.
        $expected = [6, 12, 14, 15, 16, 18, 13, 9];
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_courses'
            && array_column($request['courses'], 'courseid') === $expected);
        $enrolled = Http::recorded(fn ($request) => $request['wsfunction'] === 'enrol_manual_enrol_users')
            ->map(fn ($pair) => $pair[0]['enrolments'][0]['courseid'])->values()->all();
        $this->assertSame($expected, $enrolled);

        $this->assertNotNull($membership->fresh()->joined_at);
        $this->assertSame(5000, $client->fresh()->moodle_user_id);
        $this->assertSame(300, $membership->lmsPractice->fresh()->moodle_company_id);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.joined', 'user_id' => $client->id]);
    }

    public function test_the_picked_role_is_shown_in_the_lms_practice_role_field_when_configured(): void
    {
        $this->fakeLms();
        $this->runJoin($this->membershipFor($this->talkehrClient(), LmsRole::Np));
        Http::assertNotSent(fn ($request) => isset($request['users'][0]['customfields']));

        config(['services.moodle.role_profile_field' => 'practicerole']);
        $this->runJoin($this->membershipFor($this->talkehrClient('1011163', buy: false), LmsRole::OfficeManager));
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'core_user_update_users'
            && $request['users'][0]['customfields'][0] === ['type' => 'practicerole', 'value' => 'Office Manager']);
    }

    public function test_a_provider_does_not_get_the_compliance_officer_course(): void
    {
        $this->fakeLms();
        $this->runJoin($this->membershipFor($this->talkehrClient(), LmsRole::Provider));

        Http::assertNotSent(fn ($request) => $request['wsfunction'] === 'enrol_manual_enrol_users' && $request['enrolments'][0]['courseid'] === 13);
    }

    public function test_a_second_staff_member_joins_the_same_company_without_creating_another(): void
    {
        $this->fakeLms();
        $this->runJoin($this->membershipFor($this->talkehrClient(), LmsRole::Provider));
        $colleague = $this->talkehrClient('1011163', buy: false);
        $this->runJoin($this->membershipFor($colleague, LmsRole::Np));

        $this->assertSame(1, Http::recorded(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_create_companies')->count());
        $this->assertSame(1, LmsPractice::count());
    }

    public function test_an_enrolment_failure_fails_the_job_for_a_retry_and_setup_stays_unfinished(): void
    {
        $this->fakeLms(responses: ['enrol_manual_enrol_users' => ['exception' => 'x', 'errorcode' => 'wsnoinstance', 'message' => 'no manual enrolment']]);
        $membership = $this->membershipFor($this->talkehrClient());

        try {
            $this->runJoin($membership);
            $this->fail('Expected the job to fail so it is retried.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Moodle enrolment failed', $e->getMessage());
        }

        $this->assertNull($membership->fresh()->joined_at);
    }

    public function test_an_exhausted_job_is_logged_and_admins_are_told(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $membership = $this->membershipFor($this->talkehrClient());

        (new JoinLmsPractice($membership))->failed(new RuntimeException('Invalid token'));

        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.failed', 'user_id' => $membership->user_id]);
        $this->assertSame('LMS setup failed', $admin->notifications()->first()?->data['title']);
    }

    public function test_the_job_does_nothing_without_a_token(): void
    {
        Http::fake();
        config(['services.moodle.token' => null]);

        $this->runJoin($this->membershipFor($this->talkehrClient()));

        Http::assertNothingSent();
    }

    public function test_submitting_the_intake_no_longer_touches_the_lms(): void
    {
        $this->fakeLms();
        $user = $this->talkehrClient();
        IntakeSubmission::factory()->create(['order_id' => $user->orders()->value('id'), 'status' => IntakeSubmissionStatus::Draft, 'wizard_screen' => 'done']);

        $this->viewOrderForms();
        Livewire::actingAs($user)->test('portal')
            ->set('certifiedByName', 'Wayne Best')
            ->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Wayne Best')
            ->set('certifyChecked', true)
            ->call('finalizeIntake');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'lms.test'));
    }

    // --- The role screen (A1 / B1) ---

    public function test_the_first_user_sees_set_up_practice_with_their_partner_role_pre_selected(): void
    {
        $admin = $this->talkehrClient(user: ['is_practice_admin' => true]);

        Livewire::actingAs($admin)->test('lms.onboarding')
            ->assertSee('Set up Testing Practice on Empower LMS')
            ->assertSee('Synced from talkEHR')
            ->assertSee('1011163')
            ->assertSee('New York')
            ->assertSet('role', 'admin')
            ->assertSee('You\'ll be the practice admin, with no approval needed.', false)
            ->assertSee('8 courses, including New York PHI and PII,');
    }

    public function test_a_later_user_sees_join_your_practice_and_who_approves_admin(): void
    {
        $this->fakeLms();
        $admin = $this->talkehrClient(user: ['is_practice_admin' => true]);
        $onboarding = app(LmsOnboarding::class);
        $onboarding->join($admin, $onboarding->practiceFor($admin), LmsRole::Admin);
        $colleague = $this->talkehrClient('1011163', buy: false, user: ['name' => 'Jordan Reyes', 'title' => 'Office Manager']);

        Livewire::actingAs($colleague)->test('lms.onboarding')
            ->assertSee('Testing Practice already has an account on Empower LMS.')
            ->assertSee('Welcome, Jordan')
            ->assertSee('Practice admin: Wayne Best')
            ->assertSet('role', 'office_manager')
            ->assertSee('Reports need approval')
            ->assertSee('Wayne Best will review your reports access.')
            ->assertDontSee('data-lms-role="admin"', false);
    }

    public function test_the_first_person_of_a_practice_is_its_admin_and_nobody_after_them_is_offered_the_role(): void
    {
        $this->fakeLms();
        $first = $this->talkehrClient(user: ['title' => 'Nurse Practitioner']);
        $onboarding = app(LmsOnboarding::class);

        Livewire::actingAs($first)->test('lms.onboarding')
            ->assertSet('role', 'admin')
            ->assertSee('data-lms-role="admin"', false)
            ->assertSee('no approval needed');

        $membership = $onboarding->join($first, $onboarding->practiceFor($first), LmsRole::Admin);
        $this->assertSame(LmsRole::MANAGER_COMPANY, $membership->manager_type);

        $later = $this->talkehrClient('1011163', buy: false, user: ['is_practice_admin' => true]);

        Livewire::actingAs($later)->test('lms.onboarding')
            ->assertDontSee('data-lms-role="admin"', false)
            ->assertSee('data-lms-role="provider"', false)
            ->assertSee('data-lms-role="np"', false)
            ->assertSee('data-lms-role="office_manager"', false)
            ->set('role', 'admin')
            ->call('continue')
            ->assertHasErrors('role');

        $this->assertSame(0, $later->lmsMemberships()->count());
    }

    public function test_the_first_user_can_only_be_the_admin_and_cannot_change_the_role(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient();

        Livewire::actingAs($client)->test('lms.onboarding')
            ->assertSet('role', 'admin')
            ->assertSee('data-lms-role="admin"', false)
            ->assertDontSee('data-lms-role="provider"', false)
            ->assertDontSee('data-lms-role="np"', false)
            ->assertDontSee('data-lms-role="office_manager"', false)
            ->assertSee('This can\'t be changed.', false)
            ->set('role', 'np')
            ->call('continue')
            ->assertRedirect(route('lms.launch'));

        $membership = $client->lmsMemberships()->sole();
        $this->assertSame(LmsRole::Admin, $membership->role);
        $this->assertNotNull($membership->joined_at);
    }

    public function test_a_joining_user_picks_a_non_admin_role_and_gets_it(): void
    {
        $this->fakeLms();
        $admin = $this->talkehrClient(user: ['is_practice_admin' => true]);
        $onboarding = app(LmsOnboarding::class);
        $onboarding->join($admin, $onboarding->practiceFor($admin), LmsRole::Admin);
        $colleague = $this->talkehrClient('1011163', buy: false, user: ['name' => 'Jordan Reyes']);

        Livewire::actingAs($colleague)->test('lms.onboarding')
            ->assertDontSee('data-lms-role-fixed', false)
            ->set('role', 'np')
            ->call('continue')
            ->assertRedirect(route('lms.launch'));

        $this->assertSame(LmsRole::Np, $colleague->lmsMemberships()->sole()->role);
    }

    public function test_after_setup_the_role_screen_returns_to_the_lms_sign_in_that_sent_them(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient();
        session(['lms_setup_return_url' => 'https://marketplace.test/oauth/authorize?state=xyz']);

        Livewire::actingAs($client)->test('lms.onboarding')
            ->set('role', 'provider')
            ->call('continue')
            ->assertRedirect('https://marketplace.test/oauth/authorize?state=xyz');
    }

    public function test_a_set_up_user_skips_the_role_screen(): void
    {
        $client = $this->talkehrClient();
        $this->membershipFor($client)->update(['joined_at' => now()]);

        Livewire::actingAs($client)->test('lms.onboarding')->assertRedirect(route('lms.launch'));
    }

    public function test_without_lms_access_the_role_screen_sends_them_to_the_packages(): void
    {
        Livewire::actingAs($this->talkehrClient(buy: false))->test('lms.onboarding')->assertRedirect(route('home').'#pricing');
    }

    public function test_an_unreachable_lms_shows_the_finishing_setup_state_with_retry(): void
    {
        Queue::fake();
        $this->fakeLms(responses: ['core_user_get_users_by_field' => ['exception' => 'x', 'errorcode' => 'down', 'message' => 'Down']]);
        $client = $this->talkehrClient();

        Livewire::actingAs($client)->test('lms.onboarding')
            ->set('role', 'provider')
            ->call('continue')
            ->assertSet('settingUp', true)
            ->assertSee('We\'re finishing your setup', false)
            ->call('retry')
            ->assertDispatched('toast');
    }

    // --- Admin submission card ---

    public function test_the_admin_card_shows_the_practice_role_and_pending_request_and_can_retry(): void
    {
        $this->fakeLms();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = $this->talkehrClient();
        $submission = IntakeSubmission::factory()->create(['order_id' => $client->orders()->value('id'), 'status' => IntakeSubmissionStatus::Submitted, 'submitted_at' => now()]);

        Livewire::actingAs($admin)->test('admin.submission-detail', ['submission' => $submission])
            ->assertSee('Empower LMS (Moodle)')
            ->assertSee('Not set up');

        $onboarding = app(LmsOnboarding::class);
        $onboarding->join($client, $onboarding->practiceFor($client), LmsRole::OfficeManager);

        Livewire::actingAs($admin)->test('admin.submission-detail', ['submission' => $submission])
            ->assertSee('Set up')
            ->assertSee('Testing Practice (TEHR-1011163): Office Manager, request pending')
            ->call('retryLmsSetup')
            ->assertDispatched('toast');
    }

    public function test_the_admin_card_is_hidden_for_essential(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => Package::factory()->create(['slug' => 'essential'])->id]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Submitted, 'submitted_at' => now()]);

        Livewire::actingAs($admin)->test('admin.submission-detail', ['submission' => $submission])
            ->assertDontSee('Empower LMS (Moodle)');
    }

    public function test_memberships_are_unique_per_user_and_practice(): void
    {
        $client = $this->talkehrClient();
        $membership = $this->membershipFor($client);

        $this->expectException(QueryException::class);
        LmsMembership::create(['user_id' => $client->id, 'lms_practice_id' => $membership->lms_practice_id, 'role' => LmsRole::Np]);
    }

    public static function partnerRoles(): array
    {
        return [
            'Admin' => ['Admin', 'admin'],
            'Administrator' => ['Administrator', 'admin'],
            'Provider' => ['Provider', 'provider'],
            'N.P/P.A' => ['N.P/P.A', 'np'],
            'Office Manager' => ['Office Manager', 'office_manager'],
            'Other Staff' => ['Other Staff', 'provider'],
        ];
    }

    #[DataProvider('partnerRoles')]
    public function test_the_lms_role_follows_the_partner_role_and_cannot_be_changed(string $partnerRole, string $expected): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient(user: ['partner_role' => $partnerRole, 'is_practice_admin' => true]);

        $page = Livewire::actingAs($client)->test('lms.onboarding')
            ->assertSet('role', $expected)
            ->assertSeeHtml('data-lms-role-fixed')
            ->assertSee('Your role comes from talkEHR');

        foreach (['admin', 'provider', 'np', 'office_manager'] as $other) {
            $other === $expected ? $page->assertSeeHtml('data-lms-role="'.$other.'"') : $page->assertDontSeeHtml('data-lms-role="'.$other.'"');
        }

        // Setting another role from the browser is overridden when continuing.
        $page->set('role', $expected === 'provider' ? 'office_manager' : 'provider')->call('continue');

        $this->assertSame($expected, $client->lmsMemberships()->sole()->role->value);
    }

    public function test_a_talkehr_user_sent_as_is_admin_gets_the_lms_admin_role_whatever_their_role(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient(user: ['partner_role' => 'Provider', 'partner_is_admin' => true, 'is_practice_admin' => true]);

        $page = Livewire::actingAs($client)->test('lms.onboarding')
            ->assertSet('role', 'admin')
            ->assertSeeHtml('data-lms-role="admin"')
            ->assertDontSeeHtml('data-lms-role="provider"');
        $page->set('role', 'provider')->call('continue');

        $this->assertSame('admin', $client->lmsMemberships()->sole()->role->value);
    }

    public function test_a_talkehr_provider_who_is_not_is_admin_stays_a_provider(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient(user: ['partner_role' => 'Provider', 'partner_is_admin' => false, 'is_practice_admin' => true]);

        Livewire::actingAs($client)->test('lms.onboarding')->assertSet('role', 'provider');
    }

    public function test_a_carecloud_office_manager_gets_the_lms_admin_role(): void
    {
        $this->fakeLms();
        $client = $this->talkehrClient(user: ['partner_role' => 'Office Manager', 'is_practice_admin' => true], practice: ['source_system' => 'cch']);

        $page = Livewire::actingAs($client)->test('lms.onboarding')
            ->assertSet('role', 'admin')
            ->assertSeeHtml('data-lms-role-fixed');
        $page->set('role', 'provider')->call('continue');

        $this->assertSame('admin', $client->lmsMemberships()->sole()->role->value);
    }

    public function test_a_user_without_a_partner_role_still_picks_their_role(): void
    {
        $this->fakeLms();
        $admin = $this->talkehrClient(user: ['is_practice_admin' => true]);
        $onboarding = app(LmsOnboarding::class);
        $onboarding->join($admin, $onboarding->practiceFor($admin), LmsRole::Admin);
        $colleague = $this->talkehrClient('1011163', buy: false, user: ['name' => 'Jordan Reyes', 'partner_role' => null]);

        Livewire::actingAs($colleague)->test('lms.onboarding')
            ->assertDontSee('Your role comes from')
            ->assertSeeHtml('data-lms-role="provider"')
            ->assertSeeHtml('data-lms-role="np"');
    }
}
