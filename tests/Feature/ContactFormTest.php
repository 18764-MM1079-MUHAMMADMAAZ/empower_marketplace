<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Mail\LeadConfirmationMail;
use App\Mail\NewLeadNotificationMail;
use App\Models\Lead;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class ContactFormTest extends TestCase
{
    use RefreshDatabase;

    private function fillValid($component)
    {
        return $component
            ->call('openWith', 'general')
            ->set('name', 'Jane Provider')
            ->set('email', 'jane@practice.com')
            ->set('practiceName', 'Provider Family Medicine')
            ->set('billableProviders', 3)
            ->set('message', 'Looking for compliance help for our practice.');
    }

    public function test_home_page_includes_the_contact_dialog_and_contact_buttons(): void
    {
        $this->withoutVite()
            ->get(route('home'))
            ->assertOk()
            ->assertSee('open-contact', false)
            ->assertSee('contact-dialog-title', false);
    }

    public function test_contact_page_redirects_to_the_home_page_popup(): void
    {
        $this->get(route('contact'))->assertRedirect(route('home', ['contact' => 'general']));
        $this->get(route('contact', ['package' => 'complete']))->assertRedirect(route('home', ['contact' => 'quote']));
        $this->get(route('contact', ['addon' => 'legal-review']))->assertRedirect(route('home', ['contact' => 'legal']));
        $this->get(route('contact', ['package' => 'advanced']))->assertRedirect(route('home', ['contact' => 'package']));
    }

    public function test_dialog_opens_from_the_query_string_with_the_requested_topic(): void
    {
        Livewire::withQueryParams(['contact' => 'quote'])
            ->test('contact-dialog')
            ->assertSet('open', true)
            ->assertSet('topic', 'quote')
            ->assertSee('Request a Complete tier quote');
    }

    public function test_dialog_stays_closed_without_the_query_string(): void
    {
        Livewire::test('contact-dialog')->assertSet('open', false);
    }

    public function test_required_fields_are_marked_in_the_dialog(): void
    {
        Livewire::test('contact-dialog')
            ->call('openWith', 'general')
            ->assertSee('<span class="text-red-600" aria-hidden="true">*</span> Full name', false)
            ->assertSee('<span class="text-red-600" aria-hidden="true">*</span> Work email', false)
            ->assertSee('<span class="text-red-600" aria-hidden="true">*</span> Practice name', false)
            ->assertSee('id="cd-name" type="text" autocomplete="name" required', false)
            ->assertSee('id="cd-email" type="email" autocomplete="email" required', false)
            ->assertSee('id="cd-practice" type="text" autocomplete="organization" required', false);
    }

    public function test_opening_with_an_unknown_topic_falls_back_to_general(): void
    {
        Livewire::test('contact-dialog')
            ->call('openWith', 'bogus')
            ->assertSet('topic', 'general');
    }

    public function test_authenticated_users_details_are_prefilled(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider', 'email' => 'jane@practice.com']);
        Practice::factory()->create(['user_id' => $user->id, 'name' => 'Provider Family Medicine']);

        Livewire::actingAs($user)
            ->test('contact-dialog')
            ->call('openWith', 'general')
            ->assertSet('name', 'Jane Provider')
            ->assertSet('email', 'jane@practice.com')
            ->assertSet('practiceName', 'Provider Family Medicine');
    }

    public function test_a_signed_in_clients_name_email_and_practice_are_locked_and_always_their_own(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider', 'email' => 'jane@practice.com']);
        Practice::factory()->create(['user_id' => $user->id, 'name' => 'Provider Family Medicine']);

        $dialog = Livewire::actingAs($user)->test('contact-dialog')->call('openWith', 'general');
        $html = $dialog->html();
        foreach (['cd-name', 'cd-email', 'cd-practice'] as $id) {
            $this->assertMatchesRegularExpression('/id="'.$id.'"[^>]*readonly/', $html);
        }
        $this->assertDoesNotMatchRegularExpression('/id="cd-providers"[^>]*readonly/', $html);

        // A tampered request can't change them: the account's own details are what is stored.
        $dialog->set('name', 'Someone Else')->set('email', 'other@example.com')->set('practiceName', 'Another Clinic')
            ->call('submit')->assertHasNoErrors();
        $this->assertDatabaseHas('leads', ['name' => 'Jane Provider', 'email' => 'jane@practice.com', 'practice_name' => 'Provider Family Medicine']);
    }

    public function test_billable_providers_is_prefilled_from_the_account_and_stays_editable(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 5]);

        Livewire::actingAs($user)
            ->test('contact-dialog')
            ->call('openWith', 'general')
            ->assertSet('billableProviders', 5)
            ->set('billableProviders', 7)
            ->assertSet('billableProviders', 7);
    }

    public function test_practice_name_rejects_special_characters_only_but_accepts_real_names(): void
    {
        foreach (['@#$%^&*', '!!!---', '@@##$$%%', '12344', '1234 5-6', '(555) 123'] as $bad) {
            Livewire::test('contact-dialog')->call('openWith', 'general')
                ->set('name', 'Jane Doe')->set('email', 'jane@example.com')->set('practiceName', $bad)
                ->call('submit')
                ->assertHasErrors(['practiceName'])
                ->assertSee('Please enter a valid practice name.');
        }

        foreach (['Smith & Sons Clinic', "St. Mary's Practice", 'ABC-Health', 'Clínica Niño 24', 'St. Mary’s (North)'] as $good) {
            Livewire::test('contact-dialog')->call('openWith', 'general')
                ->set('name', 'Jane Doe')->set('email', 'jane@example.com')->set('practiceName', $good)
                ->call('submit')
                ->assertHasNoErrors(['practiceName']);
        }
    }

    public function test_decimal_billable_providers_are_rejected_not_silently_truncated(): void
    {
        foreach (['2.5', '2.9', '0.5', '1.99'] as $bad) {
            Livewire::test('contact-dialog')->call('openWith', 'general')
                ->set('name', 'Jane Doe')->set('email', 'jane@example.com')->set('practiceName', 'Clinic')
                ->set('billableProviders', $bad)
                ->call('submit')
                ->assertHasErrors(['billableProviders'])
                ->assertSee('Billable providers must be a whole number.');
        }

        $this->assertDatabaseCount('leads', 0);

        Livewire::test('contact-dialog')->call('openWith', 'general')
            ->set('name', 'Jane Doe')->set('email', 'jane@example.com')->set('practiceName', 'Clinic')
            ->set('billableProviders', '4')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('leads', ['email' => 'jane@example.com', 'billable_providers' => 4]);
    }

    public function test_guests_details_are_left_blank(): void
    {
        // A guest's fields are open for typing.
        $this->assertDoesNotMatchRegularExpression('/id="cd-name"[^>]*readonly/', Livewire::test('contact-dialog')->call('openWith', 'general')->html());

        Livewire::test('contact-dialog')
            ->call('openWith', 'general')
            ->assertSet('name', '')
            ->assertSet('email', '')
            ->assertSet('billableProviders', 1);
    }

    public function test_submitting_a_valid_form_creates_a_lead(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        $this->assertDatabaseHas('leads', [
            'email' => 'jane@practice.com',
            'practice_name' => 'Provider Family Medicine',
            'billable_providers' => 3,
            'topic' => 'general',
            'source' => 'contact_form',
            'package_interest' => null,
        ]);
    }

    public function test_message_is_optional(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('message', '')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('leads', ['email' => 'jane@practice.com', 'message' => null]);
    }

    public function test_complete_quote_topic_records_the_complete_package_interest(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('topic', 'quote')
            ->call('submit');

        $this->assertDatabaseHas('leads', ['email' => 'jane@practice.com', 'topic' => 'quote', 'package_interest' => 'complete']);
    }

    public function test_submitting_without_required_fields_fails(): void
    {
        Livewire::test('contact-dialog')
            ->call('openWith', 'general')
            ->call('submit')
            ->assertHasErrors([
                'name' => 'required',
                'email' => 'required',
                'practiceName' => 'required',
            ])
            ->assertHasNoErrors(['billableProviders', 'message']);

        $this->assertDatabaseCount('leads', 0);
    }

    public function test_invalid_email_fails(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('email', 'not-an-email')
            ->call('submit')
            ->assertHasErrors(['email']);
    }

    public function test_name_rejects_numeric_characters(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('name', 'Jane123')
            ->call('submit')
            ->assertHasErrors(['name']);

        $this->assertDatabaseCount('leads', 0);
    }

    public function test_name_accepts_letters_spaces_hyphens_apostrophes_and_periods(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('name', "Dr. Mary-Jane O'Brien")
            ->call('submit')
            ->assertHasNoErrors(['name']);
    }

    public function test_billable_providers_must_be_a_positive_number(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('billableProviders', 0)
            ->call('submit')
            ->assertHasErrors(['billableProviders']);
    }

    public function test_submitting_sends_a_confirmation_email_to_the_requestor(): void
    {
        Mail::fake();

        $this->fillValid(Livewire::test('contact-dialog'))->call('submit');

        $lead = Lead::where('email', 'jane@practice.com')->first();

        Mail::assertQueued(LeadConfirmationMail::class, function ($mail) use ($lead) {
            return $mail->hasTo('jane@practice.com') && $mail->lead->is($lead)
                && str_contains($mail->render(), 'Provider Family Medicine');
        });
    }

    public function test_submitting_notifies_every_admin_user(): void
    {
        Mail::fake();

        $admin = User::factory()->create(['role' => UserRole::Admin, 'email' => 'admin@empower.test']);
        $otherAdmin = User::factory()->create(['role' => UserRole::Admin, 'email' => 'admin2@empower.test']);
        User::factory()->create(['role' => UserRole::Client, 'email' => 'client@empower.test']);

        $this->fillValid(Livewire::test('contact-dialog'))->call('submit');

        Mail::assertQueued(NewLeadNotificationMail::class, fn ($mail) => $mail->hasTo($admin->email));
        Mail::assertQueued(NewLeadNotificationMail::class, fn ($mail) => $mail->hasTo($otherAdmin->email));
        Mail::assertNotQueued(NewLeadNotificationMail::class, fn ($mail) => $mail->hasTo('client@empower.test'));
    }

    public function test_submitting_does_not_error_when_no_admin_exists(): void
    {
        Mail::fake();

        $this->fillValid(Livewire::test('contact-dialog'))
            ->call('submit')
            ->assertSet('submitted', true);

        Mail::assertNotQueued(NewLeadNotificationMail::class);
    }

    public function test_billable_providers_is_required(): void
    {
        foreach (['', null] as $blank) {
            Livewire::test('contact-dialog')
                ->call('openWith', 'general')
                ->set('name', 'Jane')
                ->set('email', 'jane@practice.com')
                ->set('practiceName', 'Provider Family Medicine')
                ->set('billableProviders', $blank)
                ->call('submit')
                ->assertHasErrors(['billableProviders' => 'required'])
                ->assertSee('Please enter the number of billable providers.')
                ->assertSet('submitted', false);
        }

        $this->assertDatabaseMissing('leads', ['email' => 'jane@practice.com']);
    }

    public function test_message_is_optional_when_the_required_fields_are_filled(): void
    {
        Livewire::test('contact-dialog')
            ->call('openWith', 'general')
            ->set('name', 'Jane')
            ->set('email', 'jane@practice.com')
            ->set('practiceName', 'Provider Family Medicine')
            ->set('billableProviders', '2')
            ->set('message', '')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        $this->assertDatabaseHas('leads', [
            'email' => 'jane@practice.com',
            'practice_name' => 'Provider Family Medicine',
            'billable_providers' => 2,
        ]);
    }

    public function test_html_is_rejected_in_free_text_fields(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('message', '<script>alert(1)</script>')
            ->set('practiceName', '<b>Evil</b> Clinic')
            ->call('submit')
            ->assertHasErrors(['message', 'practiceName']);

        $this->assertDatabaseCount('leads', 0);
    }

    public function test_html_in_the_name_is_rejected(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('name', '<img src=x onerror=alert(1)>')
            ->call('submit')
            ->assertHasErrors(['name']);
    }

    public function test_sql_injection_text_is_stored_literally_and_harmlessly(): void
    {
        $payload = "Robert'); DROP TABLE leads;--";

        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('message', $payload)
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('leads', ['email' => 'jane@practice.com', 'message' => $payload]);
    }

    public function test_the_topic_must_be_one_of_the_known_options(): void
    {
        $this->fillValid(Livewire::test('contact-dialog'))
            ->set('topic', 'anything-else')
            ->call('submit')
            ->assertHasErrors(['topic']);
    }

    public function test_submissions_are_rate_limited_per_ip(): void
    {
        Mail::fake();

        foreach (range(1, 5) as $_) {
            $this->fillValid(Livewire::test('contact-dialog'))->call('submit')->assertHasNoErrors();
        }

        $this->fillValid(Livewire::test('contact-dialog'))->call('submit')->assertHasErrors(['email']);

        $this->assertDatabaseCount('leads', 5);
    }
}
