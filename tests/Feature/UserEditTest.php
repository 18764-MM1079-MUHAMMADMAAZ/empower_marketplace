<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LmsSignin;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserEditTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    public function test_it_saves_personal_details_role_and_login(): void
    {
        $user = User::factory()->create(['is_practice_admin' => false]);
        Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($this->admin())->test('admin.user-edit', ['user' => $user])
            ->set('first', 'Ada')->set('last', 'Lovelace')->set('middle', 'K')->set('title', 'Dr.')->set('npi', '1234567890')
            ->set('phone', '(604) 555-0131')->set('role', 'admin')->set('active', false)->call('save')->assertHasNoErrors();

        $user->refresh();
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertSame('K', $user->middle_name);
        $this->assertTrue((bool) $user->is_practice_admin);
        $this->assertFalse((bool) $user->is_active);
    }

    public function test_it_validates_npi_phone_email_and_password(): void
    {
        $other = User::factory()->create();
        $user = User::factory()->create();

        Livewire::actingAs($this->admin())->test('admin.user-edit', ['user' => $user])
            ->set('npi', '123')->set('phone', 'abc')->set('email', $other->email)->set('password', 'short')->call('save')
            ->assertHasErrors(['npi', 'phone', 'email', 'password']);
    }

    public function test_a_strong_password_is_saved_and_an_empty_one_keeps_the_old(): void
    {
        $user = User::factory()->create();
        $old = $user->password;
        $page = Livewire::actingAs($this->admin())->test('admin.user-edit', ['user' => $user]);

        $page->call('save')->assertHasNoErrors();
        $this->assertSame($old, $user->fresh()->password);

        $page->set('password', 'Str0ng!Passw0rd#')->call('save')->assertHasNoErrors();
        $this->assertNotSame($old, $user->fresh()->password);
    }

    public function test_you_cannot_turn_off_your_own_login(): void
    {
        $me = $this->admin();

        Livewire::actingAs($me)->test('admin.user-edit', ['user' => $me])->set('active', false)->call('save')->assertHasErrors('role');
        $this->assertTrue((bool) $me->fresh()->is_active);
    }

    public function test_the_lms_switch_blocks_access_and_the_log_lists_attempts(): void
    {
        $user = User::factory()->create();
        LmsSignin::record($user, LmsSignin::FROM_MARKETPLACE, true);

        $page = Livewire::actingAs($this->admin())->test('admin.user-edit', ['user' => $user])
            ->assertSee('Signed in')->set('lmsOn', false)->call('saveLms');

        $this->assertNotNull($user->fresh()->lms_blocked_at);
        $this->assertFalse($user->fresh()->hasLmsAccess());

        $page->set('lmsOn', true)->call('saveLms');
        $this->assertNull($user->fresh()->lms_blocked_at);
    }

    public function test_the_practice_profile_is_shared_with_the_account(): void
    {
        $owner = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $owner->id, 'name' => 'Old Name']);
        $colleague = Practice::factory()->create(['user_id' => User::factory()->create()->id, 'account_id' => $practice->account_id, 'name' => 'Old Name']);

        Livewire::actingAs($this->admin())->test('admin.user-edit', ['user' => $owner])
            ->set('practiceName', 'New Name')->set('address', '1 Main St')->call('savePractice')->assertHasNoErrors();

        $this->assertSame('New Name', $colleague->fresh()->name);
        $this->assertSame('New Name', $practice->account->fresh()->name);
    }

    public function test_delete_removes_the_user_but_not_yourself(): void
    {
        $me = $this->admin();
        $user = User::factory()->create();

        $page = Livewire::actingAs($me)->test('admin.user-edit', ['user' => $user])->call('delete');
        $this->assertNull(User::find($user->id));

        Livewire::actingAs($me)->test('admin.user-edit', ['user' => $me])->call('delete');
        $this->assertNotNull(User::find($me->id));
    }

    public function test_the_route_renders_for_admins(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin())->get(route('admin.users.edit', $user))->assertOk()->assertSee('LMS Sign-in Log');
    }
}
