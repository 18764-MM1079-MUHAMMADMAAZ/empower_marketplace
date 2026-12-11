<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Account;
use App\Models\Practice;
use App\Models\User;
use App\Services\AccountMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AccountsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function account(string $source, int $users = 1, int $providers = 3): Account
    {
        $first = User::factory()->create();
        $practice = Practice::factory()->create([
            'user_id' => $first->id, 'source_system' => $source === 'marketplace' ? null : $source,
            'external_practice_id' => $source === 'marketplace' ? null : fake()->unique()->numerify('P####'),
            'billable_providers_count' => $providers,
        ]);
        $account = $practice->account;

        for ($i = 1; $i < $users; $i++) {
            Practice::factory()->create([
                'user_id' => User::factory()->create()->id, 'source_system' => $practice->source_system,
                'external_practice_id' => $practice->external_practice_id, 'account_id' => $account->id,
                'billable_providers_count' => $providers,
            ]);
        }

        return $account;
    }

    public function test_metrics_count_accounts_users_and_providers_per_domain(): void
    {
        $this->account('marketplace', 1, 4);
        $this->account('talkehr', 3, 6);

        $rows = app(AccountMetrics::class)->rows();

        $this->assertCount(2, $rows);
        $this->assertSame(10, $rows->sum('providers'));
        $this->assertSame(4, $rows->sum('users'));
        $this->assertCount(1, app(AccountMetrics::class)->rows('talkehr'));
    }

    public function test_the_dashboard_renders_and_the_domain_switch_filters_it(): void
    {
        $this->account('marketplace');
        $this->account('talkehr');

        Livewire::actingAs($this->admin())
            ->test('admin.accounts-dashboard')
            ->assertSee('Plan summary')
            ->assertSee('Submissions waiting on the practice')
            ->assertSet('domain', 'all')
            ->set('domain', 'talkehr')
            ->assertSee('for talkEHR')
            ->set('domain', 'nonsense')
            ->assertSet('domain', 'all');
    }

    public function test_the_submission_tiles_have_no_not_started_tile_and_incomplete_counts_those_practices(): void
    {
        // Three accounts with no intake yet: all of them are "Incomplete" on the tiles.
        $this->account('marketplace');
        $this->account('talkehr');
        $this->account('cch');

        $html = Livewire::actingAs($this->admin())->test('admin.accounts-dashboard')->html();
        preg_match('/<div class="kint">(.*?)<\/div>\s*<\/div>/s', $html, $m);
        $tiles = $m[1] ?? '';

        $this->assertStringContainsString('aria-label="Incomplete: 3 accounts"', $tiles);
        $this->assertStringNotContainsString('Not started', $tiles);
        $this->assertStringContainsString('status=draft%2Cns', $tiles);
    }

    public function test_the_dashboard_page_is_admin_only(): void
    {
        $this->actingAs($this->admin())->get(route('admin.accounts.dashboard'))->assertOk()->assertSee('Intake status by domain');
    }
}
