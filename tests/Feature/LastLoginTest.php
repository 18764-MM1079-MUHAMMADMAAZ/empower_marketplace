<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LastLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_signing_in_records_the_time_without_touching_updated_at(): void
    {
        $user = User::factory()->create(['updated_at' => now()->subDays(5)]);
        $this->assertNull($user->last_login_at);

        event(new Login('web', $user, false));

        $fresh = $user->fresh();
        $this->assertNotNull($fresh->last_login_at);
        $this->assertTrue($fresh->updated_at->lt(now()->subDays(4)));
    }

    public function test_a_password_login_through_the_site_is_recorded(): void
    {
        $user = User::factory()->create(['password' => 'Secret#Pass123']);

        Livewire::test('auth.login-form')->set('email', $user->email)->set('password', 'Secret#Pass123')->call('login');

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_the_users_drawer_and_account_page_show_it(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create(['name' => 'Dana Signin', 'is_practice_admin' => true, 'last_login_at' => now()->subDays(3)]);
        $practice = Practice::factory()->create(['user_id' => $user->id]);

        Livewire::actingAs($admin)->test('admin.users-directory')->call('open', $user->id)
            ->assertSee($user->last_login_at->format('M j, Y g:i A'));

        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $practice->account])
            ->assertSee('3 days ago');

        $never = User::factory()->create(['is_practice_admin' => false]);
        Practice::factory()->create(['user_id' => $never->id, 'account_id' => $practice->account_id]);
        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $practice->account])->assertSee('Never');
    }
}
