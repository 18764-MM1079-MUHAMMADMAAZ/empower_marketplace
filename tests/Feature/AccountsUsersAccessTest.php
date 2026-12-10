<?php

namespace Tests\Feature;

use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Every Accounts & Users component refuses anyone who is not an Empower admin, even outside its page. */
class AccountsUsersAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_clients_cannot_mount_the_admin_components(): void
    {
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id]);

        foreach ([
            ['admin.accounts-dashboard', []], ['admin.accounts-list', []], ['admin.account-form', []], ['admin.intake-reminders', []],
            ['admin.users-directory', []], ['admin.account-detail', ['account' => $practice->account]], ['admin.user-edit', ['user' => $client]],
        ] as [$name, $params]) {
            Livewire::actingAs($client)->test($name, $params)->assertForbidden();
        }
    }

    public function test_the_pages_redirect_clients_and_guests(): void
    {
        $client = User::factory()->create();
        $account = Practice::factory()->create(['user_id' => $client->id])->account;

        foreach ([route('admin.accounts.dashboard'), route('admin.accounts'), route('admin.accounts.show', $account), route('admin.intake-reminders'), route('admin.users'), route('admin.users.edit', $client)] as $url) {
            $this->get($url)->assertRedirect();
            $this->actingAs($client)->get($url)->assertRedirect();
        }
    }
}
