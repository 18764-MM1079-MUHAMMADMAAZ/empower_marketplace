<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountsNavTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sidebar_has_an_accounts_and_users_dropdown_with_its_four_pages(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->get(route('admin.accounts.dashboard'))
            ->assertOk()
            ->assertSee('data-accounts-users-menu', false)
            ->assertSee('Accounts &amp; Users', false)
            ->assertSee(route('admin.accounts'), false)
            ->assertSee(route('admin.intake-reminders'), false)
            ->assertSee(route('admin.users'), false);

        $this->actingAs($admin)->get(route('admin.accounts'))->assertOk();
        $this->actingAs($admin)->get(route('admin.intake-reminders'))->assertOk();
    }

    public function test_clients_cannot_open_the_accounts_pages(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.accounts.dashboard'))->assertRedirect();
    }
}
