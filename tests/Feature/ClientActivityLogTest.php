<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Practice;
use App\Models\User;
use App\Services\ClientActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Livewire\Livewire;
use Tests\TestCase;

/** My Account › Activity Log (v5): the five activity types, filters, pages, exports and the new events. */
class ClientActivityLogTest extends TestCase
{
    use RefreshDatabase;

    private function client(): array
    {
        $user = User::factory()->create(['name' => 'Wayne Best', 'email' => 'wayne@practice.com', 'password' => 'Secret-Pass-123!']);
        Practice::factory()->create(['user_id' => $user->id, 'name' => 'Testing Practice']);
        $order = Order::factory()->create(['user_id' => $user->id, 'payment_status' => PaymentStatus::Paid]);

        return [$user, $order];
    }

    /** @return array{0: User, 1: User, 2: User} a practice admin, a colleague at the same practice, and someone at another */
    private function twoPractices(): array
    {
        $mk = fn (string $name, string $practiceId, bool $admin) => tap(User::factory()->create(['name' => $name, 'is_practice_admin' => $admin]),
            fn (User $u) => Practice::factory()->create(['user_id' => $u->id, 'name' => "Practice {$practiceId}", 'source_system' => 'talkehr', 'external_practice_id' => $practiceId]));

        return [$mk('Alice Admin', '100', true), $mk('Colin Colleague', '100', false), $mk('Olivia Other', '200', true)];
    }

    public function test_a_practice_admin_sees_the_whole_practice_and_others_see_only_their_own(): void
    {
        [$admin, $colleague, $other] = $this->twoPractices();
        ActivityLog::record('auth.login', 'Alice signed in', user: $admin);
        ActivityLog::record('auth.login', 'Colin signed in', user: $colleague);
        ActivityLog::record('auth.login', 'Olivia signed in', user: $other);

        Livewire::actingAs($admin)->test('account.activity-log')
            ->assertSee('Alice signed in')->assertSee('Colin signed in')->assertDontSee('Olivia signed in')
            ->assertSee('As practice administrator, you see activity for everyone at Practice 100.');

        Livewire::actingAs($colleague)->test('account.activity-log')
            ->assertSee('Colin signed in')->assertDontSee('Alice signed in')->assertDontSee('Olivia signed in')
            ->assertSee('You see only your own activity.')->assertDontSee('As practice administrator');
    }

    public function test_the_exports_follow_the_same_visibility(): void
    {
        [$admin, $colleague, $other] = $this->twoPractices();
        ActivityLog::record('auth.login', 'Colin signed in', user: $colleague);
        ActivityLog::record('auth.login', 'Olivia signed in', user: $other);

        $csv = $this->actingAs($admin)->get(route('account.activity.export', ['format' => 'csv']))->getContent();
        $this->assertStringContainsString('Colin signed in', $csv);
        $this->assertStringNotContainsString('Olivia signed in', $csv);

        $csv = $this->actingAs($colleague)->get(route('account.activity.export', ['format' => 'csv']))->getContent();
        $this->assertStringContainsString('Colin signed in', $csv);
    }

    public function test_signing_out_and_downloading_the_hotline_poster_are_logged_under_the_right_types(): void
    {
        [$user] = $this->client();

        $this->actingAs($user)->get(route('account.hotline-poster'))->assertOk()->assertDownload('compliance-hotline-poster.pdf');
        $this->post(route('logout'));

        $poster = ActivityLog::where('event_type', 'document.hotline_poster_downloaded')->sole();
        $logout = ActivityLog::where('event_type', 'auth.logout')->sole();
        $this->assertSame([$user->id, $user->id], [$poster->user_id, $logout->user_id]);
        $this->assertSame(['documents', 'signin'], [ClientActivity::EVENTS[$poster->event_type], ClientActivity::EVENTS[$logout->event_type]]);

        Livewire::actingAs($user)->test('account.activity-log')->set('type', 'signin')->assertSee('Signed out')->assertSee('Wayne Best');
    }

