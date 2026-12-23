<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\WelcomeCredentialsMail;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class UsersDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    public function test_it_lists_users_with_their_account_and_filters(): void
    {
        $a = Practice::factory()->create(['name' => 'Riverbend Family Medicine', 'user_id' => User::factory()->create(['name' => 'Sophia Garcia', 'is_practice_admin' => true])->id]);
        Practice::factory()->create(['name' => 'Lakeshore Cardiology', 'user_id' => User::factory()->create(['name' => 'Henry Hughes'])->id]);

        Livewire::actingAs($this->admin())->test('admin.users-directory')
            ->assertSee('Sophia Garcia')->assertSee('Henry Hughes')->assertSee('Riverbend Family Medicine')
            ->set('search', 'sophia')->assertSee('Sophia Garcia')->assertDontSee('Henry Hughes')
            ->set('search', '')->set('accountId', (string) $a->account->id)->assertSee('Sophia Garcia')->assertDontSee('Henry Hughes')
            ->set('accountId', 'all')->set('role', 'client')->assertSee('Henry Hughes')->assertDontSee('Sophia Garcia')
            ->set('role', 'all')->set('login', 'inactive')->assertDontSee('Sophia Garcia');
    }

    public function test_it_searches_users_by_practice_code(): void
    {
        $a = Practice::factory()->create(['user_id' => User::factory()->create(['name' => 'Sophia Garcia', 'is_practice_admin' => true])->id]);
        Practice::factory()->create(['user_id' => User::factory()->create(['name' => 'Henry Hughes'])->id]);

        Livewire::actingAs($this->admin())->test('admin.users-directory')
            ->set('search', $a->account->displayPid())->assertSee('Sophia Garcia')->assertDontSee('Henry Hughes');
    }

    public function test_the_eye_icon_opens_a_read_only_client_view_of_the_user(): void
    {
        $user = User::factory()->create(['name' => 'Sophia Garcia', 'phone' => '555-0100', 'is_practice_admin' => true]);
        $p = Practice::factory()->create(['name' => 'Riverbend Family Medicine', 'user_id' => $user->id]);

        Livewire::actingAs($this->admin())->test('admin.users-directory')
            ->assertSee('Client view')->assertDontSee('as the client sees My Account')
            ->call('viewClient', $user->id)
            ->assertSee('as the client sees My Account')->assertSee('Personal details')->assertSee('Practice details')->assertDontSee('To update them')->assertSee('Riverbend Family Medicine')->assertSee($p->account->displayPid())
            ->call('closeClientView')->assertDontSee('as the client sees My Account');
    }

    public function test_bulk_role_login_and_delete(): void
    {
        $one = User::factory()->create(['is_practice_admin' => false]);
        $two = User::factory()->create(['is_practice_admin' => false]);
        Practice::factory()->create(['user_id' => $one->id]);
        Practice::factory()->create(['user_id' => $two->id]);

        $page = Livewire::actingAs($this->admin())->test('admin.users-directory')->set('sel', [(string) $one->id, (string) $two->id]);
        $page->call('bulkRole', 'admin');
        $this->assertTrue($one->fresh()->is_practice_admin && $two->fresh()->is_practice_admin);

        $page->set('sel', [(string) $one->id])->call('bulkActive', false);
        $this->assertFalse((bool) $one->fresh()->is_active);

        $page->call('deleteUser', $two->id);
        $this->assertNull(User::find($two->id));
    }

    public function test_the_users_route_uses_the_new_page_and_is_admin_only(): void
    {
        $this->actingAs($this->admin())->get(route('admin.users'))->assertOk()->assertSee('Practice Intake Status');
        $this->actingAs(User::factory()->create())->get(route('admin.users'))->assertRedirect();
    }

    public function test_it_exports(): void
    {
        Practice::factory()->create();

        Livewire::actingAs($this->admin())->test('admin.users-directory')->call('export')->assertFileDownloaded();
    }

    public function test_the_drawer_shows_the_user_and_changes_role_type_login_and_lms(): void
    {
        $user = User::factory()->create(['name' => 'Drawer Person', 'is_practice_admin' => false]);
        Practice::factory()->create(['user_id' => $user->id, 'name' => 'Drawer Clinic']);

        $page = Livewire::actingAs($this->admin())->test('admin.users-directory')
            ->call('open', $user->id)->assertSee('Personal details')->assertSee('Drawer Clinic')->assertSee('Marketplace access');

        $page->call('drawerRole', 'admin')->call('drawerType', 'dummy')->call('drawerActive')->call('drawerLms');
        $user->refresh();
        $this->assertTrue((bool) $user->is_practice_admin);
        $this->assertSame('dummy', $user->user_type);
        $this->assertFalse((bool) $user->is_active);
        $this->assertNotNull($user->lms_blocked_at);

        $page->call('closeDrawer')->assertSet('openId', null)->assertDontSee('Personal details');
    }

    public function test_the_drawer_will_not_turn_off_your_own_login(): void
    {
        $me = $this->admin();

        Livewire::actingAs($me)->test('admin.users-directory')->call('open', $me->id)->call('drawerActive');
        $this->assertTrue((bool) $me->fresh()->is_active);
    }

    public function test_a_long_list_is_shown_a_page_at_a_time(): void
    {
        User::factory()->count(130)->create(['is_practice_admin' => false])->each(fn ($u) => Practice::factory()->create(['user_id' => $u->id]));

        Livewire::actingAs($this->admin())->test('admin.users-directory')->set('group', 'none')
            ->assertSee('Showing 100 of 131 matching')->assertSee('Show 31 more')
            ->call('showMore')->assertSee('Showing 131 of 131 matching')->assertDontSee('more</button>')
            ->set('search', 'zzz-nobody')->assertSee('No users match');
    }

    public function test_the_new_user_dialog_adds_a_user_to_an_account_and_invites_them(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['is_practice_admin' => true]);
        $practice = Practice::factory()->create(['user_id' => $owner->id, 'name' => 'Harbor Clinic']);
        $account = $practice->account;

        $page = Livewire::actingAs($this->admin())->test('admin.users-directory')->call('openNew')
            ->assertSee('New user')
            ->set('nName', 'Nora Newhire')->set('nEmail', 'nora@example.test')
            ->set('nDomain', $account->source)->set('nAccount', (string) $account->id)->set('nRole', 'admin')->set('nType', 'dummy')
            ->call('saveNew')->assertHasNoErrors();

        $new = User::where('email', 'nora@example.test')->firstOrFail();
        $this->assertTrue($new->is_practice_admin);
        $this->assertSame('dummy', $new->user_type);
        $this->assertSame($account->id, Practice::where('user_id', $new->id)->value('account_id'));
        Mail::assertQueued(WelcomeCredentialsMail::class);

        $page->call('openNew')->set('nName', 'Dup')->set('nEmail', 'nora@example.test')->call('saveNew')->assertHasErrors(['nEmail', 'nAccount']);
    }
}
