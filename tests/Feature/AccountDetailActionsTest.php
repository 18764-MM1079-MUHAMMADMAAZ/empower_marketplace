<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Mail\WelcomeCredentialsMail;
use App\Models\ActivityLog;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class AccountDetailActionsTest extends TestCase
{
    use RefreshDatabase;

    private function page(?Practice $practice = null)
    {
        $practice ??= Practice::factory()->create();
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        return [Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $practice->account]), $practice->account, $admin];
    }

    public function test_an_account_can_be_suspended_and_reactivated_with_a_reason(): void
    {
        [$page, $account] = $this->page();

        $page->call('openStatus', 'suspended')->set('reason', '')->call('saveStatus')->assertHasErrors('reason');
        $page->set('reason', 'Payment failed')->call('saveStatus')->assertHasNoErrors()->assertSet('modal', '');
        $this->assertSame(AccountStatus::Suspended, $account->fresh()->status);
        $this->assertTrue(ActivityLog::where('event_type', 'account.suspended')->exists());

        $page->call('openStatus', 'active')->set('reason', 'Payment received')->call('saveStatus');
        $this->assertSame(AccountStatus::Active, $account->fresh()->status);
    }

    public function test_other_needs_a_note(): void
    {
        [$page] = $this->page();

        $page->call('openStatus', 'inactive')->set('reason', 'Other')->call('saveStatus')->assertHasErrors('note');
    }

    public function test_a_user_can_be_added_to_the_account_and_is_emailed(): void
    {
        Mail::fake();
        [$page, $account] = $this->page();

        $page->call('openAddUser')->set('uName', '')->call('saveUser')->assertHasErrors();
        $page->set('uName', 'New Person')->set('uEmail', 'new.person@example.test')->set('uRole', 'admin')->call('saveUser')->assertHasNoErrors();

        $user = User::where('email', 'new.person@example.test')->firstOrFail();
        $this->assertTrue((bool) $user->is_practice_admin);
        $this->assertSame($account->id, Practice::where('user_id', $user->id)->value('account_id'));
        Mail::assertQueued(WelcomeCredentialsMail::class);
        $this->assertTrue(ActivityLog::where('event_type', 'account.user_added')->exists());
    }

    public function test_role_and_login_can_be_changed_from_the_users_table(): void
    {
        $owner = User::factory()->create(['is_practice_admin' => false]);
        [$page] = $this->page(Practice::factory()->create(['user_id' => $owner->id]));

        $page->call('setRole', $owner->id, 'admin')->call('toggleActive', $owner->id);

        $owner->refresh();
        $this->assertTrue((bool) $owner->is_practice_admin);
        $this->assertFalse((bool) $owner->is_active);
    }

    public function test_the_compliance_team_saves_and_validates_emails(): void
    {
        [$page] = $this->page($practice = Practice::factory()->create());

        $page->set('ct.off.0.email', 'not-an-email')->call('saveTeam')->assertHasErrors('ct.off.0.email');
        $page->set('ct.off.0.email', 'officer@example.test')->set('ct.off.0.name', 'Pat Officer')->set('ct.it', 'Acme IT')
            ->call('addMember', 'committee')->set('ct.committee.0.name', 'Sam Lee')->set('ct.committee.0.title', 'Chair')->call('saveTeam')->assertHasNoErrors();

        $practice->refresh();
        $this->assertSame('Acme IT', $practice->it_vendor_name);
        $this->assertSame('Sam Lee', $practice->compliance_committee_members[0]['name']);
        $this->assertTrue(ActivityLog::where('event_type', 'account.compliance_team_updated')->exists());
    }

    public function test_the_schedule_can_be_customised_and_validated(): void
    {
        [$page, $account] = $this->page();

        $page->call('openSchedule')->set('sMode', 'custom')->set('sWin', '3')->call('saveSchedule')->assertHasErrors('sWin');
        $page->set('sWin', '60')->set('sE1', '7')->set('sE2', '30')->call('saveSchedule')->assertHasNoErrors();

        $this->assertSame([60, 7, 30], [$account->fresh()->reminder_window_days, $account->fresh()->reminder_every_days, $account->fresh()->reminder_after_every_days]);
    }
}
