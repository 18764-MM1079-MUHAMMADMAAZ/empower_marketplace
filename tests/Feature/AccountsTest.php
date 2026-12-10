<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Models\Account;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Accounts & Users admin: practices are grouped into accounts (one practice and all its users). */
class AccountsTest extends TestCase
{
    use RefreshDatabase;

    private function package(): Package
    {
        return Package::where('slug', 'essential')->first() ?? Package::factory()->create(['slug' => 'essential']);
    }

    private function practiceFor(User $user, array $attributes = []): Practice
    {
        return Practice::factory()->create(['user_id' => $user->id, ...$attributes]);
    }

    public function test_a_marketplace_practice_is_its_own_account_with_a_303_practice_id(): void
    {
        $first = $this->practiceFor(User::factory()->create(), ['name' => 'Aspen Neurology']);
        $second = $this->practiceFor(User::factory()->create());

        $this->assertSame('marketplace', $first->account->source);
        $this->assertSame('3030001', $first->account->pid);
        $this->assertSame('3030002', $second->account->pid);
        $this->assertSame('Aspen Neurology', $first->account->name);
        $this->assertSame(AccountStatus::Active, $first->account->status);
        $this->assertNotSame($first->account_id, $second->account_id);
    }

    public function test_colleagues_at_the_same_partner_practice_share_one_account(): void
    {
        $owner = User::factory()->create();
        $colleague = User::factory()->create();
        $a = $this->practiceFor($owner, ['source_system' => 'talkehr', 'external_practice_id' => '1011702', 'name' => 'Riverbend Family Medicine']);
        $b = $this->practiceFor($colleague, ['source_system' => 'talkehr', 'external_practice_id' => '1011702', 'name' => 'Riverbend Family Med']);

        $this->assertSame($a->account_id, $b->account_id);
        $account = $a->account->fresh();
        $this->assertSame('1011702', $account->pid);
        $this->assertSame('talkEHR', $account->domainLabel());
        // The oldest practice row names the account; a colleague's later sign-in doesn't rename it.
        $this->assertSame('Riverbend Family Medicine', $account->name);
        $this->assertEqualsCanonicalizing([$owner->id, $colleague->id], $account->users()->pluck('users.id')->all());
        $this->assertTrue($owner->account->is($account));
    }

    public function test_a_person_added_to_a_marketplace_account_stays_in_it(): void
    {
        $owner = $this->practiceFor(User::factory()->create(), ['name' => 'Aspen Neurology']);
        $colleague = $this->practiceFor(User::factory()->create(), ['account_id' => $owner->account_id, 'name' => 'Aspen Neurology Clinic']);

        $this->assertSame($owner->account_id, $colleague->fresh()->account_id);
        $this->assertSame(1, Account::count());
        $this->assertCount(2, $owner->account->users);
        $this->assertSame('Aspen Neurology', $owner->account->fresh()->name);
    }

    public function test_the_same_number_at_two_partners_is_two_accounts(): void
    {
        $this->practiceFor(User::factory()->create(), ['source_system' => 'talkehr', 'external_practice_id' => '5551234']);
        $cch = $this->practiceFor(User::factory()->create(), ['source_system' => 'cch', 'external_practice_id' => '5551234']);

        $this->assertSame(2, Account::count());
        $this->assertSame('cch-5551234', $cch->account->pid);
    }

    public function test_a_practice_that_later_gets_a_partner_id_moves_to_that_account(): void
    {
        $practice = $this->practiceFor(User::factory()->create());
        $marketplaceAccount = $practice->account_id;

        $practice->update(['source_system' => 'cch', 'external_practice_id' => '2027016']);

        $this->assertNotSame($marketplaceAccount, $practice->fresh()->account_id);
        $this->assertSame('2027016', $practice->fresh()->account->pid);
    }

    public function test_a_marketplace_accounts_name_follows_its_practice(): void
    {
        $practice = $this->practiceFor(User::factory()->create(), ['name' => '']);
        $this->assertSame('Practice '.$practice->account->pid, $practice->account->displayName());

        $practice->update(['name' => 'Cypress Point Podiatry']);

        $this->assertSame('Cypress Point Podiatry', $practice->account->fresh()->name);
    }

    public function test_orders_belong_to_the_account_of_their_practice(): void
    {
        $owner = User::factory()->create();
        $colleague = User::factory()->create();
        $other = User::factory()->create();
        $account = $this->practiceFor($owner, ['source_system' => 'talkehr', 'external_practice_id' => '1011702'])->account;
        $this->practiceFor($colleague, ['source_system' => 'talkehr', 'external_practice_id' => '1011702']);
        $this->practiceFor($other, ['source_system' => 'talkehr', 'external_practice_id' => '1019999']);

        $ownOrder = Order::factory()->create(['package_id' => $this->package()->id, 'user_id' => $owner->id, 'external_practice_id' => '1011702']);
        $unlabelled = Order::factory()->create(['package_id' => $this->package()->id, 'user_id' => $colleague->id, 'external_practice_id' => null]);
        // Placed by the owner, but for another partner practice: not this account's.
        Order::factory()->create(['package_id' => $this->package()->id, 'user_id' => $owner->id, 'external_practice_id' => '1019999']);
        Order::factory()->create(['package_id' => $this->package()->id, 'user_id' => $other->id, 'external_practice_id' => '1019999']);

        $this->assertEqualsCanonicalizing([$ownOrder->id, $unlabelled->id], $account->orders()->pluck('id')->all());
    }

    public function test_a_marketplace_account_owns_its_users_orders(): void
    {
        $user = User::factory()->create();
        $account = $this->practiceFor($user)->account;
        $order = Order::factory()->create(['package_id' => $this->package()->id, 'user_id' => $user->id]);
        Order::factory()->create(['package_id' => $this->package()->id, 'user_id' => User::factory()->create()->id]);

        $this->assertSame([$order->id], $account->orders()->pluck('id')->all());
    }

    public function test_backfill_files_existing_practices_and_is_safe_to_repeat(): void
    {
        $a = $this->practiceFor(User::factory()->create(), ['source_system' => 'talkehr', 'external_practice_id' => '1011702']);
        $b = $this->practiceFor(User::factory()->create(), ['source_system' => 'talkehr', 'external_practice_id' => '1011702']);
        $c = $this->practiceFor(User::factory()->create());
        // As they were before accounts existed.
        Practice::query()->update(['account_id' => null]);
        Account::query()->delete();

        $this->artisan('accounts:backfill', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Account::count());
        $this->assertNull($a->fresh()->account_id);

        $this->artisan('accounts:backfill')->assertSuccessful();
        $this->assertSame(2, Account::count());
        $this->assertSame($a->fresh()->account_id, $b->fresh()->account_id);
        $this->assertNotNull($c->fresh()->account_id);

        $this->artisan('accounts:backfill')->assertSuccessful();
        $this->assertSame(2, Account::count());
    }

    public function test_a_partner_practice_id_can_be_a_uuid(): void
    {
        $id = 'b38d0400-0463-43ea-8fd3-b72286375840';
        $p = $this->practiceFor(User::factory()->create(), ['source_system' => 'cch', 'external_practice_id' => $id, 'name' => 'Willoughby Hearing- MVO-McMinnville']);
        Practice::query()->update(['account_id' => null]);
        Account::query()->delete();

        $this->artisan('accounts:backfill')->assertSuccessful();

        $this->assertSame($id, $p->fresh()->account->pid);
    }
}
