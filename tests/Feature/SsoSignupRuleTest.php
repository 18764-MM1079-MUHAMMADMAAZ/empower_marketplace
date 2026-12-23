<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Practice;
use App\Models\User;
use App\Services\SsoSignupRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SsoSignupRuleTest extends TestCase
{
    use RefreshDatabase;

    public static function rules(): array
    {
        $cases = [];

        foreach (['Admin', 'Administrator', 'Provider', 'N.P/P.A', 'Office Manager', 'Other Staff'] as $role) {
            $cases["practice 100 {$role}, is_admin"] = ['talkehr', $role, true, '100', true];
        }

        return $cases + [
            'practice 100 allowed role, not admin' => ['talkehr', 'Provider', false, '100', false],
            'practice 100 unknown role' => ['talkehr', 'Biller', true, '100', false],
            'other practice Provider, admin' => ['talkehr', 'Provider', true, '5110642', true],
            'other practice Provider, not admin' => ['talkehr', 'Provider', false, '5110642', false],
            'other practice Office Manager, admin' => ['talkehr', 'Office Manager', true, '5110642', true],
            'other practice Other Staff, admin' => ['talkehr', 'Other Staff', true, '5110642', false],
            'is_admin missing' => ['talkehr', 'Admin', null, '5110642', false],
            'role matching ignores case' => ['talkehr', ' office manager ', true, '5110642', true],
            'cch Admin' => ['cch', 'Admin', null, 'x', false],
            'cch several roles' => ['cch', 'Provider, office manager', null, 'x', true],
            'cch Office Manager' => ['cch', 'Office Manager', false, 'x', true],
            'cch Provider' => ['cch', 'Provider', true, 'x', false],
            'cch Other Staff' => ['cch', 'Other Staff', true, 'x', false],
            'no role' => ['cch', null, true, 'x', false],
        ];
    }

    #[DataProvider('rules')]
    public function test_the_rule(string $source, ?string $role, ?bool $isAdmin, string $practiceId, bool $allowed): void
    {
        $this->assertSame($allowed, (new SsoSignupRule)->allows($source, $role, $isAdmin, $practiceId));
    }

    private function signIn(array $data): Testable
    {
        Http::fake([
            config('services.empower_sso_api.providers.talkehr').'/api/Auth/Login' => Http::response(['success' => true, 'data' => $data + [
                'external_user_id' => '900', 'email' => 'new.person@practice.com', 'first_name' => 'New', 'last_name' => 'Person',
                'practices' => [['id' => '5110642', 'name' => 'Test Practice', 'user_name' => 'NEW']],
                'selected_practice_id' => '5110642',
                'practice' => ['id' => '5110642', 'name' => 'Test Practice', 'admins' => []],
            ]]),
        ]);

        return Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', 'NEW')
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso');
    }

    public function test_a_talkehr_user_without_is_admin_is_blocked_logged_and_not_created(): void
    {
        $this->signIn(['role' => 'Provider'])
            ->assertSet('signupBlocked', true)
            ->assertSee('Administrator rights needed')
            ->assertSee('Only users with administrator rights for your practice can sign up')
            ->assertDontSee('is_admin');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'new.person@practice.com']);

        $log = ActivityLog::where('event_type', 'auth.signup_blocked')->sole();
        $this->assertSame('Provider', $log->metadata['role']);
        $this->assertNull($log->metadata['is_admin']);
        $this->assertSame('5110642', $log->metadata['practice_id']);
        $this->assertSame('talkehr', $log->metadata['source']);
    }

    public function test_an_admin_with_an_allowed_role_signs_up(): void
    {
        $this->signIn(['role' => 'Office Manager', 'is_admin' => true])->assertSet('signupBlocked', false);

        $this->assertAuthenticated();
        $this->assertTrue((bool) User::where('email', 'new.person@practice.com')->value('partner_is_admin'));
    }

    public function test_back_returns_from_the_blocked_screen(): void
    {
        $this->signIn(['role' => 'Other Staff', 'is_admin' => true])
            ->assertSet('signupBlocked', true)
            ->call('backFromSso')
            ->assertSet('signupBlocked', false)
            ->assertSet('ssoProvider', null);
    }

    public function test_a_blocked_user_is_pointed_to_the_administrator_who_already_signed_up(): void
    {
        $admin = User::factory()->create(['is_practice_admin' => true]);
        Practice::factory()->create(['user_id' => $admin->id, 'source_system' => 'talkehr', 'external_practice_id' => '5110642']);

        $this->signIn(['role' => 'Other Staff', 'is_admin' => false])
            ->assertSet('practiceAlreadySignedUp', true)
            ->assertSee('The administrator of your practice has already signed up')
            ->assertDontSee('Only users with administrator rights');
    }

    public function test_someone_who_already_has_an_account_is_not_held_to_the_rule(): void
    {
        User::factory()->create(['email' => 'new.person@practice.com', 'external_id' => '900']);

        $this->signIn(['role' => 'Other Staff', 'is_admin' => false])->assertSet('signupBlocked', false);

        $this->assertAuthenticated();
    }

    private function cchSignIn(array $providerRole, string $email = 'cch.person@practice.com'): Testable
    {
        config([
            'services.empower_sso_api.providers.carecloud' => 'https://cch.example.test/login',
            'services.empower_sso_api.cch_aes_key' => '6810369413101191',
        ]);
        Http::swap(new Factory);
        Http::fake([
            'https://cch.example.test/login' => Http::response(['success' => true, 'data' => [
                'external_user_id' => 'c-'.$email, 'email' => $email, 'first_name' => 'Cee', 'last_name' => 'Cee',
                'provider_role' => $providerRole, 'is_practice_admin' => false,
                'practices' => [['id' => 'P1', 'name' => 'CCH Practice']],
                'selected_practice_id' => 'P1',
                'practice' => ['id' => 'P1', 'name' => 'CCH Practice', 'admins' => []],
            ]]),
        ]);

        return Livewire::test('auth.login-form')
            ->call('selectSsoProvider', 'carecloud')
            ->set('ssoUsername', $email)
            ->set('ssoPassword', 'secret')
            ->call('loginViaSso');
    }

    public function test_a_carecloud_office_manager_signs_up_first_and_the_next_user_of_the_practice_is_pointed_to_them(): void
    {
        $this->cchSignIn(['CASE MANAGER', 'OFFICE MANAGER'])->assertSet('signupBlocked', false);
        $this->assertAuthenticated();
        // Only the qualifying role is kept.
        $this->assertSame('Office Manager', User::where('email', 'cch.person@practice.com')->value('partner_role'));
        // CareCloud has no admin flag: its Office Manager is treated as the practice administrator.
        $this->assertTrue((bool) User::where('email', 'cch.person@practice.com')->value('is_practice_admin'));
        auth()->logout();

        $this->cchSignIn(['Office Manager'], 'second@practice.com')
            ->assertSet('signupBlocked', true)
            ->assertSee('Your practice has already signed up');
        $this->assertDatabaseMissing('users', ['email' => 'second@practice.com']);
    }

    public function test_other_carecloud_roles_get_the_same_notice_whether_or_not_the_practice_has_signed_up(): void
    {
        $this->cchSignIn(['Provider'])
            ->assertSet('signupBlocked', true)
            ->assertSee('Your practice has already signed up')
            ->assertDontSee('Administrator rights needed');

        $this->cchSignIn([], 'none@practice.com')->assertSet('signupBlocked', true);
        $this->assertGuest();
    }
}
