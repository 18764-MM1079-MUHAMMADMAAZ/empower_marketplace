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

    public function test_a_carecloud_account_shows_its_practice_code_as_the_practice_id_and_batch_as_the_plan(): void
    {
        $owner = User::factory()->create(['is_practice_admin' => true]);
        $practice = Practice::factory()->create([
            'user_id' => $owner->id, 'source_system' => 'cch', 'external_practice_id' => 'ac6e00ee-5a80-49bf-8c67-f3f2218e6437',
            'practice_type' => null, 'partner_plan' => 'Batch', 'be_id' => 4080, 'be_parent_id' => 7, 'be_is_child' => false, 'be_has_child' => true,
        ]);

        Livewire::actingAs($this->admin())->test('admin.account-detail', ['account' => $practice->account])
            ->assertSee('CareCloud practice ID')
            ->assertSee('4080')
            ->assertDontSee('Practice code (BE ID)')
            ->assertSee('Parent entity ID')
            ->assertSee('Batch (CCH plan)');
    }

    public function test_each_user_row_opens_that_users_settings_and_its_controls_do_not(): void
    {
        $owner = User::factory()->create(['name' => 'Adrian Hart', 'is_practice_admin' => true]);
        $practice = Practice::factory()->create(['user_id' => $owner->id]);

        Livewire::actingAs($this->admin())->test('admin.account-detail', ['account' => $practice->account])
            ->assertSeeHtml('data-href="'.route('admin.users.edit', $owner).'"')
            ->assertSeeHtml('<td data-row-stop><select')
            ->assertSeeHtml('<td data-row-stop><button type="button" role="switch"');
    }

    public function test_a_practice_with_other_locations_saved_as_a_list_shows_them_without_error(): void
    {
        $practice = Practice::factory()->create(['practice_locations' => ['12 Main St, Austin TX', '9 Elm Rd, Dallas TX']]);
        $account = $practice->account;

        Livewire::actingAs($this->admin())->test('admin.account-detail', ['account' => $account])
            ->assertOk()->assertSee('12 Main St, Austin TX; 9 Elm Rd, Dallas TX');

        // The edit form shows one location per line, and saving it back keeps the list shape.
        Livewire::actingAs($this->admin())->test('admin.account-form')
            ->call('edit', $account->id)
            ->assertSet('locs', "12 Main St, Austin TX\n9 Elm Rd, Dallas TX");

        $this->assertSame(['a', 'b'], Practice::parseLocations("a\r\n\n  b  "));
        $this->assertNull(Practice::parseLocations("  \n"));
        // A value saved as plain text by an older save is still read.
        $practice->forceFill(['practice_locations' => "One\nTwo"])->save();
        $this->assertSame(['One', 'Two'], $practice->fresh()->locationsList());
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