    public function test_the_hotline_poster_download_is_tied_to_the_order_so_admins_see_it_too(): void
    {
        [$user, $order] = $this->client();
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($user)->get(route('account.hotline-poster'))->assertOk();

        $log = ActivityLog::where('event_type', 'document.hotline_poster_downloaded')->sole();
        $this->assertSame($order->id, $log->order_id);

        Livewire::actingAs($admin)->test('admin.activity-log-list')->assertSee('Downloaded the Compliance Hotline Poster');
        Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $user->practice->account])
            ->assertSee('Downloaded the Compliance Hotline Poster');
    }

    public function test_only_the_five_types_are_listed_with_who_did_them(): void
    {
        [$user, $order] = $this->client();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        ActivityLog::record('auth.login', 'Signed in with email & password', user: $user);
        ActivityLog::record('submission.approved', 'Compliance review approved', user: $admin, order: $order);
        ActivityLog::record('lms.provisioned', 'Empower LMS account created', user: $user);
        ActivityLog::record('order.test_created', 'Test order', user: $user);
        ActivityLog::record('auth.login', 'Someone else signed in', user: User::factory()->create());
        $this->actingAs($user);

        Livewire::test('account.activity-log')
            ->assertSee('Signed in with email & password')
            ->assertSee('Wayne Best')
            ->assertSee('Compliance review approved')
            ->assertSee('Empower compliance team')
            ->assertDontSee('Empower LMS account created')
            ->assertDontSee('Test order')
            ->assertDontSee('Someone else signed in')
            ->assertSee('Showing 1–2 of 2 activities · Times shown in '.now('America/New_York')->format('T'));
    }

    public function test_type_date_range_and_search_filter_the_list(): void
    {
        [$user] = $this->client();
        ActivityLog::record('auth.login', 'Signed in with email & password', user: $user);
        ActivityLog::record('document.downloaded', 'Downloaded HIPAA Security Manual', user: $user);
        // Entries can't be edited once written, so the old one is inserted with its date.
        ActivityLog::unguarded(fn () => ActivityLog::create([
            'user_id' => $user->id, 'event_type' => 'account.password_changed', 'description' => 'Changed password',
            'created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20),
        ]));
        $this->actingAs($user);

        Livewire::test('account.activity-log')
            ->assertDontSee('Changed password')
            ->set('range', '30')
            ->assertSee('Changed password')
            ->set('type', 'documents')
            ->assertSee('Downloaded HIPAA Security Manual')
            ->assertDontSee('Signed in with email')
            ->set('type', 'all')
            ->set('search', 'hipaa')
            ->assertSee('Downloaded HIPAA Security Manual')
            ->assertDontSee('Changed password')
            ->set('search', 'nothing like this')
            ->assertSee('No activity matches these filters.');
    }

    public function test_ten_entries_per_page(): void
    {
        [$user] = $this->client();
        foreach (range(1, 12) as $n) {
            ActivityLog::record('auth.login', "Sign-in number {$n}", user: $user);
        }
        $this->actingAs($user);

        Livewire::test('account.activity-log')
            ->assertSee('Showing 1–10 of 12')
            ->assertSee('Sign-in number 12')
            ->assertDontSee('Sign-in number 2<', false)
            ->call('goTo', 2)
            ->assertSee('Showing 11–12 of 12')
            ->assertSee('Sign-in number 1');
    }

    public function test_a_wrong_password_is_logged_as_a_failed_sign_in_without_revealing_the_account(): void
    {
        [$user] = $this->client();

        Livewire::test('auth.login-form')
            ->set('email', 'wayne@practice.com')
            ->set('password', 'wrong-password')
            ->call('login')
            ->assertHasErrors(['email']);

        Livewire::test('auth.login-form')
            ->set('email', 'nobody@practice.com')
            ->set('password', 'wrong-password')
            ->call('login')
            ->assertHasErrors(['email']);

        // The unknown email is logged too, but on no account: only the admin Activity Log lists it.
        $this->assertSame(2, ActivityLog::where('event_type', 'auth.login_failed')->count());
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'auth.login_failed', 'user_id' => $user->id]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'auth.login_failed', 'user_id' => null, 'description' => 'Sign-in attempt: unknown email ("nobody@practice.com")']);

        $this->actingAs($user);
        Livewire::test('account.activity-log')
            ->assertSee('Sign-in attempt: incorrect password')
            ->assertDontSee('nobody@practice.com')
            ->assertSee('Failed')
            ->assertSeeHtml('data-activity-row="security"');
    }

    public function test_every_kind_of_refused_sign_in_is_logged_for_the_client_and_the_admin(): void
    {
        [$user] = $this->client();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        config(['services.empower_sso_api.providers' => ['talkehr' => 'https://talkehr.test', 'carecloud' => 'https://cch.test']]);
        Http::fake(['*' => Http::response(['success' => false, 'message' => 'Invalid username or password.', 'data' => null], 401)]);

        // A partner (CareCloud) sign-in with the account's email, and a talkEHR username nobody here has.
        Livewire::test('auth.login-form')->call('selectSsoProvider', 'carecloud')
            ->set('ssoUsername', 'wayne@practice.com')->set('ssoPassword', 'nope')->call('loginViaSso')->assertHasErrors(['ssoPassword']);
        Livewire::test('auth.login-form')->call('selectSsoProvider', 'talkehr')
            ->set('ssoUsername', '1163testing')->set('ssoPassword', 'nope')->call('loginViaSso')->assertHasErrors(['ssoPassword']);

        // A suspended / deactivated account that has the right password.
        $user->forceFill(['is_active' => false])->save();
        Livewire::test('auth.login-form')->set('email', 'wayne@practice.com')->set('password', 'Secret-Pass-123!')->call('login')->assertHasErrors(['email']);
        $user->forceFill(['is_active' => true])->save();

        $this->assertSame('Sign-in attempt: incorrect CareCloud username or password', ActivityLog::where('user_id', $user->id)->orderBy('id')->first()->description);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'auth.login_failed', 'user_id' => null, 'description' => 'Sign-in attempt: incorrect talkEHR username or password ("1163testing")']);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'auth.login_failed', 'user_id' => $user->id, 'description' => 'Sign-in attempt: account is suspended, inactive or deactivated']);

        // The client sees theirs (Security, failed); the other attempt is not on their log. The admin sees all.
        Livewire::actingAs($user)->test('account.activity-log')->set('type', 'security')
            ->assertSee('incorrect CareCloud username or password')->assertSee('account is suspended')->assertDontSee('1163testing');
        Livewire::actingAs($admin)->test('admin.activity-log-list')
            ->assertSee('incorrect CareCloud username or password')->assertSee('1163testing')->assertSee('account is suspended');
    }

    public function test_a_wrong_two_step_code_and_the_lockout_are_logged(): void
    {
        [$user] = $this->client();
        app(EnableTwoFactorAuthentication::class)($user);
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();

        $form = Livewire::test('auth.login-form')->set('email', 'wayne@practice.com')->set('password', 'Secret-Pass-123!')->call('login');
        $form->set('twoFactorCode', '000000')->call('verifyTwoFactor');
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'auth.login_failed', 'user_id' => $user->id, 'description' => 'Sign-in attempt: incorrect two-step code']);

        for ($i = 0; $i < 6; $i++) {
            Livewire::test('auth.login-form')->set('email', 'wayne@practice.com')->set('password', 'wrong')->call('login');
        }

        $this->assertSame(1, ActivityLog::where('description', 'Sign-in attempt: locked after too many incorrect attempts')->count());
    }

    public function test_signing_in_is_logged_and_remembered_on_the_session(): void
    {
        [$user] = $this->client();

        Livewire::test('auth.login-form')
            ->set('email', 'wayne@practice.com')
            ->set('password', 'Secret-Pass-123!')
            ->call('login');

        $this->assertDatabaseHas('activity_logs', ['event_type' => 'auth.login', 'user_id' => $user->id, 'description' => 'Signed in with email & password']);
        $this->assertSame('password', session('sign_in_method'));
    }

    public function test_document_and_intake_answer_downloads_are_logged(): void
    {
        Storage::fake('local');
        [$user, $order] = $this->client();
        Storage::disk('local')->put('docs/manual.pdf', '%PDF');
        $document = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'pdf_storage_path' => 'docs/manual.pdf']);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id]);

        $this->actingAs($user)->get(route('documents.download', $document))->assertOk();
        $this->actingAs($user)->get(route('intake-submissions.answers', $submission))->assertOk();

        $this->assertDatabaseHas('activity_logs', ['event_type' => 'document.downloaded', 'user_id' => $user->id, 'description' => 'Downloaded '.$document->document_type->label()]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'intake_answers.downloaded', 'user_id' => $user->id]);
    }

    public function test_the_list_exports_as_csv_and_pdf_with_the_filters(): void
    {
        [$user] = $this->client();
        ActivityLog::record('auth.login', 'Signed in with email & password', user: $user);
        ActivityLog::record('document.downloaded', 'Downloaded HIPAA Security Manual', user: $user);

        $csv = $this->actingAs($user)->get(route('account.activity.export', ['format' => 'csv', 'type' => 'documents']));
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $body = $csv->getContent();
        $this->assertStringContainsString('"When ('.now('America/New_York')->format('T').')"', $body);
        $this->assertStringContainsString('Downloaded HIPAA Security Manual', $body);
        $this->assertStringNotContainsString('Signed in with email', $body);

        $pdf = $this->actingAs($user)->get(route('account.activity.export', ['format' => 'pdf']));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_the_export_has_a_result_column_only_when_something_failed(): void
    {
        [$user] = $this->client();
        ActivityLog::record('auth.login', 'Signed in with email & password', user: $user);

        $csv = $this->actingAs($user)->get(route('account.activity.export', ['format' => 'csv']))->getContent();
        $this->assertStringNotContainsString('Result', $csv);

        ActivityLog::record('auth.login_failed', 'Failed sign-in attempt', user: $user);

        $csv = $this->actingAs($user)->get(route('account.activity.export', ['format' => 'csv']))->getContent();
        $this->assertStringContainsString('Result', $csv);
        $this->assertStringContainsString('Failed', $csv);
    }

    public function test_an_admin_sets_the_user_type_and_the_client_sees_it_in_their_activity(): void
    {
        [$user] = $this->client();

        Livewire::actingAs(User::factory()->create(['role' => UserRole::Admin]))
            ->test('admin.user-form', ['user' => $user])
            ->assertSet('userType', 'actual')
            ->assertSeeHtml('data-user-type-select')
            ->set('userType', 'dummy')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('dummy', $user->fresh()->user_type);

        Livewire::actingAs($user)->test('account.activity-log')
            ->assertSee('User type changed to Dummy user by the Empower team')
            ->assertSeeHtml('data-activity-row="account"');
    }

    public function test_admins_cannot_use_the_client_export(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->get(route('account.activity.export', ['format' => 'csv']))->assertNotFound();
    }

    public function test_every_listed_event_has_one_of_the_five_types(): void
    {
        foreach (ClientActivity::EVENTS as $type) {
            $this->assertArrayHasKey($type, ClientActivity::TYPES);
        }
    }

    public function test_searching_for_the_compliance_team_finds_what_they_did(): void
    {
        [$user, $order] = $this->client();
        $admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Pat Reviewer']);
        ActivityLog::record('auth.login', 'Signed in with email & password', user: $user);
        ActivityLog::record('submission.approved', 'Compliance review approved', user: $admin, order: $order);
        ActivityLog::record('document.downloaded', 'Document rejected by reviewer', user: $admin, order: $order);
        $this->actingAs($user);

        foreach (['Empower Compliance Team', 'empower compliance team', '  Empower   Compliance  ', 'compliance', 'Empower'] as $term) {
            Livewire::test('account.activity-log')
                ->set('search', $term)
                ->assertSee('Compliance review approved')
                ->assertSee('Document rejected by reviewer')
                ->assertDontSee('Signed in with email & password');
        }

        Livewire::test('account.activity-log')
            ->set('search', 'Wayne')
            ->assertSee('Signed in with email & password')
            ->assertDontSee('Compliance review approved');
    }
}
