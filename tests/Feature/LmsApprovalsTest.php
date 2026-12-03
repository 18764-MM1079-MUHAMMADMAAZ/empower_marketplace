<?php

namespace Tests\Feature;

use App\Enums\LmsAccess;
use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\LmsAdminInviteController;
use App\Mail\LmsAdminInviteMail;
use App\Models\LmsAccessRequest;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\LmsApprovals;
use App\Services\LmsOnboarding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Concerns\FakesLms;
use Tests\TestCase;

/** Phase 3 of the LMS practice onboarding: approvals (C1, C3), the admin invite (C4, C2) and its follow-ups (BR-13 to BR-17). */
class LmsApprovalsTest extends TestCase
{
    use FakesLms, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->fakeLms();
    }

    /** A talkEHR user at practice 1011163; the first one made holds the practice's LMS order. */
    private function staff(string $name, array $user = [], array $practice = []): User
    {
        $client = User::factory()->create(['name' => $name, ...$user]);
        Practice::factory()->create([
            'user_id' => $client->id, 'source_system' => 'talkehr', 'external_practice_id' => '1011163',
            'name' => 'Testing Practice', 'address' => '1 Main St, Albany, NY 12207', ...$practice,
        ]);

        if (Order::count() === 0) {
            $package = Package::factory()->create(['slug' => 'professional', 'is_active' => true]);
            Order::factory()->create([
                'user_id' => $client->id, 'package_id' => $package->id, 'external_practice_id' => '1011163',
                'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
            ]);
        }

        return $client;
    }

    private function join(User $user, LmsRole $role): LmsMembership
    {
        $onboarding = app(LmsOnboarding::class);

        return $onboarding->join($user, $onboarding->practiceFor($user), $role);
    }

    private function practice(): LmsPractice
    {
        return LmsPractice::sole();
    }

    private function empowerAdmin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'name' => 'Empower Team']);
    }

    /** The practice admin, set up through the role screen (admin on record, no admin yet). */
    private function practiceAdmin(): User
    {
        $admin = $this->staff('Wayne Best', ['email' => 'wayne@testing.com']);
        $this->practiceWithAdminOnRecord();
        $this->join($admin, LmsRole::Admin);

        return $admin;
    }

    private function practiceWithAdminOnRecord(string $email = 'wayne@testing.com'): LmsPractice
    {
        $practice = LmsPractice::first() ?? LmsPractice::resolveFor(User::whereHas('practice')->first());
        $practice->rememberAdminOnRecord([['first_name' => 'Wayne', 'last_name' => 'Best', 'email' => $email]]);

        return $practice;
    }

    // --- Admin on record (SR-10) ---

    public function test_the_admins_sent_at_sso_sign_in_become_the_practices_admin_on_record(): void
    {
        $user = $this->staff('Jordan Reyes');
        session(['sso_practice_admins' => [
            ['user_name' => 'nobody'],
            ['user_name' => 'wbest', 'first_name' => 'Wayne', 'last_name' => 'Best', 'email' => 'Wayne@Testing.com'],
        ]]);

        $practice = app(LmsOnboarding::class)->practiceFor($user);

        $this->assertSame('wayne@testing.com', $practice->admin_on_record_email);
        $this->assertSame('Wayne Best', $practice->admin_on_record_name);
    }

    public function test_the_admin_on_record_is_recognised_by_email_and_takes_admin_without_approval(): void
    {
        $wayne = $this->staff('Wayne Best', ['email' => 'wayne@testing.com']);
        $practice = $this->practiceWithAdminOnRecord();

        $this->assertTrue(app(LmsOnboarding::class)->isAdminOnRecord($wayne, $practice));
        $this->assertSame(LmsRole::MANAGER_COMPANY, $this->join($wayne, LmsRole::Admin)->manager_type);
    }

    // --- The admin invite (BR-15, C4) ---

    public function test_the_first_colleague_joining_a_practice_with_no_admin_invites_the_admin_on_record(): void
    {
        $this->staff('Jordan Reyes');
        $this->practiceWithAdminOnRecord();

        $this->join(User::first(), LmsRole::Provider);

        Mail::assertQueued(LmsAdminInviteMail::class, function (LmsAdminInviteMail $mail) {
            $html = $mail->render();

            return $mail->hasTo('wayne@testing.com') && ! $mail->reminder
                && str_contains($html, 'Hi Wayne Best') && str_contains($html, 'Sign in and become practice admin')
                && str_contains($html, route('lms.invite', $this->practice()));
        });
        $this->assertNotNull($this->practice()->admin_invite_sent_at);

        // Sent once.
        $this->join($this->staff('Sam Lee'), LmsRole::Np);
        Mail::assertQueued(LmsAdminInviteMail::class, 1);
    }

    public function test_the_practices_office_managers_are_copied_on_the_invite(): void
    {
        $om = $this->staff('Olive Manager');
        $this->practiceWithAdminOnRecord();
        $this->join($om, LmsRole::OfficeManager);

        Mail::assertQueued(LmsAdminInviteMail::class, fn ($mail) => $mail->hasTo('wayne@testing.com') && $mail->hasCc($om->email));

        config(['services.moodle.invite_cc_office_managers' => false]);
        $this->assertSame([], app(LmsApprovals::class)->officeManagerEmails($this->practice()));
    }

    public function test_no_invite_when_the_admin_on_record_is_the_one_joining(): void
    {
        $this->practiceAdmin();

        Mail::assertNotQueued(LmsAdminInviteMail::class);
    }

    public function test_with_no_admin_email_the_invite_goes_to_the_practices_main_email(): void
    {
        $user = $this->staff('Jordan Reyes', practice: ['main_email' => 'front@testing.com']);

        $this->join($user, LmsRole::Provider);

        Mail::assertQueued(LmsAdminInviteMail::class, fn ($mail) => $mail->hasTo('front@testing.com'));
    }

    public function test_with_no_email_at_all_the_empower_team_is_told_to_contact_the_practice(): void
    {
        $team = $this->empowerAdmin();

        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);

        Mail::assertNotQueued(LmsAdminInviteMail::class);
        $this->assertSame('No admin email for an LMS practice', $team->notifications()->first()->data['title']);
    }

    // --- Who decides (BR-05, BR-13, BR-14) ---

    public function test_without_a_practice_admin_the_empower_team_gets_the_request(): void
    {
        $team = $this->empowerAdmin();
        $jordan = $this->staff('Jordan Reyes', practice: ['main_email' => 'front@testing.com']);

        $request = $this->join($jordan, LmsRole::OfficeManager)->pendingRequest();

        $this->assertTrue($team->notifications->contains(fn ($n) => $n->data['title'] === 'LMS access request' && str_contains($n->data['url'], 'admin/lms-requests')));
        $this->assertTrue(app(LmsApprovals::class)->canDecide($team, $request));
        $this->assertTrue(app(LmsApprovals::class)->empowerQueue()->contains($request));
    }

    public function test_with_a_practice_admin_the_admin_gets_the_request_and_the_empower_team_does_not(): void
    {
        $team = $this->empowerAdmin();
        $admin = $this->practiceAdmin();

        $request = $this->join($this->staff('Jordan Reyes'), LmsRole::OfficeManager)->pendingRequest();

        $this->assertTrue($admin->notifications->contains(fn ($n) => $n->data['title'] === 'LMS access request' && $n->data['url'] === route('lms.team')));
        $this->assertSame(0, $team->notifications()->count());
        $this->assertTrue(app(LmsApprovals::class)->canDecide($admin, $request));
        $this->assertFalse(app(LmsApprovals::class)->canDecide($team, $request));
        $this->assertFalse(app(LmsApprovals::class)->empowerQueue()->contains($request));
    }

    public function test_nobody_decides_their_own_request_or_another_practices(): void
    {
        $this->practiceAdmin();
        $jordan = $this->staff('Jordan Reyes');
        $request = $this->join($jordan, LmsRole::OfficeManager)->pendingRequest();

        $otherAdmin = User::factory()->create();
        Practice::factory()->create(['user_id' => $otherAdmin->id]);
        $this->membershipFor($otherAdmin, LmsRole::Admin, managerType: LmsRole::MANAGER_COMPANY);

        $this->assertFalse(app(LmsApprovals::class)->canDecide($jordan, $request));
        $this->assertFalse(app(LmsApprovals::class)->canDecide($otherAdmin, $request));
    }

    public function test_when_the_admin_on_record_joins_the_waiting_requests_move_to_them(): void
    {
        $this->empowerAdmin();
        $this->join($this->staff('Jordan Reyes'), LmsRole::OfficeManager);
        $this->join($this->staff('Sam Lee'), LmsRole::Admin);

        $wayne = $this->staff('Wayne Best', ['email' => 'wayne@testing.com']);
        $this->practiceWithAdminOnRecord();
        $this->join($wayne, LmsRole::Admin);

        $this->assertTrue(app(LmsApprovals::class)->empowerQueue()->isEmpty());
        $this->assertSame('LMS access requests are waiting', $wayne->notifications()->first()->data['title']);
        $this->assertStringContainsString('2 access requests are waiting', $wayne->notifications()->first()->data['message']);
    }

    // --- Approve and decline (PF-01 step 12) ---

    public function test_approving_reports_makes_them_company_report_only_in_iomad(): void
    {
        $admin = $this->practiceAdmin();
        $jordan = $this->staff('Jordan Reyes');
        $membership = $this->join($jordan, LmsRole::OfficeManager);

        app(LmsApprovals::class)->approve($membership->pendingRequest(), $admin);

        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_users'
            && $request['users'][0]['managertype'] === LmsRole::MANAGER_REPORTER && $request['users'][0]['companyid'] === 300);
        $this->assertSame(LmsRole::MANAGER_REPORTER, $membership->fresh()->manager_type);
        $request = LmsAccessRequest::sole();
        $this->assertSame(LmsAccessRequestStatus::Approved, $request->status);
        $this->assertSame($admin->id, $request->decided_by);
        $this->assertSame('Your LMS access was approved', $jordan->notifications->firstWhere('data.title', 'Your LMS access was approved')?->data['title']);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.access_approved', 'user_id' => $jordan->id]);
    }

    public function test_the_empower_team_approving_admin_sets_the_practice_admin(): void
    {
        $team = $this->empowerAdmin();
        $sam = $this->staff('Sam Lee');
        $membership = $this->join($sam, LmsRole::Admin);

        app(LmsApprovals::class)->approve($membership->pendingRequest(), $team);

        $this->assertTrue($membership->fresh()->isPracticeAdmin());
        $this->assertTrue($this->practice()->hasAdmin());
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_users' && $request['users'][0]['managertype'] === 1 && $request['users'][0]['userid'] === 5000);
    }

    public function test_when_iomad_refuses_the_approval_nothing_changes(): void
    {
        $admin = $this->practiceAdmin();
        $membership = $this->join($this->staff('Jordan Reyes'), LmsRole::OfficeManager);
        // A second Http::fake() doesn't replace the first: start from a fresh client.
        Http::swap(new Factory);
        Http::fake(fn () => Http::response(['users' => [['result' => false, 'message' => 'nope']]]));

        try {
            app(LmsApprovals::class)->approve($membership->pendingRequest(), $admin);
            $this->fail('Expected the IOMAD refusal to surface.');
        } catch (\RuntimeException) {
        }

        $this->assertSame(LmsRole::MANAGER_USER, $membership->fresh()->manager_type);
        $this->assertSame(LmsAccessRequestStatus::Pending, LmsAccessRequest::sole()->status);
    }

    public function test_declining_keeps_learner_access_and_makes_no_lms_change(): void
    {
        $admin = $this->practiceAdmin();
        $jordan = $this->staff('Jordan Reyes');
        $membership = $this->join($jordan, LmsRole::OfficeManager);
        $assignsBefore = Http::recorded(fn ($r) => $r['wsfunction'] === 'block_iomad_company_admin_assign_users')->count();

        app(LmsApprovals::class)->decline($membership->pendingRequest(), $admin, 'Not an office manager');

        $this->assertSame($assignsBefore, Http::recorded(fn ($r) => $r['wsfunction'] === 'block_iomad_company_admin_assign_users')->count());
        $this->assertSame(LmsRole::MANAGER_USER, $membership->fresh()->manager_type);
        $this->assertNotNull($membership->fresh()->joined_at);
        $this->assertSame('Not an office manager', LmsAccessRequest::sole()->decision_note);
        $this->assertSame(LmsAccessRequestStatus::Declined, LmsAccessRequest::sole()->status);
        $this->assertStringContainsString('Your training courses are not affected', $jordan->notifications->firstWhere('data.title', 'Your LMS access request was declined')->data['message']);
    }

    // --- Day 7 and day 14 (BR-17) ---

    public function test_day_7_resends_the_invite_and_day_14_asks_the_empower_team_to_call(): void
    {
        $team = $this->empowerAdmin();
        $jordan = $this->staff('Jordan Reyes');
        $this->practiceWithAdminOnRecord();
        $this->join($jordan, LmsRole::Provider);
        $this->assertNotNull($this->practice()->admin_invite_sent_at);
        $approvals = app(LmsApprovals::class);

        $this->travel(6)->days();
        $this->assertSame(['reminded' => 0, 'escalated' => 0], $approvals->followUpInvites());

        $this->travel(1)->days();
        $this->artisan('lms:follow-up-admin-invites')->expectsOutputToContain('Invites resent: 1')->assertSuccessful();
        Mail::assertQueued(LmsAdminInviteMail::class, fn ($mail) => $mail->reminder && $mail->hasTo('wayne@testing.com')
            && $mail->envelope()->subject === 'Reminder: Testing Practice is waiting for its Empower LMS admin');
        $this->assertSame(['reminded' => 0, 'escalated' => 0], $approvals->followUpInvites(), 'Resent once.');

        $this->travel(7)->days();
        $this->assertSame(['reminded' => 0, 'escalated' => 1], $approvals->followUpInvites());
        $this->assertTrue($team->notifications->contains(fn ($n) => $n->data['title'] === 'LMS practice has no admin after 14 days'));
        $this->assertSame(['reminded' => 0, 'escalated' => 0], $approvals->followUpInvites(), 'Flagged once.');
    }

    public function test_no_follow_up_once_the_practice_has_an_admin(): void
    {
        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);
        $this->practiceWithAdminOnRecord();
        $this->join($this->staff('Wayne Best', ['email' => 'wayne@testing.com']), LmsRole::Admin);
        $this->practice()->update(['admin_invite_sent_at' => now()->subDays(20)]);

        $this->assertSame(['reminded' => 0, 'escalated' => 0], app(LmsApprovals::class)->followUpInvites());
    }

    public function test_the_follow_up_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('lms:follow-up-admin-invites');
    }

    // --- The invite link (C2) ---

    public function test_a_signed_out_admin_is_sent_to_the_partner_sign_in_and_brought_back(): void
    {
        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);
        $url = route('lms.invite', $this->practice());

        $this->get($url)->assertRedirect(route('login', ['sso' => 'talkehr']));
        $this->assertSame($url, session(LmsAdminInviteController::SESSION_KEY));
    }

    public function test_the_invite_resumes_after_the_talkehr_sign_in_which_saves_the_admin_on_record(): void
    {
        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);
        $wayne = $this->staff('Wayne Best', ['email' => 'wayne@testing.com']);
        $url = route('lms.invite', $this->practice());
        $this->get($url);

        // A fresh fake: the talkEHR sign-in API answers for Wayne, listing him as the practice admin.
        Http::swap(new Factory);
        Http::fake([config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response(['success' => true, 'data' => [
            'external_user_id' => '777', 'email' => 'wayne@testing.com', 'first_name' => 'Wayne', 'last_name' => 'Best',
            'practices' => [['id' => '1011163', 'name' => 'Testing Practice', 'user_name' => 'WAYNE']],
            'selected_practice_id' => '1011163',
            'practice' => ['id' => '1011163', 'name' => 'Testing Practice', 'admins' => [
                ['user_name' => 'WAYNE', 'first_name' => 'Wayne', 'last_name' => 'Best', 'email' => 'wayne@testing.com'],
            ]],
        ]])]);

        Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', 'wayne')
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso')
            ->assertHasNoErrors()
            ->assertRedirect($url);

        $this->assertAuthenticatedAs($wayne);
        $this->get($url)->assertRedirect(route('lms.setup'));
        $this->assertSame('wayne@testing.com', $this->practice()->admin_on_record_email);
        $this->assertFalse(app(LmsOnboarding::class)->needsApproval($wayne->fresh(), $this->practice(), LmsRole::Admin));
    }

    public function test_the_admin_on_record_not_on_the_lms_yet_goes_to_the_role_screen_then_their_team(): void
    {
        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);
        $wayne = $this->staff('Wayne Best', ['email' => 'wayne@testing.com']);
        $this->practiceWithAdminOnRecord();

        $this->actingAs($wayne)->get(route('lms.invite', $this->practice()))->assertRedirect(route('lms.setup'));
        $this->assertSame(route('lms.team'), session('lms_setup_return_url'));

        Livewire::actingAs($wayne)->test('lms.onboarding')
            ->assertSet('role', 'admin')
            ->call('continue')
            ->assertRedirect(route('lms.team'));
        $this->assertTrue($wayne->fresh()->isLmsPracticeAdmin());
    }

    public function test_the_admin_on_record_already_learning_becomes_practice_admin_from_the_invite(): void
    {
        $wayne = $this->staff('Wayne Best', ['email' => 'wayne@testing.com']);
        $this->join($wayne, LmsRole::Provider);
        $this->practiceWithAdminOnRecord();

        $this->actingAs($wayne)->get(route('lms.invite', $this->practice()))->assertRedirect(route('lms.team'));

        $this->assertTrue($wayne->fresh()->isLmsPracticeAdmin());
        Http::assertSent(fn ($request) => $request['wsfunction'] === 'block_iomad_company_admin_assign_users' && $request['users'][0]['managertype'] === 1);
    }

    public function test_someone_else_opening_the_invite_gets_no_admin_rights(): void
    {
        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);
        $this->practiceWithAdminOnRecord();
        $sam = $this->staff('Sam Lee');
        $this->join($sam, LmsRole::Provider);

        $this->actingAs($sam)->get(route('lms.invite', $this->practice()))->assertRedirect(route('lms.launch'));
        $this->assertFalse($sam->fresh()->isLmsPracticeAdmin());
    }

    // --- C1: the practice admin's team page ---

    public function test_the_team_page_is_only_for_the_practice_admin(): void
    {
        $jordan = $this->staff('Jordan Reyes');
        $this->join($jordan, LmsRole::Provider);

        Livewire::actingAs($jordan)->test('lms.team')->assertRedirect(route('lms.launch'));
    }

    public function test_the_practice_admin_sees_the_team_with_ended_access_and_approves_a_request(): void
    {
        $admin = $this->practiceAdmin();
        $jordan = $this->staff('Jordan Reyes', ['email' => 'jordan@testing.com']);
        $this->join($jordan, LmsRole::OfficeManager);
        $gone = $this->staff('Pat Former');
        $this->join($gone, LmsRole::Provider);
        $gone->forceFill(['is_active' => false])->saveQuietly();

        $this->actingAs($admin)->get(route('lms.team'))->assertOk()->assertSee('Testing Practice on Empower LMS');

        Livewire::actingAs($admin)->test('lms.team')
            ->assertSee('Jordan Reyes')
            ->assertSee('asks for')
            ->assertSee('practice training reports')
            ->assertSee('Pat Former')
            ->assertSee('Access ended')
            ->assertSee('Training records kept')
            ->call('approve', LmsAccessRequest::sole()->id)
            ->assertDispatched('toast')
            ->assertSee('Training reports')
            ->assertSee('No requests waiting.');

        $this->assertSame(LmsRole::MANAGER_REPORTER, $jordan->lmsMemberships()->sole()->manager_type);
    }

    public function test_the_practice_admin_can_decline_but_not_a_request_already_handled(): void
    {
        $admin = $this->practiceAdmin();
        $membership = $this->join($this->staff('Jordan Reyes'), LmsRole::Admin);
        $requestId = $membership->pendingRequest()->id;

        Livewire::actingAs($admin)->test('lms.team')->call('decline', $requestId)->assertDispatched('toast');
        $this->assertSame(LmsAccessRequestStatus::Declined, LmsAccessRequest::find($requestId)->status);

        Livewire::actingAs($admin)->test('lms.team')
            ->call('approve', $requestId)
            ->assertDispatched('toast', message: 'This request was already handled.');
        $this->assertSame(LmsAccessRequestStatus::Declined, LmsAccessRequest::find($requestId)->status);
    }

    public function test_practice_admins_get_a_team_link_in_their_account_menu(): void
    {
        $admin = $this->practiceAdmin();

        $this->actingAs($admin)->get(route('account'))->assertSee('LMS Practice Team');
        $this->actingAs($this->staff('Jordan Reyes'))->get(route('account'))->assertDontSee('LMS Practice Team');
    }

    // --- C3: the Empower team queue ---

    public function test_the_empower_queue_shows_invite_status_flags_and_approves(): void
    {
        $team = $this->empowerAdmin();
        $this->join($this->staff('Jordan Reyes'), LmsRole::Provider);
        $this->practiceWithAdminOnRecord();
        $this->practice()->update(['admin_invite_sent_at' => now()->subDays(15), 'admin_escalated_at' => now()]);
        $sam = $this->staff('Sam Lee', ['title' => 'Biller']);
        $request = $this->join($sam, LmsRole::Admin)->pendingRequest();

        $this->actingAs($team)->get(route('admin.lms-requests'))->assertOk()->assertSee('LMS Requests');

        Livewire::actingAs($team)->test('admin.lms-requests')
            ->assertSee('Testing Practice')
            ->assertSee('TEHR-1011163')
            ->assertSee('Admin on record: Wayne Best, wayne@testing.com')
            ->assertSee('No admin after 14 days: call the practice')
            ->assertSee('Invite sent')
            ->assertSee('Sam Lee')
            ->assertSee('Not the admin on record')
            ->assertSee('Source role: Biller')
            ->call('approve', $request->id)
            ->assertDispatched('toast')
            ->assertDontSee('Sam Lee');

        $this->assertTrue($sam->fresh()->isLmsPracticeAdmin());
    }

    public function test_the_empower_team_can_resend_the_invite(): void
    {
        $team = $this->empowerAdmin();
        $this->join($this->staff('Jordan Reyes'), LmsRole::OfficeManager);
        $this->practiceWithAdminOnRecord();

        Livewire::actingAs($team)->test('admin.lms-requests')
            ->assertSee('Send invite')
            ->call('resendInvite', $this->practice()->id)
            ->assertDispatched('toast', message: 'Invite sent to wayne@testing.com.');

        Mail::assertQueued(LmsAdminInviteMail::class, fn ($mail) => $mail->hasTo('wayne@testing.com'));
    }

    public function test_the_lms_requests_page_is_for_empower_admins_only(): void
    {
        $this->actingAs($this->staff('Jordan Reyes'))->get(route('admin.lms-requests'))->assertRedirect();
    }

    // --- B2 on the Marketplace side ---

    public function test_the_order_page_tells_the_requester_their_request_is_waiting(): void
    {
        $jordan = $this->staff('Jordan Reyes');
        $this->join($jordan, LmsRole::OfficeManager);

        $html = view('components.portal._lms-order-cta', ['orders' => collect()])->render();
        $this->assertStringNotContainsString('waiting for approval', $html, 'Nobody signed in.');

        $this->actingAs($jordan);
        $this->assertStringContainsString(
            'Your practice training reports request is waiting for approval.',
            view('components.portal._lms-order-cta', ['orders' => collect()])->render(),
        );
        $this->assertSame(LmsAccess::Reports, $jordan->lmsMemberships()->sole()->pendingRequest()->access);
    }
}
