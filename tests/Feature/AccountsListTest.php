<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exports\AccountsExport;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class AccountsListTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function practice(string $name, ?string $source = null, int $providers = 2): Practice
    {
        return Practice::factory()->create([
            'user_id' => User::factory()->create()->id, 'name' => $name, 'source_system' => $source,
            'external_practice_id' => $source ? fake()->unique()->numerify('X####') : null,
            'billable_providers_count' => $providers, 'specialty' => 'Cardiology',
        ]);
    }

    public function test_it_lists_accounts_and_filters_by_search_and_domain(): void
    {
        $this->practice('Aspen Neurology');
        $this->practice('Blue Heron Clinic', 'talkehr');

        Livewire::actingAs($this->admin())->test('admin.accounts-list')
            ->assertSee('Aspen Neurology')->assertSee('Blue Heron Clinic')
            ->set('search', 'aspen')->assertSee('Aspen Neurology')->assertDontSee('Blue Heron Clinic')
            ->set('search', '')->set('domain', 'talkehr')->assertSee('Blue Heron Clinic')->assertDontSee('Aspen Neurology')
            ->set('domain', 'bogus');
    }

    public function test_status_filter_and_sorting(): void
    {
        $this->practice('Zeta Clinic', null, 9);
        $this->practice('Alpha Clinic', null, 1);

        Livewire::actingAs($this->admin())->test('admin.accounts-list')
            ->set('status', 'lock')->assertSee('No accounts match')
            ->set('status', 'draft')->assertSee('Zeta Clinic')
            ->set('status', 'ns')->assertSee('Zeta Clinic')
            ->set('status', '')
            ->call('sort', 'prov')->assertSeeInOrder(['Alpha Clinic', 'Zeta Clinic'])
            ->call('sort', 'prov')->assertSeeInOrder(['Zeta Clinic', 'Alpha Clinic']);
    }

    public function test_toggle_status_and_export_columns(): void
    {
        $this->practice('Aspen Neurology');
        Excel::fake();

        Livewire::actingAs($this->admin())->test('admin.accounts-list')
            ->call('toggleStatus', 'draft')->assertSet('status', 'draft')
            ->call('toggleStatus', 'draft')->assertSet('status', '')
            ->call('export');

        Excel::assertDownloaded('accounts-'.now()->format('Y-m-d').'.xlsx', function (AccountsExport $export) {
            return $export->collection()->count() === 1
                && count($export->headings()) === count($export->collection()->first());
        });
    }

    public function test_search_finds_an_account_by_city_or_specialty(): void
    {
        $this->practice('Aspen Neurology')->update(['address' => '12 Main St, Springfield, IL 62701', 'specialty' => 'Neurology']);
        $this->practice('Blue Heron Clinic')->update(['address' => '9 Lake Rd, Madison, WI 53703', 'specialty' => 'Pediatrics']);

        Livewire::actingAs($this->admin())->test('admin.accounts-list')
            ->set('search', 'springfield')->assertSee('Aspen Neurology')->assertDontSee('Blue Heron Clinic')
            ->set('search', 'pediatrics')->assertSee('Blue Heron Clinic')->assertDontSee('Aspen Neurology');
    }

    public function test_the_export_fills_in_the_practice_details(): void
    {
        $this->practice('Aspen Neurology')->update([
            'dba_name' => 'Aspen Brain Care', 'specialty' => 'Neurology', 'tax_id' => '12-3456789',
            'address' => '12 Main St, Springfield, IL 62701', 'main_email' => 'office@aspen.test',
        ]);
        Excel::fake();

        Livewire::actingAs($this->admin())->test('admin.accounts-list')->call('export');

        Excel::assertDownloaded('accounts-'.now()->format('Y-m-d').'.xlsx', function (AccountsExport $export) {
            $row = array_combine($export->headings(), $export->collection()->first());

            return $row['DBA'] === 'Aspen Brain Care' && $row['Specialty'] === 'Neurology'
                && $row['Tax ID (EIN)'] === '12-3456789' && $row['Main email'] === 'office@aspen.test'
                && $row['Primary address'] === '12 Main St, Springfield, IL 62701';
        });
    }
}
