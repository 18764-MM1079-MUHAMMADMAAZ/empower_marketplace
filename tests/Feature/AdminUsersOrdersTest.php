<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Lead;
use App\Models\Order;
use App\Models\OshaLocation;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\Practice;
use App\Models\User;
use App\Services\MtbcCardCipher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUsersOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    // ── Users ─────────────────────────────────────────────────────────────

    public function test_admin_users_and_orders_pages_render(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        Practice::factory()->create(['user_id' => $client->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id]);

        $this->withoutVite()->actingAs($admin);

        $this->get(route('admin.users'))->assertOk();
        $this->get(route('admin.users.create'))->assertOk();
        $this->get(route('admin.users.edit', $client))->assertOk();
        $this->get(route('admin.orders'))->assertOk();
        $this->get(route('admin.orders.edit', $order))->assertOk();
    }

    public function test_admin_user_form_password_has_generate_and_show_buttons(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();

        $this->withoutVite()->actingAs($admin);

        foreach ([route('admin.users.create'), route('admin.users.edit', $client)] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('data-generate-password', false)
                ->assertSee('aria-label="Show password"', false);
        }
    }

    public function test_admin_can_view_and_search_the_users_list(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        User::factory()->create(['name' => 'Findable Client']);
        User::factory()->create(['name' => 'Someone Else']);

        Livewire::actingAs($admin)
            ->test('admin.users-directory')
            ->set('search', 'Findable')
            ->assertSee('Findable Client')
            ->assertDontSee('Someone Else');
    }

    public function test_admin_can_create_a_user(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.user-form')
            ->set('name', 'New Admin')
            ->set('email', 'new-admin@example.com')
            ->set('role', UserRole::Admin->value)
            ->set('password', 'Password-123!')
            ->call('save')
            ->assertRedirect(route('admin.users'));

        $this->assertDatabaseHas('users', ['email' => 'new-admin@example.com', 'role' => UserRole::Admin->value]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'user.created']);
    }

    public function test_admin_can_update_a_users_profile_and_password(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create(['name' => 'Old Name', 'password' => 'old-password']);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $user])
            ->set('name', 'New Name')
            ->set('password', 'Brand-New-Password-1!')
            ->call('save')
            ->assertRedirect(route('admin.users'));

        $user->refresh();
        $this->assertSame('New Name', $user->name);
        $this->assertTrue(Hash::check('Brand-New-Password-1!', $user->password));
    }

    public function test_admin_can_deactivate_a_user(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create(['is_active' => true]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $user])
            ->set('isActive', false)
            ->call('save')
            ->assertRedirect(route('admin.users'));

        $this->assertFalse($user->refresh()->is_active);
    }

    public function test_admin_cannot_change_their_own_role(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $admin])
            ->set('role', UserRole::Client->value)
            ->call('save')
            ->assertHasErrors('role');

        $this->assertSame(UserRole::Admin, $admin->refresh()->role);
    }

    public function test_admin_cannot_deactivate_their_own_account(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $admin])
            ->set('isActive', false)
            ->call('save');

        $this->assertTrue($admin->refresh()->is_active);
    }

    public function test_admin_cannot_delete_their_own_account(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $admin])
            ->call('delete')
            ->assertHasErrors('delete');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    /** A user who never paid and never submitted an intake: an abandoned checkout. */
    public function test_admin_can_delete_a_user_with_an_abandoned_checkout_and_their_files_are_removed(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();
        Storage::disk('local')->put('practice-logos/logo.png', 'fake-logo');
        $practice = Practice::factory()->create(['user_id' => $user->id, 'logo_path' => 'practice-logos/logo.png']);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'status' => OrderStatus::PendingPayment, 'payment_status' => PaymentStatus::Pending]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft]);
        Storage::disk('local')->put('intake/upload.pdf', 'fake-upload');
        $upload = IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'storage_path' => 'intake/upload.pdf']);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $user])
            ->call('delete')
            ->assertRedirect(route('admin.users'));

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('practices', ['id' => $practice->id]);
        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        $this->assertDatabaseMissing('intake_uploads', ['id' => $upload->id]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'user.deleted']);

        Storage::disk('local')->assertMissing('practice-logos/logo.png');
        Storage::disk('local')->assertMissing('intake/upload.pdf');
    }

    /** Deleting a user deletes their orders, intake and documents with them, so it is refused once those are evidence. */
    public function test_a_user_whose_orders_hold_compliance_records_cannot_be_deleted(): void
    {
        config(['intake.protect_compliance_records' => true]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $package = Package::factory()->create();

        $paid = User::factory()->create();
        Order::factory()->create(['user_id' => $paid->id, 'package_id' => $package->id]);

        $submitted = User::factory()->create();
        $unpaid = Order::factory()->create(['user_id' => $submitted->id, 'package_id' => $package->id, 'status' => OrderStatus::PendingPayment, 'payment_status' => PaymentStatus::Pending]);
        IntakeSubmission::factory()->create(['order_id' => $unpaid->id, 'status' => IntakeSubmissionStatus::UnderReview]);

        Livewire::actingAs($admin)->test('admin.user-form', ['user' => $paid])->call('delete')->assertHasErrors('delete')->assertNoRedirect();
        Livewire::actingAs($admin)->test('admin.users-directory')->call('deleteUser', $submitted->id);

        $this->assertNotNull($paid->fresh());
        $this->assertNotNull($submitted->fresh());
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'user.deleted']);
    }

    public function test_admin_can_delete_a_user_from_the_users_list(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();

        Livewire::actingAs($admin)
            ->test('admin.users-directory')
            ->call('deleteUser', $user->id);

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'user.deleted']);
    }

    public function test_admin_cannot_delete_their_own_account_from_the_users_list(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.users-directory')
            ->call('deleteUser', $admin->id)
            ->assertDispatched('toast');

        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_the_users_list_has_no_delete_button_for_the_current_admin(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Current Admin']);
        $otherUser = User::factory()->create();

        Livewire::actingAs($admin)
            ->test('admin.users-directory')
            ->assertDontSeeHtml('del = { id: '.$admin->id.',')
            ->assertSeeHtml('del = { id: '.$otherUser->id.',');
    }

    public function test_the_user_drawer_shows_end_trial_only_for_trialing_users(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $trialingUser = User::factory()->create();
        Order::factory()->trialing()->create(['user_id' => $trialingUser->id]);
        $otherUser = User::factory()->create();

        Livewire::actingAs($admin)->test('admin.users-directory')
            ->call('open', $trialingUser->id)->assertSee('End trial')
            ->call('open', $otherUser->id)->assertDontSee('End trial');
    }

    public function test_admin_ending_a_trial_charges_the_card_and_converts_it_to_paid(): void
    {
        Mail::fake();
        $cipher = new MtbcCardCipher;

        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/detokenize' => Http::response([
                'status' => true,
                'data' => ['value' => $cipher->encrypt('4111111111111111'), 'cvv' => $cipher->encrypt('123'), 'referenceNumber' => 'REF123'],
            ]),
            '*/api/payment/Create_Charge' => Http::response(['status' => true, 'message' => 'Payment Successful', 'data' => ['id' => 'TEST_END_TRIAL_TXN']]),
        ]);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create(['annual_price' => 999]);
        $order = Order::factory()->trialing()->create(['user_id' => $client->id, 'package_id' => $package->id, 'original_price' => 999]);

        Livewire::actingAs($admin)
            ->test('admin.users-directory')
            ->call('open', $client->id)
            ->call('endTrial', $order->id)
            ->assertDispatched('toast', message: 'Trial converted to paid.', type: 'success');

        $order->refresh();
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('TEST_END_TRIAL_TXN', $order->payment_reference);
    }

    public function test_admin_ending_a_trial_shows_the_decline_reason_on_a_failed_charge(): void
    {
        $cipher = new MtbcCardCipher;

        Http::fake([
            '*/api/auth/token' => Http::response(['status' => true, 'data' => ['accessToken' => 'fake-jwt-token']]),
            '*/api/payment/detokenize' => Http::response([
                'status' => true,
                'data' => ['value' => $cipher->encrypt('4111111111111111'), 'cvv' => $cipher->encrypt('123'), 'referenceNumber' => 'REF123'],
            ]),
            '*/api/payment/Create_Charge' => Http::response(['status' => false, 'message' => 'Card declined', 'data' => null], 400),
        ]);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $order = Order::factory()->trialing()->create(['user_id' => $client->id]);

        Livewire::actingAs($admin)
            ->test('admin.users-directory')
            ->call('open', $client->id)
            ->call('endTrial', $order->id)
            ->assertDispatched('toast', message: 'Card declined', type: 'error');

        $order->refresh();
        $this->assertSame(PaymentStatus::Trialing, $order->payment_status);
    }

    public function test_user_edit_page_shows_a_terms_accepted_badge_when_an_order_accepted_terms(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create();
        Order::factory()->create([
            'user_id' => $client->id,
            'package_id' => $package->id,
            'terms_accepted_at' => now(),
        ]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->assertSee('Terms & Conditions accepted');
    }

    public function test_user_edit_page_hides_the_terms_accepted_badge_when_no_order_accepted_terms(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->assertDontSee('Terms & Conditions accepted');
    }

    // ── Practice / OSHA locations ────────────────────────────────────────

    public function test_admin_can_edit_a_users_practice_profile(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id, 'name' => 'Old Practice Name']);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->set('practiceName', 'New Practice Name')
            ->set('practiceIsLocked', true)
            ->call('save')
            ->assertRedirect(route('admin.users'));

        $practice->refresh();
        $this->assertSame('New Practice Name', $practice->name);
        $this->assertTrue($practice->is_profile_locked);
        $this->assertNotNull($practice->locked_at);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'practice.updated']);
    }

    public function test_admin_can_clear_optional_practice_profile_fields(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->set('practiceAddress', '')
            ->set('practiceSpecialty', '')
            ->set('practiceBillableProvidersCount', null)
            ->call('save')
            ->assertHasNoErrors(['practiceAddress', 'practiceSpecialty', 'practiceBillableProvidersCount']);

        $practice->refresh();
        $this->assertNull($practice->address);
        $this->assertNull($practice->specialty);
        $this->assertSame(1, $practice->billable_providers_count);
    }

    public function test_admin_can_edit_the_practices_compliance_team_fields(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->set('practiceComplianceOfficerName', 'Dr. Jane Rivera')
            ->set('practiceComplianceOfficerPhone', '555-0100')
            ->set('practiceComplianceOfficerEmail', 'jane@example.com')
            ->set('practiceItVendorName', 'Acme IT')
            ->set('practiceUsesEhcpHotline', false)
            ->set('practiceComplianceHotlineNumber', '555-0199')
            ->set('practiceComplianceHotlineEmail', 'hotline@example.com')
            ->set('practiceHotlinePosterCount', 3)
            ->call('addCommitteeMember')
            ->set('practiceCommitteeMembers.0.name', 'T. Lee')
            ->set('practiceCommitteeMembers.0.title', 'Nurse Manager')
            ->call('save')
            ->assertRedirect(route('admin.users'));

        $practice->refresh();
        $this->assertSame('Dr. Jane Rivera', $practice->compliance_officer_name);
        $this->assertSame('555-0100', $practice->compliance_officer_phone);
        $this->assertSame('jane@example.com', $practice->compliance_officer_email);
        $this->assertSame('Acme IT', $practice->it_vendor_name);
        $this->assertSame('555-0199', $practice->compliance_hotline_number);
        $this->assertSame(3, $practice->hotline_poster_count);
        $this->assertSame([['name' => 'T. Lee', 'title' => 'Nurse Manager']], $practice->compliance_committee_members);
    }

    public function test_using_the_shared_hotline_clears_the_practices_own_hotline_details(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create([
            'user_id' => $client->id,
            'compliance_hotline_number' => '555-0199',
            'compliance_hotline_email' => 'hotline@example.com',
        ]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->set('practiceUsesEhcpHotline', true)
            ->call('save')
            ->assertRedirect(route('admin.users'));

        $practice->refresh();
        $this->assertTrue($practice->uses_ehcp_hotline);
        $this->assertNull($practice->compliance_hotline_number);
        $this->assertNull($practice->compliance_hotline_email);
    }

    public function test_users_page_shows_practice_intake_progress_and_links_to_the_submission(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        Practice::factory()->create(['user_id' => $client->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id]);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'basics',
        ]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->assertSee('Practice Intake')
            ->assertSee('Wizard screen: basics')
            ->assertSee(route('admin.submissions.show', $submission), false);
    }

    public function test_users_page_shows_incomplete_for_an_order_with_no_submission_yet(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        Practice::factory()->create(['user_id' => $client->id]);
        $package = Package::factory()->create();
        Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->assertSee('Incomplete (not opened yet)');
    }

    public function test_editing_a_practice_preserves_a_specialty_outside_the_preset_list(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id, 'specialty' => 'Neurosurgery']);

        $component = Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->assertSee('Neurosurgery');

        $component->set('practiceName', $practice->name)->call('save')->assertRedirect(route('admin.users'));

        $this->assertSame('Neurosurgery', $practice->refresh()->specialty);
    }

    public function test_admin_can_add_an_osha_location(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id]);

        $component = Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->call('addOshaLocation')
            ->set('oshaLocations.0.name', 'New Satellite Office')
            ->call('saveOshaLocation', 0);

        $component->assertHasNoErrors();
        $this->assertDatabaseHas('osha_locations', ['practice_id' => $practice->id, 'name' => 'New Satellite Office']);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'osha_location.created']);
    }

    public function test_admin_can_edit_an_osha_location(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id]);
        $location = OshaLocation::factory()->create(['practice_id' => $practice->id, 'name' => 'Old Location Name']);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->set('oshaLocations.0.name', 'Updated Location Name')
            ->call('saveOshaLocation', 0)
            ->assertHasNoErrors();

        $this->assertSame('Updated Location Name', $location->refresh()->name);
    }

    public function test_admin_can_delete_an_osha_location(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $client->id]);
        $location = OshaLocation::factory()->create(['practice_id' => $practice->id]);

        Livewire::actingAs($admin)
            ->test('admin.user-form', ['user' => $client])
            ->call('deleteOshaLocation', 0);

        $this->assertDatabaseMissing('osha_locations', ['id' => $location->id]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'osha_location.deleted']);
    }

    // ── Orders ────────────────────────────────────────────────────────────

    public function test_admin_can_view_and_filter_the_orders_list(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create(['name' => 'Filterable Client']);
        $package = Package::factory()->create();
        Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id, 'status' => OrderStatus::Cancelled]);

        Livewire::actingAs($admin)
            ->test('admin.order-list')
            ->assertSee('Filterable Client')
            ->set('status', OrderStatus::Paid->value)
            ->assertDontSee('Filterable Client');
    }

    public function test_admin_can_filter_the_orders_list_by_date_range(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $package = Package::factory()->create();

        $oldClient = User::factory()->create(['name' => 'Old Order Client']);
        Order::factory()->create(['user_id' => $oldClient->id, 'package_id' => $package->id, 'created_at' => now()->subMonth()]);

        $recentClient = User::factory()->create(['name' => 'Recent Order Client']);
        Order::factory()->create(['user_id' => $recentClient->id, 'package_id' => $package->id, 'created_at' => now()]);

        Livewire::actingAs($admin)
            ->test('admin.order-list')
            ->assertSee('Old Order Client')
            ->assertSee('Recent Order Client')
            ->set('dateFrom', now()->subWeek()->toDateString())
            ->assertDontSee('Old Order Client')
            ->assertSee('Recent Order Client')
            ->call('clearDateRange')
            ->assertSee('Old Order Client')
            ->assertSee('Recent Order Client');
    }

    public function test_admin_can_toggle_an_order_as_processed_for_finance(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id]);

        $component = Livewire::actingAs($admin)
            ->test('admin.order-list')
            ->assertSee('Mark processed')
            ->call('toggleFinanceProcessed', $order->id);

        $this->assertNotNull($order->fresh()->finance_processed_at);
        $component->assertSee('Processed');

        $component->call('toggleFinanceProcessed', $order->id);
        $this->assertNull($order->fresh()->finance_processed_at);
    }

    public function test_admin_can_update_an_orders_status_and_amount(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id]);

        Livewire::actingAs($admin)
            ->test('admin.order-form', ['order' => $order])
            ->set('status', OrderStatus::Cancelled->value)
            ->set('amountPaid', '0')
            ->set('notes', 'Refunded per client request.')
            ->call('save')
            ->assertRedirect(route('admin.orders'));

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame('Refunded per client request.', $order->notes);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'order.updated']);
    }

    public function test_admin_can_delete_an_unpaid_order_and_its_files_are_removed(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id, 'status' => OrderStatus::PendingPayment, 'payment_status' => PaymentStatus::Pending]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::Draft]);
        Storage::disk('local')->put('intake/upload.pdf', 'fake-upload');
        IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'storage_path' => 'intake/upload.pdf']);

        Livewire::actingAs($admin)
            ->test('admin.order-form', ['order' => $order])
            ->call('delete')
            ->assertRedirect(route('admin.orders'));

        $this->assertDatabaseMissing('orders', ['id' => $order->id]);
        Storage::disk('local')->assertMissing('intake/upload.pdf');
    }

    public function test_an_order_that_holds_compliance_records_cannot_be_deleted(): void
    {
        config(['intake.protect_compliance_records' => true]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id, 'status' => OrderStatus::PendingPayment, 'payment_status' => PaymentStatus::Pending]);
        Storage::disk('local')->put('compliance/doc.pdf', 'fake-doc');
        $document = GeneratedDocument::factory()->create(['order_id' => $order->id, 'pdf_storage_path' => 'compliance/doc.pdf']);

        Livewire::actingAs($admin)
            ->test('admin.order-form', ['order' => $order])
            ->call('delete')
            ->assertHasErrors('delete')
            ->assertNoRedirect();

        $this->assertDatabaseHas('orders', ['id' => $order->id]);
        $this->assertDatabaseHas('generated_documents', ['id' => $document->id]);
        Storage::disk('local')->assertExists('compliance/doc.pdf');
    }

    /** While testing (PROTECT_COMPLIANCE_RECORDS off) deleting a user removes everything they own. */
    public function test_deleting_a_user_removes_everything_when_protection_is_off(): void
    {
        $this->assertFalse(config('intake.protect_compliance_records'));
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => $package->id]);
        IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::UnderReview]);
        Storage::disk('local')->put('compliance/doc.pdf', 'fake-doc');
        GeneratedDocument::factory()->create(['order_id' => $order->id, 'pdf_storage_path' => 'compliance/doc.pdf']);

        Livewire::actingAs($admin)->test('admin.users-directory')->call('deleteUser', $client->id);

        $this->assertNull($client->fresh());
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('intake_submissions', 0);
        $this->assertDatabaseCount('generated_documents', 0);
        Storage::disk('local')->assertMissing('compliance/doc.pdf');

        $paid = Order::factory()->create(['user_id' => User::factory()->create()->id, 'package_id' => $package->id]);
        Livewire::actingAs($admin)->test('admin.order-form', ['order' => $paid])->call('delete');
        $this->assertDatabaseMissing('orders', ['id' => $paid->id]);
    }

    /** PROTECT_COMPLIANCE_RECORDS off: nothing of the user is left, not even the log entries that only blank the link. */
    public function test_deleting_a_user_also_removes_their_payment_logs_notifications_leads_and_account(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create(['email' => 'gone@practice.com']);
        $order = Order::factory()->create(['user_id' => $client->id]);
        $account = Account::factory()->create();
        Practice::factory()->create(['user_id' => $client->id, 'account_id' => $account->id]);
        ActivityLog::record('order.created', 'Ordered', user: $client, order: $order);
        ActivityLog::record('system.note', 'About the order', order: $order);
        PaymentLog::factory()->create(['user_id' => $client->id, 'order_id' => $order->id, 'package_id' => $order->package_id]);
        Lead::factory()->create(['email' => 'gone@practice.com']);
        DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'x', 'notifiable_type' => User::class, 'notifiable_id' => $client->id, 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $keep = ActivityLog::record('order.created', 'Someone else', user: User::factory()->create());

        Livewire::actingAs($admin)->test('admin.users-directory')->call('deleteUser', $client->id);

        $this->assertNull($client->fresh());
        // The Activity Log is append-only (a database rule), so its entries stay; they no longer point at the user.
        $this->assertDatabaseHas('activity_logs', ['description' => 'Ordered', 'user_id' => null]);
        $this->assertDatabaseHas('activity_logs', ['id' => $keep->id]);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'user.deleted']);
        $this->assertDatabaseCount('payment_logs', 0);
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('notifications', 0);
        $this->assertDatabaseMissing('accounts', ['id' => $account->id]);
    }

    public function test_the_warning_for_a_protected_user_says_why(): void
    {
        config(['intake.protect_compliance_records' => true]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $client = User::factory()->create();
        Order::factory()->create(['user_id' => $client->id]);

        Livewire::actingAs($admin)->test('admin.users-directory')
            ->call('deleteUser', $client->id)
            ->assertDispatched('notice-popup', title: "This user can't be deleted", message: "{$client->name} ({$client->email}) has orders and compliance records (a paid plan, a submitted intake or generated documents), so they can't be deleted. Deactivate the user instead.")
            ->assertNotDispatched('toast');

        $this->assertNotNull($client->fresh());
    }
}
