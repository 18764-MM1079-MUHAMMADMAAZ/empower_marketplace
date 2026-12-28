<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\LmsRole;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\LmsAccessRequest;
use App\Models\LmsMembership;
use App\Models\LmsPractice;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\AccountStatusService;
use App\Services\LmsApprovals;
use App\Services\LmsOffboarding;
use App\Services\LmsOnboarding;
use App\Services\TrialBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Phase 4 of the LMS practice onboarding: offboarding and reactivation (v6 PF-02, BR-09 to BR-12). */
class LmsOffboardingTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{id: int, idnumber: string, username: string, email: string, suspended: int}> */
    private array $moodleUsers = [];

    /** @var array<int, int> company id => suspended */
    private array $companies = [];

    private bool $lmsDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['services.moodle.token' => 'test-token', 'services.moodle.base_url' => 'https://lms.test']);

        // A small in-memory LMS: users, their suspension, and the practice company.
        Http::fake(function ($request) {
            if ($this->lmsDown) {
                return Http::response(['exception' => 'x', 'errorcode' => 'down', 'message' => 'LMS down']);
            }

            return Http::response(match ($request['wsfunction']) {
                'core_user_get_users_by_field' => array_values(array_filter(
                    $this->moodleUsers,
                    fn ($user) => strtolower((string) $user[$request['field']]) === strtolower((string) $request['values'][0]),
                )),
                'core_user_create_users' => [['id' => $this->createMoodleUser($request['users'][0])]],
                'core_user_update_users' => $this->updateMoodleUser($request['users'][0]),
                'block_iomad_company_admin_get_companies' => ['companies' => []],
                'block_iomad_company_admin_create_companies' => [['id' => 300 + LmsPractice::whereNotNull('moodle_company_id')->count()]],
                'block_iomad_company_admin_assign_users' => ['users' => [['result' => true, 'message' => '']]],
                'block_iomad_company_admin_edit_companies' => $this->editCompany($request['companies'][0]),
                'block_iomad_company_admin_assign_courses' => 'true',
                default => null,
            });
        });
    }

    private function createMoodleUser(array $fields): int
    {
        $id = 5000 + count($this->moodleUsers);
        $this->moodleUsers[$id] = ['id' => $id, 'idnumber' => $fields['idnumber'] ?? '', 'username' => $fields['username'], 'email' => $fields['email'], 'suspended' => 0];

        return $id;
    }

    private function updateMoodleUser(array $fields): ?array
    {
        foreach (['idnumber', 'username', 'email', 'suspended'] as $key) {
            if (array_key_exists($key, $fields)) {
                $this->moodleUsers[$fields['id']][$key] = $fields[$key];
            }
        }

        return null;
    }

    private function editCompany(array $fields): string
    {
        $this->companies[$fields['id']] = $fields['suspended'];

        return 'true';
    }

    private function isSuspendedInMoodle(User $user): bool
    {
        return (bool) $this->moodleUsers[$user->fresh()->moodle_user_id ?? $user->moodle_user_id]['suspended'];
    }

    /** A talkEHR user at the practice; the first one holds its LMS order. */
    private function staff(string $name, array $user = [], string $practiceId = '1011163'): User
    {
        $client = User::factory()->create(['name' => $name, 'email' => str($name)->slug('.').'@testing.com', ...$user]);
        Practice::factory()->create([
            'user_id' => $client->id, 'source_system' => 'talkehr', 'external_practice_id' => $practiceId,
            'name' => "Practice {$practiceId}", 'address' => '1 Main St, Albany, NY 12207',
        ]);

        if (Order::where('external_practice_id', $practiceId)->doesntExist()) {
            Order::factory()->create([
                'user_id' => $client->id, 'package_id' => $this->professional()->id, 'external_practice_id' => $practiceId,
                'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
            ]);
        }

        return $client;
    }

    private function professional(): Package
    {
        return Package::where('slug', 'professional')->first() ?? Package::factory()->create(['slug' => 'professional', 'is_active' => true]);
    }

    private function join(User $user, LmsRole $role = LmsRole::Provider): LmsMembership
    {
        $onboarding = app(LmsOnboarding::class);

        return $onboarding->join($user, $onboarding->practiceFor($user), $role);
    }

    #[TestWith([AccountStatus::Suspended, 'Payment failed'])]
    #[TestWith([AccountStatus::Inactive, 'Practice closed'])]
    public function test_suspending_the_account_ends_lms_access_for_everyone_who_joined_and_reactivating_restores_it(AccountStatus $status, string $reason): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $buyer = $this->staff('Ann Buyer', ['is_practice_admin' => true]);
        $colleague = $this->staff('Bob Colleague');
        $elsewhere = $this->staff('Cy Elsewhere', [], '2022');
        $this->join($buyer, LmsRole::Admin);
        $this->join($colleague);
        $this->join($elsewhere);
        $practice = LmsPractice::where('external_practice_id', '1011163')->firstOrFail();

        app(AccountStatusService::class)->change($buyer->account, $status, $reason, null, $admin);

        foreach ([$buyer, $colleague] as $user) {
            $this->assertTrue($this->isSuspendedInMoodle($user));
            $this->assertNotNull($user->lmsMemberships()->first()->suspended_at);
        }
        $this->assertTrue($practice->fresh()->isSuspended());
        $this->assertSame(1, (int) $this->companies[$practice->moodle_company_id]);
        // The whole practice went, so nobody is told that it lost its admin.
        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'lms.admin_lost']);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'lms.reactivated']);
        $this->assertFalse($this->isSuspendedInMoodle($elsewhere));

        app(AccountStatusService::class)->change($buyer->account->fresh(), AccountStatus::Active, 'Issue resolved', null, $admin);

        foreach ([$buyer, $colleague] as $user) {
            $this->assertFalse($this->isSuspendedInMoodle($user));
            $this->assertNull($user->lmsMemberships()->first()->suspended_at);
        }
        $this->assertFalse($practice->fresh()->isSuspended());
        $this->assertTrue($practice->fresh()->hasAdmin());
    }

    public function test_the_nightly_check_ends_access_for_an_account_suspended_earlier(): void
    {
        $user = $this->staff('Ann Buyer');
        $this->join($user);
        // Already suspended before this was enforced, on a practice licensed outside Marketplace.
        LmsPractice::query()->update(['licensed_outside_marketplace' => true]);
        $user->account->update(['status' => AccountStatus::Suspended]);

        app(LmsOffboarding::class)->nightlyCheck();

        $this->assertTrue($this->isSuspendedInMoodle($user));
    }

    public function test_a_marketplace_practice_loses_lms_access_when_its_account_is_suspended(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        Order::factory()->create([
            'user_id' => $user->id, 'package_id' => $this->professional()->id,
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
        ]);
        $this->join($user);
        $this->assertFalse($this->isSuspendedInMoodle($user));

        app(AccountStatusService::class)->change($user->fresh()->account, AccountStatus::Suspended, 'Payment failed', null, User::factory()->create(['role' => UserRole::Admin]));

        $this->assertTrue($this->isSuspendedInMoodle($user));
    }

    public function test_a_practice_picked_at_sign_in_gives_no_lms_access_while_its_account_is_suspended(): void
    {
        $buyer = $this->staff('Ann Buyer');
        $visitor = $this->staff('Cy Elsewhere', [], '2022');
        Order::where('external_practice_id', '2022')->delete();
        session(['sso_active_practice' => ['id' => '1011163', 'name' => 'Practice 1011163']]);
        request()->setLaravelSession(session()->driver());
        $this->assertTrue($visitor->fresh()->hasLmsAccess());

        $buyer->account->update(['status' => AccountStatus::Suspended]);

        $this->assertFalse($visitor->fresh()->hasLmsAccess());
    }

    /** A practice with its buyer (Wayne, practice admin) and a colleague (Jordan), both set up. */
    private function practiceWithTeam(): array
    {
        $wayne = $this->staff('Wayne Best', ['is_practice_admin' => true]);
        $jordan = $this->staff('Jordan Reyes');
        $this->join($wayne, LmsRole::Admin);
        $this->join($jordan);

        return [$wayne, $jordan];
    }

    private function empowerAdmin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    // --- BR-10: the subscription ends, or is renewed ---

    public function test_when_the_subscription_ends_the_practice_and_each_user_are_suspended_and_records_kept(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();

        app(TrialBillingService::class)->cancel($wayne->orders()->sole(), 'term_ended');

        $practice = LmsPractice::sole();
        $this->assertTrue($practice->isSuspended());
        $this->assertSame(1, $this->companies[300], 'The IOMAD company is suspended.');
        $this->assertTrue($this->isSuspendedInMoodle($wayne));
        $this->assertTrue($this->isSuspendedInMoodle($jordan), "IOMAD doesn't suspend users with the company, so each one is.");
        $this->assertSame(2, $practice->memberships()->whereNotNull('suspended_at')->count());
        $this->assertSame(2, LmsMembership::count(), 'Nothing is deleted.');
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.practice_suspended']);
        $this->assertFalse($jordan->fresh()->hasLmsAccess());
    }

    public function test_a_renewal_brings_the_practice_and_the_same_accounts_back(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();
        $jordansAccount = $jordan->fresh()->moodle_user_id;
        app(TrialBillingService::class)->cancel($wayne->orders()->sole(), 'term_ended');

        Order::factory()->create([
            'user_id' => $wayne->id, 'package_id' => $this->professional()->id, 'external_practice_id' => '1011163',
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
        ]);

        $this->assertFalse(LmsPractice::sole()->isSuspended());
        $this->assertSame(0, $this->companies[300]);
        $this->assertFalse($this->isSuspendedInMoodle($jordan));
        $this->assertSame($jordansAccount, $jordan->fresh()->moodle_user_id, 'The same account, no duplicate.');
        $this->assertSame(0, LmsMembership::whereNotNull('suspended_at')->count());
        $this->assertTrue($wayne->fresh()->isLmsPracticeAdmin(), 'Rights come back too.');
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.practice_reactivated']);
    }

    public function test_another_staff_members_live_order_keeps_the_practice_on(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();
        Order::factory()->create([
            'user_id' => $jordan->id, 'package_id' => $this->professional()->id, 'external_practice_id' => '1011163',
            'status' => OrderStatus::Paid, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now(),
        ]);

        app(TrialBillingService::class)->cancel($wayne->orders()->sole(), 'client_requested');

        $this->assertFalse(LmsPractice::sole()->isSuspended());
        $this->assertFalse($this->isSuspendedInMoodle($wayne));
    }

    // --- BR-09: one user is deactivated or deleted ---

    public function test_deactivating_a_colleague_suspends_only_them(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();

        $jordan->update(['is_active' => false]);

        $this->assertTrue($this->isSuspendedInMoodle($jordan));
        $this->assertFalse($this->isSuspendedInMoodle($wayne));
        $this->assertFalse(LmsPractice::sole()->isSuspended());
        $this->assertNotNull($jordan->lmsMemberships()->sole()->suspended_at);

        $jordan->update(['is_active' => true]);
        $this->assertFalse($this->isSuspendedInMoodle($jordan));
        $this->assertNull($jordan->lmsMemberships()->sole()->suspended_at);
    }

    public function test_when_the_only_admin_leaves_the_empower_team_is_alerted_and_gets_the_requests(): void
    {
        $team = $this->empowerAdmin();
        // Jordan holds the order, so the practice stays on when Wayne leaves.
        $jordan = $this->staff('Jordan Reyes');
        $wayne = $this->staff('Wayne Best', ['is_practice_admin' => true]);
        $this->join($jordan);
        $this->join($wayne, LmsRole::Admin);
        $request = $this->join($this->staff('Sam Lee'), LmsRole::OfficeManager)->pendingRequest();

        $wayne->update(['is_active' => false]);

        $this->assertFalse(LmsPractice::sole()->hasAdmin());
        $this->assertTrue($team->notifications->contains(fn ($n) => $n->data['title'] === 'LMS practice lost its admin'));
        $this->assertTrue(app(LmsApprovals::class)->canDecide($team, $request->fresh()));
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.admin_lost']);
    }

    public function test_a_deleted_user_keeps_their_place_as_access_ended_and_their_account_is_suspended(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();
        $accountId = $jordan->fresh()->moodle_user_id;
        $pending = $this->join($this->staff('Sam Lee'), LmsRole::OfficeManager)->pendingRequest();
        $sam = $pending->membership->user;

        $jordan->delete();
        $sam->delete();

        $this->assertSame(1, $this->moodleUsers[$accountId]['suspended']);
        $membership = LmsMembership::where('former_email', 'jordan.reyes@testing.com')->sole();
        $this->assertNull($membership->user_id);
        $this->assertNotNull($membership->suspended_at);
        $this->assertSame('Jordan Reyes', $membership->displayName());
        $this->assertSame('cancelled', LmsAccessRequest::find($pending->id)->status->value);

        Livewire::actingAs($wayne)->test('lms.team')
            ->assertSee('Jordan Reyes')
            ->assertSee('jordan.reyes@testing.com')
            ->assertSee('Access ended')
            ->assertSee('Training records kept')
            ->assertSee('No requests waiting.');
    }

    public function test_deleting_the_buyer_ends_the_practices_subscription(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();

        $wayne->delete();

        $this->assertTrue(LmsPractice::sole()->isSuspended());
        $this->assertTrue($this->isSuspendedInMoodle($jordan));
    }

    public function test_when_the_lms_is_down_at_deletion_the_empower_team_is_asked_to_suspend_by_hand(): void
    {
        $team = $this->empowerAdmin();
        [, $jordan] = $this->practiceWithTeam();
        $this->lmsDown = true;

        $jordan->delete();

        $this->assertTrue($team->notifications->contains(fn ($n) => $n->data['title'] === 'Suspend an LMS account by hand'));
    }

    public function test_a_re_added_user_gets_the_same_account_and_place_back(): void
    {
        [, $jordan] = $this->practiceWithTeam();
        $accountId = $jordan->fresh()->moodle_user_id;
        $membershipId = $jordan->lmsMemberships()->sole()->id;
        $jordan->delete();

        $again = $this->staff('Jordan Reyes');
        $this->join($again, LmsRole::Np);

        $this->assertSame($accountId, $again->fresh()->moodle_user_id, 'No duplicate account.');
        $this->assertSame(0, $this->moodleUsers[$accountId]['suspended']);
        $this->assertSame((string) $again->id, $this->moodleUsers[$accountId]['idnumber']);
        $membership = $again->lmsMemberships()->sole();
        $this->assertSame($membershipId, $membership->id, 'One person at the practice, not two.');
        $this->assertNull($membership->suspended_at);
        $this->assertSame(LmsRole::Np, $membership->role);
    }

    public function test_an_account_claimed_by_a_missing_user_is_taken_over_when_the_email_is_the_same(): void
    {
        Queue::fake();
        $this->createMoodleUser(['idnumber' => '777', 'username' => 'someone', 'email' => 'jordan.reyes@testing.com']);
        $jordan = $this->staff('Jordan Reyes');

        $this->assertNotNull($this->join($jordan)->joined_at, 'Same email, and no such Marketplace user here: same person.');
        $this->assertSame((string) $jordan->id, $this->moodleUsers[5000]['idnumber']);
        $this->assertSame(5000, $jordan->fresh()->moodle_user_id);
    }

    public function test_a_user_in_two_practices_keeps_their_account_while_one_is_still_on(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();
        // Jordan also works at practice 2002, which has its own subscription.
        $this->staff('Other Buyer', practiceId: '2002');
        $other = LmsPractice::create(['source' => 'talkehr', 'external_practice_id' => '2002', 'company_code' => 'TEHR-2002', 'name' => 'Practice 2002', 'moodle_company_id' => 301]);
        LmsMembership::create(['user_id' => $jordan->id, 'lms_practice_id' => $other->id, 'role' => LmsRole::Provider, 'joined_at' => now()]);

        app(TrialBillingService::class)->cancel($wayne->orders()->sole(), 'term_ended');

        $this->assertTrue(LmsPractice::find(LmsPractice::where('company_code', 'TEHR-1011163')->value('id'))->isSuspended());
        $this->assertFalse($other->fresh()->isSuspended());
        $this->assertFalse($this->isSuspendedInMoodle($jordan), 'Still learning at practice 2002.');
        $this->assertTrue($this->isSuspendedInMoodle($wayne));
    }

    // --- BR-12: the nightly check ---

    public function test_the_nightly_check_suspends_what_an_event_missed_and_changes_nothing_after(): void
    {
        [$wayne, $jordan] = $this->practiceWithTeam();
        // Cancelled without the usual event.
        $wayne->orders()->sole()->forceFill(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()])->saveQuietly();
        $this->assertFalse($this->isSuspendedInMoodle($jordan));

        $this->artisan('lms:check-access')->expectsOutputToContain('Practices checked: 1')->assertSuccessful();

        $this->assertTrue(LmsPractice::sole()->isSuspended());
        $this->assertTrue($this->isSuspendedInMoodle($jordan));

        $calls = Http::recorded()->count();
        app(LmsOffboarding::class)->nightlyCheck();
        $this->assertSame($calls, Http::recorded()->count(), 'Nothing to change the second time.');
    }

    public function test_the_nightly_check_also_covers_accounts_set_up_before_practices(): void
    {
        $legacy = User::factory()->create(['moodle_user_id' => $this->createMoodleUser(['idnumber' => '', 'username' => 'mp_x', 'email' => 'legacy@testing.com'])]);

        $this->assertSame(['practices' => 0, 'users' => 1, 'failed' => 0], app(LmsOffboarding::class)->nightlyCheck());
        $this->assertTrue($this->isSuspendedInMoodle($legacy), 'No LMS package: suspended.');
    }

    public function test_the_nightly_check_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('lms:check-access');
    }
}
