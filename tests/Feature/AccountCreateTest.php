<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\WelcomeCredentialsMail;
use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class AccountCreateTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function fill($component, array $over = [])
    {
        foreach ([
            'domain' => 'talkehr', 'pid' => '1099001', 'name' => 'Cedar Family Care', 'prov' => '4', 'npi' => '1234567890',
            'ein' => '123456789', 'adminName' => 'Jordan Reed', 'adminEmail' => 'jordan@cedar.example',
        ] as $k => $v) {
            $component->set($k, $over[$k] ?? $v);
        }

        return $component;
    }

    public function test_it_creates_a_partner_account_with_its_first_admin_and_sends_the_invitation(): void
    {
        Mail::fake();

        $c = Livewire::actingAs($this->admin())->test('admin.account-form')->call('show', 'talkehr');
        $this->fill($c)->call('save')->assertHasNoErrors();

        $account = Account::where('pid', '1099001')->firstOrFail();
        $this->assertSame('talkehr', $account->source);
        $this->assertSame('Cedar Family Care', $account->name);
        $admin = $account->users()->first();
        $this->assertTrue($admin->is_practice_admin);
        $this->assertTrue($admin->must_change_password);
        $this->assertSame('12-3456789', $account->practices->first()->tax_id);
        $this->assertSame(4, $account->practices->first()->billable_providers_count);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'account.created']);
        Mail::assertQueued(WelcomeCredentialsMail::class, fn ($m) => $m->hasTo('jordan@cedar.example'));
    }

    public function test_marketplace_accounts_are_numbered_automatically(): void
    {
        Mail::fake();

        $c = Livewire::actingAs($this->admin())->test('admin.account-form')->call('show', 'marketplace');
        $c->assertSet('pid', '3030001');
        $this->fill($c, ['domain' => 'marketplace', 'pid' => '3030001'])->call('save')->assertHasNoErrors();

        $this->assertSame('marketplace', Account::first()->source);
        $this->assertSame('3030001', Account::first()->pid);
    }

    public function test_validation_rules(): void
    {
        User::factory()->create(['email' => 'taken@x.example']);
        $this->fill(Livewire::actingAs($this->admin())->test('admin.account-form')->call('show'), [
            'domain' => '', 'pid' => '12', 'name' => '', 'prov' => '1000', 'npi' => '123', 'ein' => 'abc', 'adminEmail' => 'taken@x.example',
        ])->call('save')->assertHasErrors(['domain', 'pid', 'name', 'prov', 'npi', 'ein', 'adminEmail']);
    }

    public function test_the_practice_id_must_be_unique(): void
    {
        Mail::fake();
        $a = Livewire::actingAs($this->admin())->test('admin.account-form');
        $this->fill($a)->call('save')->assertHasNoErrors();

        $this->fill(Livewire::actingAs($this->admin())->test('admin.account-form'), ['adminEmail' => 'other@cedar.example'])
            ->call('save')->assertHasErrors(['pid']);
    }
}
