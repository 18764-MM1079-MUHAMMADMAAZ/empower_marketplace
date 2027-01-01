<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SpecialistCallStatus;
use App\Enums\UserRole;
use App\Exports\SpecialistCallsExport;
use App\Mail\ClientSpecialistCallMail;
use App\Mail\NewSpecialistCallRequestMail;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\Setting;
use App\Models\SpecialistCallRequest;
use App\Models\User;
use App\Services\SpecialistCallSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SpecialistCallAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function makeCall(array $attributes = []): SpecialistCallRequest
    {
        return SpecialistCallRequest::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'phone' => '+15551234567',
            'topic' => 'Pricing or billing',
        ], $attributes));
    }

    public function test_admin_sees_call_requests_and_clients_cannot(): void
    {
        $call = $this->makeCall();

        $this->withoutVite()->actingAs($this->admin())->get(route('admin.specialist-calls'))->assertOk();

        $this->actingAs(User::factory()->create())->get(route('admin.specialist-calls'))->assertRedirect();

        Livewire::actingAs($this->admin())
            ->test('admin.specialist-call-list')
            ->assertSee($call->user->email)
            ->assertSee('Pricing or billing');
    }

    public function test_new_requests_default_to_pending_and_admin_can_change_status(): void
    {
        $call = $this->makeCall();
        $this->assertSame(SpecialistCallStatus::Pending, $call->fresh()->status);

        Livewire::actingAs($this->admin())
            ->test('admin.specialist-call-list')
            ->call('setStatus', $call->id, 'scheduled')
            ->call('setStatus', $call->id, 'bogus');

        $this->assertSame(SpecialistCallStatus::Scheduled, $call->fresh()->status);
    }

    public function test_list_can_be_filtered_by_status(): void
    {
        $pending = $this->makeCall();
        $done = $this->makeCall(['status' => SpecialistCallStatus::Completed]);

        Livewire::actingAs($this->admin())
            ->test('admin.specialist-call-list')
            ->set('status', 'completed')
            ->assertSee($done->user->email)
            ->assertDontSee($pending->user->email);
    }

    public function test_admin_can_export_the_calls_to_excel(): void
    {
        $this->makeCall();

        Livewire::actingAs($this->admin())
            ->test('admin.specialist-call-list')
            ->call('export')
            ->assertFileDownloaded();
    }

    public function test_settings_default_until_an_admin_saves_them(): void
    {
        $this->assertTrue(SpecialistCallSettings::enabled());
        $this->assertSame(SpecialistCallSettings::DEFAULT_TOPICS, SpecialistCallSettings::topics());
    }

    public function test_admin_can_save_call_settings(): void
    {
        Livewire::actingAs($this->admin())
            ->test('admin.call-settings')
            ->set('topics', "Onboarding\nBilling")
            ->set('enabled', false)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['Onboarding', 'Billing'], SpecialistCallSettings::topics());
        $this->assertFalse(SpecialistCallSettings::enabled());
    }

    public function test_call_settings_validate_their_input(): void
    {
        Livewire::actingAs($this->admin())
            ->test('admin.call-settings')
            ->set('topics', '')
            ->call('save')
            ->assertHasErrors(['topics']);
    }

    public function test_wizard_refuses_bookings_when_switched_off(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        $component = Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]]);

        Setting::write('calls_enabled', '0');

        $component->call('openCallDialog')
            ->set('callPhone', '+15551234567')
            ->call('bookSpecialistCall');

        $this->assertDatabaseCount('specialist_call_requests', 0);
    }

    public function test_client_is_emailed_when_a_call_is_scheduled_or_cancelled_but_not_completed(): void
    {
        Mail::fake();
        $call = $this->makeCall();
        $component = Livewire::actingAs($this->admin())->test('admin.specialist-call-list');

        $component->call('setStatus', $call->id, 'scheduled');
        Mail::assertNothingOutgoing(); // deferred until after the response
        defer()->invoke();
        Mail::assertQueued(ClientSpecialistCallMail::class, fn ($m) => $m->event === 'scheduled' && $m->hasTo($call->user->email)
            && str_contains($m->render(), 'confirmed'));

        $component->call('setStatus', $call->id, 'cancelled');
        defer()->invoke();
        Mail::assertQueued(ClientSpecialistCallMail::class, fn ($m) => $m->event === 'cancelled');

        $component->call('setStatus', $call->id, 'completed');
        defer()->invoke();
        Mail::assertQueued(ClientSpecialistCallMail::class, 2);
    }

    public function test_client_gets_a_confirmation_email_when_booking_a_call(): void
    {
        Mail::fake();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('openCallDialog')
            ->set('callPhone', '+15551234567')
            ->set('callFirstName', 'Dana')
            ->set('callLastName', 'Reyes')
            ->set('callDate', SpecialistCallSettings::firstDate()->toDateString())
            ->set('callSlot', 'morning')
            ->call('bookSpecialistCall')
            ->assertHasNoErrors();

        Mail::assertQueued(ClientSpecialistCallMail::class, fn ($m) => $m->event === 'requested' && $m->hasTo($user->email));
    }

    public function test_the_status_badge_updates_in_the_same_response_as_the_change(): void
    {
        $call = $this->makeCall();
        $badge = fn (string $label) => '/<span[^>]*class="inline-flex rounded-full[^>]*>'.$label.'<\/span>/';

        $component = Livewire::actingAs($this->admin())->test('admin.specialist-call-list');
        $this->assertMatchesRegularExpression($badge('Pending'), $component->html());

        $component->call('setStatus', $call->id, 'scheduled');

        $this->assertMatchesRegularExpression($badge('Scheduled'), $component->html());
        $this->assertDoesNotMatchRegularExpression($badge('Pending'), $component->html());
    }

    public function test_each_row_has_an_updating_indicator_wired_to_the_status_change(): void
    {
        $this->makeCall();

        Livewire::actingAs($this->admin())
            ->test('admin.specialist-call-list')
            ->assertSeeHtml('x-data="{ busy: false }"')
            ->assertSeeHtml('x-show="busy"')
            ->assertSee('Updating');
    }

    /** The open booking form of a client, on Wednesday Dec 30, 2026 at 11 PM Eastern (Thursday in UTC). */
    private function bookingForm(): Testable
    {
        $this->travelTo(Carbon::parse('2026-12-30 23:00', 'America/New_York'));
        $user = User::factory()->create(['name' => 'Sunrise Family Medicine']);
        Practice::factory()->create(['user_id' => $user->id]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => (Package::firstWhere('slug', 'professional') ?? Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]))->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);

        return Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('openCallDialog');
    }

    private function filledBookingForm(): Testable
    {
        return $this->bookingForm()
            ->set('callFirstName', 'Dana')
            ->set('callLastName', 'Reyes')
            ->set('callPhone', '+1 (555) 123-4567')
            ->set('callDate', '2026-12-31')
            ->set('callSlot', 'morning');
    }

    public function test_the_form_asks_for_a_name_and_a_time_and_shows_the_direct_line(): void
    {
        $this->bookingForm()
            ->assertSee('Choose a date and time, and')
            ->assertDontSee('at the time you choose')
            ->assertSee('8:00–10:30 AM ET')
            ->assertSee('12:30–4:30 PM ET')
            ->assertSee('Add a second preferred time (optional)')
            ->assertSee('(XXX) XXX-XXXX')
            ->assertSee('leave a voicemail')
            ->call('bookSpecialistCall')
            ->assertHasErrors(['callFirstName', 'callLastName', 'callPhone', 'callDate'])
            ->assertSee('First name is required.')
            ->assertSee('Phone number is required.')
            ->assertSee('Choose a date and a time slot.');

        $this->assertDatabaseCount('specialist_call_requests', 0);
    }

    public function test_a_call_can_be_booked_with_one_time_or_two(): void
    {
        Mail::fake();

        $this->filledBookingForm()->call('bookSpecialistCall')
            ->assertHasNoErrors()
            ->assertSee('Thursday, December 31, 8:00–10:30 AM ET')
            ->assertDontSee('Your second choice');

        $call = SpecialistCallRequest::firstOrFail();
        $this->assertSame(['Dana Reyes', '+15551234567', 'Thu, Dec 31, 2026, 8:00–10:30 AM ET', null],
            [$call->callerName(), $call->phone, $call->callTime(), $call->secondCallTime()]);

        $this->filledBookingForm()
            ->set('callSecondDate', '2027-01-04')
            ->set('callSecondSlot', 'afternoon')
            ->call('bookSpecialistCall')
            ->assertHasNoErrors()
            ->assertSee('Your second choice is Monday, January 4, 12:30–4:30 PM ET');

        $this->assertSame('Mon, Jan 4, 2027, 12:30–4:30 PM ET', SpecialistCallRequest::latest('id')->first()->secondCallTime());
    }

    #[TestWith(['2026-12-30', 'morning'])] // today in Eastern Time
    #[TestWith(['2026-12-29', 'morning'])] // past
    #[TestWith(['2027-01-02', 'morning'])] // Saturday
    #[TestWith(['2027-01-03', 'afternoon'])] // Sunday
    #[TestWith(['2027-12-31', 'morning'])] // too far ahead
    #[TestWith(['2026-12-31', 'evening'])]
    #[TestWith(['2026-12-31', ''])]
    #[TestWith(['', 'morning'])]
    #[TestWith(['tomorrow', 'morning'])]
    public function test_only_weekdays_after_today_and_the_two_slots_can_be_booked(string $date, string $slot): void
    {
        $this->filledBookingForm()->set('callDate', $date)->set('callSlot', $slot)
            ->call('bookSpecialistCall')
            ->assertHasErrors(['callDate'])
            ->assertHasNoErrors(['callPhone']);

        $this->assertDatabaseCount('specialist_call_requests', 0);
    }

    #[TestWith(['2027-01-02', 'morning'])]
    #[TestWith(['2027-01-04', ''])]
    #[TestWith(['2026-12-31', 'morning'])] // same as the first
    public function test_a_second_time_must_be_complete_valid_and_different(string $date, string $slot): void
    {
        $this->filledBookingForm()->set('callSecondDate', $date)->set('callSecondSlot', $slot)
            ->call('bookSpecialistCall')
            ->assertHasErrors(['callSecondDate']);

        $this->assertDatabaseCount('specialist_call_requests', 0);
    }

    public function test_a_wrong_name_or_phone_is_flagged_on_leaving_the_field(): void
    {
        $this->bookingForm()
            ->set('callFirstName', 'D4na')->assertHasErrors(['callFirstName'])
            ->set('callFirstName', 'Dana')->assertHasNoErrors()
            ->set('callPhone', '12')->assertHasErrors(['callPhone'])
            ->set('callPhone', '+1 555 123 4567')->assertHasNoErrors();
    }

    public function test_the_admin_sees_who_to_call_and_when(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $this->filledBookingForm()->set('callSecondDate', '2027-01-04')->set('callSecondSlot', 'afternoon')->call('bookSpecialistCall');
        $call = SpecialistCallRequest::firstOrFail();
        $old = $this->makeCall();

        Livewire::actingAs($admin)->test('admin.specialist-call-list')
            ->assertSee('Dana Reyes')
            ->assertSee('Account: Sunrise Family Medicine')
            ->assertSeeInOrder(['Thu, Dec 31, 2026', '8:00–10:30 AM ET', 'Second choice:', 'Mon, Jan 4, 2027, 12:30–4:30 PM ET'])
            // Requests from before the form asked.
            ->assertSee($old->user->name)
            ->assertSee('No time chosen');

        $note = $admin->notifications()->first()->data;
        $this->assertSame('Dana Reyes requested a specialist call: Thu, Dec 31, 2026, 8:00–10:30 AM ET.', $note['message']);

        foreach ([new NewSpecialistCallRequestMail($call), new ClientSpecialistCallMail($call, 'requested'), new ClientSpecialistCallMail($call, 'scheduled')] as $mail) {
            $mail->assertSeeInText('Thu, Dec 31, 2026, 8:00–10:30 AM ET');
            $mail->assertSeeInText('Mon, Jan 4, 2027, 12:30–4:30 PM ET');
        }

        (new ClientSpecialistCallMail($old, 'requested'))->assertDontSeeInText('Call time');
    }

    public function test_the_export_has_the_name_and_times(): void
    {
        Excel::fake();
        $this->makeCall(['first_name' => 'Dana', 'last_name' => 'Reyes', 'call_date' => '2026-12-31', 'call_slot' => 'morning']);

        Livewire::actingAs($this->admin())->test('admin.specialist-call-list')->call('export');

        Excel::assertDownloaded('specialist-calls-'.now()->format('Y-m-d').'.xlsx', function (SpecialistCallsExport $export) {
            $row = $export->collection()->first();

            return count($row) === count($export->headings()) && $row[0] === 'Dana Reyes' && $row[4] === 'Thu, Dec 31, 2026, 8:00–10:30 AM ET';
        });
    }

    public function test_an_admin_can_enter_the_direct_line_clients_see(): void
    {
        $settings = Livewire::actingAs($this->admin())->test('admin.call-settings');

        $settings->set('directLine', '123')->call('save')->assertHasErrors(['directLine']);
        $settings->set('directLine', '732 873 5133')->call('save')->assertHasNoErrors()->assertSet('directLine', '(732) 873-5133');

        $this->bookingForm()->assertSee('(732) 873-5133')->assertSeeHtml('href="tel:+17328735133"')->assertDontSee('XXX');

        Livewire::actingAs($this->admin())->test('admin.call-settings')->assertSet('directLine', '(732) 873-5133')
            ->set('directLine', '')->call('save')->assertHasNoErrors();
        $this->assertSame('(XXX) XXX-XXXX', SpecialistCallSettings::directLine());
    }
}
