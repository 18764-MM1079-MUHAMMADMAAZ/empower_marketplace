<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\IntakeEmail;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AccountDetailTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    public function test_the_page_shows_the_account_with_its_people_plan_and_log(): void
    {
        $owner = User::factory()->create(['name' => 'Sophia Garcia', 'is_practice_admin' => true]);
        $practice = Practice::factory()->create(['user_id' => $owner->id, 'name' => 'Riverbend Family Medicine', 'billable_providers_count' => 6, 'npi_number' => '1641660604']);
        $account = $practice->account;
        $package = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance', 'monthly_price' => 49, 'annual_price' => 490]);
        Order::factory()->create(['user_id' => $owner->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid, 'billing_cycle' => 'monthly']);
        IntakeEmail::create(['user_id' => $owner->id, 'account_id' => $account->id, 'kind' => 'Invitation', 'sent_at' => now()->subDays(5)]);
        ActivityLog::record('account.suspended', 'Suspended', user: $this->admin(), subject: $account, metadata: ['reason' => 'Payment failed']);

        Livewire::actingAs($this->admin())->test('admin.account-detail', ['account' => $account])
            ->assertSee('Riverbend Family Medicine')->assertSee('Sophia Garcia')->assertSee('1641660604')
            ->assertSee('Essential')->assertSee('$294')->assertSee('Invitation')->assertSee('Payment failed')
            ->set('actf', 'email')->assertSee('Invitation')->assertDontSee('Payment failed');
    }

    public function test_a_suspended_account_shows_the_banner(): void
    {
        $account = Practice::factory()->create()->account;
        $account->update(['status' => AccountStatus::Suspended, 'status_reason' => 'Payment failed']);

        Livewire::actingAs($this->admin())->test('admin.account-detail', ['account' => $account])
            ->assertSee('This account is suspended: Payment failed');
    }

    public function test_the_route_is_admin_only(): void
    {
        $account = Practice::factory()->create()->account;

        $this->actingAs($this->admin())->get(route('admin.accounts.show', $account))->assertOk();
        $this->actingAs(User::factory()->create())->get(route('admin.accounts.show', $account))->assertRedirect();
    }
}
