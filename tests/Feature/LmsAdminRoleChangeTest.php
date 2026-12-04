<?php

namespace Tests\Feature;

use App\Enums\LmsAccess;
use App\Enums\LmsAccessRequestStatus;
use App\Enums\LmsRole;
use App\Enums\UserRole;
use App\Models\LmsAccessRequest;
use App\Models\LmsMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\FakesLms;
use Tests\TestCase;

/** An Empower admin changes someone's LMS role and access (Admin → Users → edit). */
class LmsAdminRoleChangeTest extends TestCase
{
    use FakesLms, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeLms();
        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Empower Admin']);
    }

    /** A user already set up on the LMS (Moodle user 5000, company 300) as a Provider. */
    private function learner(): LmsMembership
    {
        $user = User::factory()->create(['moodle_user_id' => 5000]);
        $membership = $this->membershipFor($user, LmsRole::Provider);
        $membership->update(['joined_at' => now()]);
        $membership->lmsPractice->update(['moodle_company_id' => 300, 'state' => 'TX']);

        return $membership->fresh();
    }

    public function test_the_user_edit_page_shows_their_lms_role_and_access(): void
    {
        $membership = $this->learner();

        $this->withoutVite()->actingAs($this->admin)->get(route('admin.users.edit', $membership->user))
            ->assertOk()
            ->assertSeeHtml('data-lms-roles')
            ->assertSee($membership->lmsPractice->name)
            ->assertSee('Practice admin');

        Livewire::actingAs($this->admin)->test('admin.user-form', ['user' => $membership->user])
            ->assertSet("lmsRoles.{$membership->id}", 'provider')
            ->assertSet("lmsAccess.{$membership->id}", '0');
    }

    public function test_making_someone_practice_admin_updates_the_lms_and_closes_their_request(): void
    {
        $membership = $this->learner();
        LmsAccessRequest::create(['lms_membership_id' => $membership->id, 'access' => LmsAccess::Admin, 'status' => LmsAccessRequestStatus::Pending]);
        config(['services.moodle.role_profile_field' => 'practicerole']);

        Livewire::actingAs($this->admin)->test('admin.user-form', ['user' => $membership->user])
            ->set("lmsRoles.{$membership->id}", 'admin')
            ->set("lmsAccess.{$membership->id}", (string) LmsRole::MANAGER_COMPANY)
            ->call('saveLmsRole', $membership->id)
            ->assertDispatched('toast', type: 'success');

        $membership->refresh();
        $this->assertSame(LmsRole::Admin, $membership->role);
        $this->assertTrue($membership->isPracticeAdmin());
        $this->assertSame(LmsAccessRequestStatus::Cancelled, $membership->accessRequests()->sole()->status);

        Http::assertSent(fn ($r) => $r['wsfunction'] === 'block_iomad_company_admin_assign_users' && $r['users'][0]['managertype'] === LmsRole::MANAGER_COMPANY && $r['users'][0]['userid'] === 5000);
        // Admin's role course (13) is added.
        Http::assertSent(fn ($r) => $r['wsfunction'] === 'enrol_manual_enrol_users' && $r['enrolments'][0]['courseid'] === 13);
        Http::assertSent(fn ($r) => $r['wsfunction'] === 'core_user_update_users' && ($r['users'][0]['customfields'][0]['value'] ?? null) === 'Admin');
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'lms.role_changed', 'user_id' => $membership->user_id]);
        $this->assertSame('Your LMS role was updated', $membership->user->notifications()->first()->data['title']);
    }

    public function test_when_the_lms_refuses_nothing_changes(): void
    {
        $membership = $this->learner();
        Http::swap(new Factory);
        Http::fake(fn () => Http::response(['users' => [['result' => false, 'message' => 'nope']]]));

        Livewire::actingAs($this->admin)->test('admin.user-form', ['user' => $membership->user])
            ->set("lmsAccess.{$membership->id}", (string) LmsRole::MANAGER_REPORTER)
            ->call('saveLmsRole', $membership->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertSame(LmsRole::MANAGER_USER, $membership->fresh()->manager_type);
    }

    public function test_someone_not_set_up_yet_gets_the_change_on_record_without_any_lms_call(): void
    {
        $user = User::factory()->create();
        $membership = $this->membershipFor($user, LmsRole::Provider);

        Livewire::actingAs($this->admin)->test('admin.user-form', ['user' => $user])
            ->set("lmsRoles.{$membership->id}", 'office_manager')
            ->set("lmsAccess.{$membership->id}", (string) LmsRole::MANAGER_REPORTER)
            ->call('saveLmsRole', $membership->id);

        $this->assertSame(LmsRole::OfficeManager, $membership->fresh()->role);
        $this->assertSame(LmsRole::MANAGER_REPORTER, $membership->fresh()->manager_type);
        Http::assertNothingSent();
    }

    public function test_an_invalid_access_level_is_refused(): void
    {
        $membership = $this->learner();

        Livewire::actingAs($this->admin)->test('admin.user-form', ['user' => $membership->user])
            ->set("lmsAccess.{$membership->id}", '9')
            ->call('saveLmsRole', $membership->id)
            ->assertHasErrors(["lmsRoles.{$membership->id}"]);

        Http::assertNothingSent();
    }

    public function test_the_users_list_shows_each_users_lms_role_and_access(): void
    {
        $membership = $this->learner();
        $membership->update(['role' => LmsRole::Admin, 'manager_type' => LmsRole::MANAGER_COMPANY]);

        $html = Livewire::actingAs($this->admin)->test('admin.user-list')->html();

        $this->assertStringContainsString('LMS role', $html);
        $cells = collect(explode('data-lms-role', $html))->skip(1)
            ->map(fn ($cell) => preg_replace('/\s+/', ' ', strip_tags('<x '.strstr($cell, '</td>', true))));
        $this->assertTrue($cells->contains(fn ($text) => str_contains($text, 'Admin') && str_contains($text, 'practice admin')), $cells->implode(' | '));
        $this->assertTrue($cells->contains(fn ($text) => trim($text) === '—'), 'Users without the LMS show a dash.');
    }

    public function test_the_practice_team_page_has_no_go_to_lms_button(): void
    {
        $membership = $this->learner();
        $membership->update(['role' => LmsRole::Admin, 'manager_type' => LmsRole::MANAGER_COMPANY]);

        Livewire::actingAs($membership->user)->test('lms.team')
            ->assertSee('on Empower LMS')
            ->assertDontSee('Go to LMS');
    }
}
