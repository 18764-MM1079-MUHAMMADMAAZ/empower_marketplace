<?php

namespace Tests\Feature;

use App\Enums\CardBrand;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PackageTier;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Jobs\GenerateComplianceDocument;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\Practice;
use App\Models\ReviewerQuestion;
use App\Models\User;
use App\Services\ClientActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

/** My Account, v5 design (changes/empower-my-account-v5.html). */
class MyAccountTest extends TestCase
{
    use RefreshDatabase;

    /** A client with a paid annual subscription, a locked practice and an approved intake. */
    private function client(array $orderAttributes = [], array $practiceAttributes = []): array
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        $practice = Practice::factory()->locked()->create([
            'user_id' => $user->id,
            'name' => 'Riverside Family Medicine',
            'billable_providers_count' => 3,
            'address' => '7 Clyde Road, Somerset, NJ 08873',
            ...$practiceAttributes,
        ]);
        $package = Package::firstWhere('slug', PackageTier::Advanced->value)
            ?? Package::factory()->create([
                'slug' => PackageTier::Advanced->value, 'name' => 'Advanced Compliance', 'annual_price' => 1299, 'monthly_price' => 129,
                'features' => ['Coding & Documentation Mini Audit² (10 encounters/provider)', 'Security Risk Assessment (SRA)'],
            ]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::Paid,
            'billing_cycle' => 'annual',
            'next_bill_date' => now()->addYear()->startOfDay(),
            'card_last_four' => '4242',
            'card_expiry_month' => 12,
            'card_expiry_year' => 2028,
            ...$orderAttributes,
        ]);
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id, 'reviewed_at' => now()->subDay()]);

        return [$user, $order, $practice];
    }

    private function partnerClient(): array
    {
        return $this->client(
            ['payment_status' => PaymentStatus::ExternallyBilled, 'card_last_four' => null, 'billing_cycle' => 'monthly', 'original_price' => 120],
            ['source_system' => 'talkehr', 'external_practice_id' => '1011163', 'phone' => '(646) 209-9461'],
        );
    }

    // --- Page and menu ---

    public function test_guests_are_sent_to_sign_in(): void
    {
        $this->get(route('account'))->assertRedirect(route('login'));
    }

    public function test_signing_in_after_opening_my_account_returns_to_it(): void
    {
        $user = User::factory()->create(['password' => 'Secret-Pass-123!']);
        Order::factory()->create(['user_id' => $user->id, 'payment_status' => PaymentStatus::Paid]);

        $this->get(route('account'))->assertRedirect(route('login'));

        Livewire::test('auth.login-form')
            ->set('email', $user->email)
            ->set('password', 'Secret-Pass-123!')
            ->call('login')
            ->assertRedirect(route('account'));
    }

    public function test_one_user_cannot_open_another_users_downloads_by_changing_the_id(): void
    {
        [, $order] = $this->client();
        [$stranger] = $this->client();
        $document = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);

        $this->actingAs($stranger);
        $this->get(route('documents.download', $document))->assertForbidden();
        $this->get(route('intake-submissions.answers', $order->intakeSubmission))->assertForbidden();
        $this->get(route('orders.receipt', $order))->assertForbidden();
        $this->get(route('orders.order-form', $order))->assertForbidden();
    }

    public function test_partner_plan_shows_an_order_form_download_but_card_clients_do_not(): void
    {
        [$user, $order] = $this->partnerClient();
        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSee('data-order-form', false)
            ->assertSee(route('orders.order-form', $order), false)
            ->assertSee('data-invoice-amount', false)
            ->assertSee('/ month invoice');

        [$cardUser] = $this->client();
        $this->actingAs($cardUser)->withoutVite()->get(route('account'))
            ->assertDontSee('data-order-form', false);
    }

    // --- What's next ---

    public function test_whats_next_shows_after_the_overview_with_zero_of_five_done(): void
    {
        [$user, $order] = $this->client();
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSeeInOrder(['id="overview"', 'id="next-steps"', 'id="profile"'], false)
            ->assertSee('0 of 4 done')
            ->assertSee('Download your documents')
            ->assertSee('Schedule your annual policy review');
    }

    public function test_toggling_a_next_step_marks_it_done_and_back(): void
    {
        [$user, $order, $practice] = $this->client();
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)->test('account.next-steps')
            ->call('toggleNextStep', 'sign')
            ->assertSee('1 of 4 done');
        $this->assertSame(['sign'], $practice->fresh()->dashboard_next_steps);

        Livewire::actingAs($user)->test('account.next-steps')
            ->call('toggleNextStep', 'sign')
            ->assertSee('0 of 4 done');
        $this->assertSame([], $practice->fresh()->dashboard_next_steps);
    }

    public function test_mark_next_step_done_is_idempotent(): void
    {
        [$user, $order, $practice] = $this->client([], ['dashboard_next_steps' => ['dl']]);
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)->test('account.next-steps')
            ->call('markNextStepDone', 'dl')
            ->assertSee('1 of 4 done');

        $this->assertSame(['dl'], $practice->fresh()->dashboard_next_steps);
    }

    public function test_whats_next_collapses_once_every_step_is_marked(): void
    {
        [$user, $order] = $this->client([], ['dashboard_next_steps' => ['dl', 'share', 'sign', 'review']]);
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)->test('account.next-steps')
            ->assertSee('4 of 4 done')
            ->assertSee("You're all set for this year.", false)
            ->assertDontSee('data-next-steps-pending', false)
            ->assertDontSee('Download sign-off form');
    }

    public function test_whats_next_does_not_say_all_set_while_documents_are_not_approved(): void
    {
        [$user, $order] = $this->client([], ['dashboard_next_steps' => ['dl', 'share', 'sign', 'review']]);
        GeneratedDocument::factory()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaSecurityManual, 'status' => DocumentStatus::Completed]);
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaPrivacyPolicy, 'is_stale' => true]);

        Livewire::actingAs($user)->test('account.next-steps')
            ->assertDontSee("You're all set", false)
            ->assertSee('data-next-steps-pending', false)
            ->assertSee('1 document is in review – awaiting approval')
            ->assertSee('1 document is outdated');
    }

    public function test_whats_next_does_not_say_all_set_when_there_are_no_documents_yet(): void
    {
        [$user] = $this->client([], ['dashboard_next_steps' => ['dl', 'share', 'sign', 'review']]);

        Livewire::actingAs($user)->test('account.next-steps')
            ->assertDontSee("You're all set", false)
            ->assertSee('Your documents are being prepared');
    }

    public function test_whats_next_hides_the_after_approval_tasks_until_a_document_is_approved(): void
    {
        // Intake not submitted yet: no checklist, no "0 of 4 done", just the next thing to do.
        [$user, $order] = $this->client();
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::Draft, 'submitted_at' => null]);

        Livewire::actingAs($user)->test('account.next-steps')
            ->assertSee('data-next-steps-waiting', false)
            ->assertSee('Complete and submit your practice intake')
            ->assertSee('Continue practice intake')
            ->assertDontSee('0 of 4 done')
            ->assertDontSee('Download your documents')
            ->assertDontSee('Download all')
            ->assertDontSee('Copy email')
            ->assertDontSee('Download sign-off form')
            ->assertDontSee('Add to calendar');

        // Submitted and waiting on review.
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::UnderReview, 'submitted_at' => now()]);
        Livewire::actingAs($user)->test('account.next-steps')
            ->assertSee('Your intake is with our compliance team')
            ->assertDontSee('Continue practice intake')
            ->assertDontSee('Download all');

        // Sent back.
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::Rejected]);
        Livewire::actingAs($user)->test('account.next-steps')
            ->assertSee('Changes requested on your intake')
            ->assertSee('Open My Portal');

        // Once a document is approved the checklist appears.
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::Approved]);
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);
        Livewire::actingAs($user)->test('account.next-steps')
            ->assertDontSee('data-next-steps-waiting', false)
            ->assertSee('0 of 4 done')
            ->assertSee('Download all');
    }

    public function test_the_dashboard_no_longer_has_whats_next(): void
    {
        [$user, $order] = $this->client();

        Livewire::actingAs($user)->test('portal')->set('dashboardOrderId', $order->id)->set('step', 5)
            ->assertDontSee("What's next", false);
    }

    public function test_plan_has_a_payments_button_before_the_order_form_that_lists_the_payments(): void
    {
        [$user, $order] = $this->partnerClient();
        $order->update(['paid_at' => now(), 'amount_paid' => 15, 'finance_processed_at' => now()]);

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSeeInOrder(['data-payments-log', 'data-order-form'], false)
            ->assertSee('data-payments-modal', false)
            ->assertSee('Initial payment')
            ->assertSee(route('orders.receipt', $order), false);
    }

    // --- Documents: request an update ---

    public function test_an_outdated_document_can_be_sent_back_for_an_update_without_running_the_ai(): void
    {
        Bus::fake();
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [$user, $order] = $this->client();
        $document = GeneratedDocument::factory()->completed()->stale()->create(['order_id' => $order->id]);

        Livewire::actingAs($user)->test('account.documents')
            ->assertSee('Outdated')
            ->assertSeeHtml('data-request-update')
            ->call('requestDocumentUpdate', $document->id)
            ->assertDispatched('toast')
            ->assertSeeHtml('data-update-requested');

        Bus::assertNotDispatched(GenerateComplianceDocument::class);
        $this->assertSame($user->id, $document->fresh()->update_requested_by);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'document.update_requested']);
        $this->assertSame('Document update requested', $admin->notifications()->first()?->data['title']);
    }

    public function test_one_client_cannot_request_an_update_for_anothers_document(): void
    {
        [$user] = $this->client();
        [, $otherOrder] = $this->client();
        $other = GeneratedDocument::factory()->completed()->stale()->create(['order_id' => $otherOrder->id]);

        Livewire::actingAs($user)->test('account.documents')
            ->call('requestDocumentUpdate', $other->id)
            ->assertForbidden();

        $this->assertNull($other->fresh()->update_requested_at);
    }

    // --- Dashboard = My Account ---

    public function test_the_dashboard_shows_my_account_with_its_side_menu_and_no_old_tabs(): void
    {
        [$user, $order] = $this->client();

        Livewire::actingAs($user)->test('portal')->set('dashboardOrderId', $order->id)->set('step', 5)
            ->assertSeeHtml('data-account-nav="overview"')
            ->assertSeeHtml('wire:name="account.next-steps"')
            ->assertSeeHtml('wire:name="account.plan"')
            ->assertSeeHtml('wire:name="account.documents"')
            ->assertDontSee('Practice Profile')
            ->assertDontSeeHtml('data-back-to-portal');
    }

    public function test_the_account_menu_has_my_account_upgrade_and_log_out(): void
    {
        [$user] = $this->client();

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSeeInOrder(['data-account-link>My Account</a>', 'Upgrade Your Package</a>', 'Log out'], false)
            ->assertDontSee('Back to Packages</a>', false);
    }

    public function test_the_admin_account_menu_has_no_upgrade_link(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->withoutVite()->get(route('account'))
            ->assertSeeInOrder(['data-account-link>My Account</a>', 'Admin Panel</a>', 'Log out'], false)
            ->assertDontSee('Upgrade Your Package', false)
            ->assertSee('data-back-to-dashboard', false);
    }

    public function test_the_old_change_password_url_redirects_to_the_security_section(): void
    {
        [$user] = $this->client();

        $this->actingAs($user)->get(route('password.edit'))->assertRedirect(route('account').'#security');
    }

    public function test_a_client_sees_the_v5_sections_in_order_and_none_of_the_old_ones(): void
    {
        [$user] = $this->client();

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertOk()
            ->assertSee('Welcome back, Jane')
            ->assertSee('data-back-to-portal', false)
            ->assertSee('href="'.route('portal').'"', false)
            ->assertSeeInOrder(['id="overview"', 'id="profile"', 'id="plan"', 'id="documents"', 'id="practice"', 'id="hotline"', 'id="security"', 'id="activity"'], false)
            ->assertDontSee('id="review"', false)
            ->assertDontSee('id="notifications"', false)
            ->assertDontSee('Cancel subscription')
            ->assertDontSee('Billing history')
            ->assertDontSee('Update payment method')
            ->assertDontSee('Edit practice info')
            ->assertDontSee('data-stale-banner', false);
    }

    public function test_a_client_without_a_package_is_pointed_to_the_packages(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertOk()
            ->assertSee('View packages')
            ->assertDontSee('id="plan"', false)
            ->assertDontSee('id="documents"', false)
            ->assertSee('id="practice"', false)
            ->assertSee('id="activity"', false);
    }

    public function test_admins_only_see_sign_in_and_security_and_notifications(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $this->actingAs($admin)->withoutVite()->get(route('account'))
            ->assertOk()
            ->assertSee('id="security"', false)
            ->assertSee('id="notifications"', false)
            ->assertDontSee('id="overview"', false)
            ->assertDontSee('id="activity"', false);
    }

    // --- Alerts ---

    public function test_two_step_off_shows_the_alert_and_the_menu_badge(): void
    {
        [$user] = $this->client();

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSee('data-alert-two-factor', false)
            ->assertSee('Two-step verification is off.')
            ->assertSee('data-security-attention', false);

        $user->forceFill(['two_factor_secret' => encrypt('secret'), 'two_factor_confirmed_at' => now()])->save();

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertDontSee('data-alert-two-factor', false)
            ->assertDontSee('data-security-attention', false);
    }

    public function test_talkehr_and_carecloud_clients_get_no_two_step_alert_or_menu_badge(): void
    {
        foreach (['talkehr', 'cch'] as $source) {
            [$user, , $practice] = $this->client(practiceAttributes: ['source_system' => $source]);

            $this->actingAs($user)->withoutVite()->get(route('account'))
                ->assertDontSee('data-alert-two-factor', false)
                ->assertDontSee('Two-step verification is off.')
                ->assertDontSee('data-security-attention', false);
        }
    }

    public function test_open_reviewer_questions_show_the_answer_questions_alert(): void
    {
        [$user, $order] = $this->client();
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::UnderReview]);
        ReviewerQuestion::factory()->count(2)->create(['intake_submission_id' => $order->intakeSubmission->id]);

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSee('The compliance team has 2 questions for you.')
            ->assertSee('Answer questions');
    }

    public function test_the_answer_questions_alert_is_not_shown_once_the_submission_is_approved(): void
    {
        [$user, $order] = $this->client();
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::Approved]);
        ReviewerQuestion::factory()->create(['intake_submission_id' => $order->intakeSubmission->id]);

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertDontSee('question for you')
            ->assertDontSee('Answer questions');
    }

    public function test_whats_next_tells_the_client_to_answer_an_open_question(): void
    {
        [$user, $order] = $this->client();
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::UnderReview]);
        ReviewerQuestion::factory()->create(['intake_submission_id' => $order->intakeSubmission->id]);

        $this->actingAs($user)->withoutVite()->get(route('account'))
            ->assertSee('Your reviewer has a question for you')
            ->assertDontSee('Nothing to do for now');
    }

    // --- Overview ---

    public function test_the_overview_shows_the_four_tiles_and_the_next_policy_review(): void
    {
        [$user, $order] = $this->client();
        $this->actingAs($user);

        Livewire::test('account.overview')
            ->assertSeeHtml('data-account-status="Approved"')
            ->assertSee('by the Empower compliance team')
            ->assertSee($order->next_bill_date->format('M j, Y'))
            ->assertSee('Billed to card ending 4242')
            ->assertSee('Plan Subscription Type')
            ->assertSee('Plan: Advanced')
            ->assertSeeHtml('data-payment-type="Yearly"')
            ->assertDontSee('Next annual policy review');
    }

    public function test_the_plan_is_always_a_yearly_subscription_and_only_the_payment_type_can_be_monthly(): void
    {
        [$user] = $this->client(['billing_cycle' => 'monthly']);
        $this->actingAs($user);

        Livewire::test('account.overview')
            ->assertSeeInOrder(['Plan Subscription Type', 'Yearly', 'Payment type', 'Monthly'])
            ->assertSeeHtml('data-payment-type="Monthly"');
    }

    public function test_account_status_follows_the_review(): void
    {
        [$user, $order] = $this->client();
        $submission = $order->intakeSubmission;
        $this->actingAs($user);

        $submission->update(['status' => IntakeSubmissionStatus::Submitted, 'submitted_at' => now()]);
        Livewire::test('account.overview')->assertSeeHtml('data-account-status="Submitted"')->assertSee('awaiting the Empower compliance team');

        $submission->update(['status' => IntakeSubmissionStatus::UnderReview]);
        Livewire::test('account.overview')->assertSeeHtml('data-account-status="In progress"');

        ReviewerQuestion::factory()->create(['intake_submission_id' => $submission->id]);
        Livewire::test('account.overview')->assertSeeHtml('data-account-status="Action needed"')->assertSee('has 1 question for you');
    }

    public function test_a_partner_client_is_billed_with_their_talkehr_plan(): void
    {
        [$user] = $this->partnerClient();
        $this->actingAs($user);

        Livewire::test('account.overview')
            ->assertSee('Billed with your talkEHR Plan')
            ->assertSeeHtml('data-payment-type="Monthly"');
    }

    public function test_a_partner_client_sees_an_estimated_next_billed_date(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 4)->startOfDay());
        [$user, $order] = $this->partnerClient();
        // Partner orders carry no billing date (the factory adds one).
        $order->update(['paid_at' => '2026-10-31 10:00:00', 'next_bill_date' => null]);
        $this->actingAs($user);

        // Monthly from Oct 31: Nov 30, Dec 31 (counted from the start, so it doesn't drift to the 30th).
        Livewire::test('account.overview')->assertSee('Dec 31, 2026')->assertSee('estimated');

        $order->update(['billing_cycle' => 'annual']);
        Livewire::test('account.overview')->assertSee('Oct 31, 2027');

        // A real date from the partner wins.
        $order->update(['next_bill_date' => '2027-01-15']);
        Livewire::test('account.overview')->assertSee('Jan 15, 2027')->assertDontSee('estimated');
    }

    // --- My Profile ---

    public function test_my_profile_splits_the_name_and_shows_the_user_type(): void
    {
        [$user] = $this->partnerClient();
        $user->update(['name' => 'Wayne A Best', 'is_practice_admin' => true]);
        ActivityLog::record('sso.empower_sso_api_login', 'Signed in via talkEHR SSO', user: $user);
        $this->actingAs($user);

        Livewire::test('account.profile')
            ->assertSee('Your details come from talkEHR.')
            ->assertSeeHtml('data-synced-from="talkEHR"')
            ->assertSeeInOrder(['First name', 'Wayne', 'Middle name', 'A', 'Last name', 'Best'])
            ->assertSee('Role (talkEHR)')
            ->assertDontSee('Specialty')
            ->assertSee('Practice administrator')
            ->assertSee('Empower admins only')
            ->assertSeeHtml('data-user-type="actual"')
            ->assertSee('Actual user')
            ->assertSee('Last synced from talkEHR');
    }

    public function test_my_profile_shows_the_roles_the_partner_sent(): void
    {
        [$user] = $this->partnerClient();
        $user->update(['partner_role' => 'OFFICE MANAGER, CASE MANAGER', 'is_practice_admin' => false]);
        $this->actingAs($user);

        Livewire::test('account.profile')->assertSee('Office Manager, Case Manager');
    }

    public function test_an_email_sign_up_has_no_partner_sync(): void
    {
        [$user] = $this->client();
        $user->update(['user_type' => 'dummy']);
        $this->actingAs($user);

        Livewire::test('account.profile')
            ->assertDontSeeHtml('data-synced-from')
            ->assertDontSee('Last synced')
            ->assertSee('Dummy user');
    }

    // --- Plan ---

    public function test_the_plan_lists_the_package_features_without_footnote_marks(): void
    {
        [$user] = $this->client();
        $this->actingAs($user);

        Livewire::test('account.plan')
            ->assertSee('Plan: Advanced')
            ->assertSee('3 billable providers')
            ->assertSee('Coding & Documentation Mini Audit (10 encounters/provider)')
            ->assertDontSee('Audit²')
            ->assertSee('Compare packages')
            ->assertSee('charged to your card on file');
    }

    /** QA: the Plan lists the package's stored services (kept in line with the pricing page), without footnote marks. */
    public function test_the_plan_lists_the_stored_services_of_the_package(): void
    {
        [$user, $order] = $this->client();
        $professional = Package::factory()->create(['slug' => 'professional', 'name' => 'Professional Compliance', 'annual_price' => 1299, 'monthly_price' => 129,
            'features' => ['Exclusions Screening', 'Compliance Hotline', 'Compliance & Ethics Program', 'HIPAA Privacy & Security', 'Trainings†']]);
        $order->update(['package_id' => $professional->id]);
        $this->actingAs($user);

        Livewire::test('account.plan')
            ->assertSee('Exclusions Screening')->assertSee('Compliance Hotline')->assertSee('Compliance & Ethics Program')
            ->assertSee('HIPAA Privacy & Security')->assertSee('Trainings')
            ->assertDontSee('†')->assertDontSee('Safety Review');

        // An admin edit of the list is what clients see.
        $professional->update(['features' => ['Exclusions Screening', 'A brand new service']]);
        Livewire::test('account.plan')->assertSee('A brand new service')->assertDontSee('Compliance Hotline');
    }

    public function test_a_partner_payments_list_agrees_with_the_receipt_pending_then_paid(): void
    {
        [$user, $order] = $this->partnerClient();
        $order->update(['paid_at' => now(), 'amount_paid' => 0, 'original_price' => 297, 'discount_amount' => 0, 'finance_processed_at' => null]);
        $this->actingAs($user);

        Livewire::test('account.plan')
            ->assertSeeHtml('data-payment-status="pending"')
            ->assertDontSeeHtml('data-payment-status="paid"')
            ->assertSee('Initial order (with talkEHR invoice)')
            ->assertSee('$297')
            ->assertSee('Pending');

        $order->update(['finance_processed_at' => now()]);

        Livewire::test('account.plan')
            ->assertSeeHtml('data-payment-status="paid"')
            ->assertSee('Initial payment (with talkEHR invoice)')
            ->assertSee('$297');
    }

    public function test_a_partner_plan_says_payments_are_managed_through_talkehr(): void
    {
        [$user] = $this->partnerClient();
        $this->actingAs($user);

        Livewire::test('account.plan')
            ->assertSee('managed through your talkEHR Plan. No payment method is stored with Empower.');
    }

    // --- Documents ---

    public function test_outdated_documents_are_counted_only_under_outdated_not_in_review(): void
    {
        [$user, $order] = $this->client();
        // 3 in review, 2 outdated.
        foreach ([DocumentType::HipaaSecurityManual, DocumentType::HipaaPrivacyPolicy, DocumentType::ComplianceEthicsManual] as $type) {
            GeneratedDocument::factory()->create(['order_id' => $order->id, 'document_type' => $type, 'status' => DocumentStatus::Completed]);
        }
        foreach ([DocumentType::ExclusionsScreeningReport, DocumentType::SecurityRiskAssessment] as $type) {
            GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => $type, 'is_stale' => true]);
        }
        $this->actingAs($user);

        $html = Livewire::test('account.documents')->html();

        $count = fn (string $tile) => preg_match('/data-doc-tile="'.$tile.'".*?<p class="[^"]*">(\\d+)<\\/p>/s', $html, $m) ? (int) $m[1] : -1;

        $this->assertSame(3, $count('in-review'));
        $this->assertSame(2, $count('outdated'));
    }

    public function test_in_review_and_outdated_tiles_are_highlighted_only_when_their_count_is_above_zero(): void
    {
        [$user, $order] = $this->client();
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::ComplianceEthicsManual]);
        $this->actingAs($user);

        $quiet = Livewire::test('account.documents')->html();
        $this->assertStringContainsString('data-doc-tile="in-review" data-highlight="off"', $quiet);
        $this->assertStringContainsString('data-doc-tile="outdated" data-highlight="off"', $quiet);
        $this->assertStringNotContainsString('bg-[#fff8eb]', $quiet);
        $this->assertStringNotContainsString('bg-[#fff5f5]', $quiet);

        GeneratedDocument::factory()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaSecurityManual, 'status' => DocumentStatus::Completed]);
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::SecurityRiskAssessment, 'is_stale' => true]);

        $busy = Livewire::test('account.documents')->html();
        $this->assertStringContainsString('data-doc-tile="in-review" data-highlight="on"', $busy);
        $this->assertStringContainsString('data-doc-tile="outdated" data-highlight="on"', $busy);
        $this->assertStringContainsString('bg-[#fff8eb]', $busy);
        $this->assertStringContainsString('bg-[#fff5f5]', $busy);
    }

    public function test_a_replaced_order_does_not_list_its_documents_twice(): void
    {
        [$user, $order] = $this->client();
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::ComplianceEthicsManual]);
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaPrivacyPolicy]);
        $order->update(['status' => OrderStatus::Cancelled]);

        $replacement = Order::factory()->create(['user_id' => $user->id, 'package_id' => $order->package_id]);
        GeneratedDocument::factory()->create(['order_id' => $replacement->id, 'document_type' => DocumentType::ComplianceEthicsManual, 'status' => DocumentStatus::Completed]);

        $this->actingAs($user);

        $rows = fn () => substr_count(Livewire::test('account.documents')->html(), 'data-document-row=');

        // Ethics manual: only the live order's copy. Privacy policy has no live twin, so it stays.
        $this->assertSame(2, $rows());
    }

    public function test_documents_show_the_tiles_and_approved_in_review_and_reference_rows(): void
    {
        [$user, $order] = $this->client();
        $approved = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::ComplianceEthicsManual]);
        GeneratedDocument::factory()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaSecurityManual, 'status' => DocumentStatus::Completed]);
        $order->intakeSubmission->update(['submitted_at' => now(), 'certified_at' => now()]);
        $this->actingAs($user);

        Livewire::test('account.documents')
            ->assertSeeHtml('data-doc-tile="in-review"')
            ->assertSeeInOrder(['In Review', '1', 'Approved', '1', 'Reference', '1', 'All Documents', '3'])
            ->assertSeeHtml(route('documents.download', $approved))
            ->assertDontSee('Compliance Hotline Poster')
            ->assertSee('Not ready yet')
            ->assertSee('Available once the compliance team finishes review')
            ->assertSee('Intake answers')
            ->assertSee('Submitted and certified')
            ->assertDontSee('Version')
            ->assertDontSee('Regenerate');
    }

    public function test_an_approved_document_shows_the_approval_date_as_updated(): void
    {
        [$user, $order] = $this->client();
        GeneratedDocument::factory()->completed()->approved()->create([
            'order_id' => $order->id, 'document_type' => DocumentType::ComplianceEthicsManual,
            'generated_at' => '2026-11-01 09:00:00', 'reviewed_at' => '2026-11-25 09:00:00',
        ]);
        $this->actingAs($user);

        Livewire::test('account.documents')->assertSee('Nov 25, 2026')->assertDontSee('Nov 1, 2026');
    }

    public function test_documents_of_a_submission_sent_back_for_changes_say_so(): void
    {
        [$user, $order] = $this->client();
        GeneratedDocument::factory()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaSecurityManual, 'status' => DocumentStatus::Completed]);
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::Rejected, 'submitted_at' => now()]);
        $this->actingAs($user);

        Livewire::test('account.documents')
            ->assertSee('Changes requested')
            ->assertSee('Sent back for changes')
            ->assertDontSee('Available once the compliance team finishes review');
    }

    /** The poster lives in the Compliance Hotline card and is offered to practices on the Empower
     *  hotline (the poster prints that number) without waiting for the intake to be approved. */
    public function test_hotline_offers_the_poster_before_the_intake_is_approved(): void
    {
        [$user, $order] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => true, 'compliance_hotline_number' => null]);
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::UnderReview, 'submitted_at' => now()]);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->assertSeeHtml('data-hotline-poster')
            ->assertSee('Compliance Hotline Poster')
            ->assertSeeHtml('href="'.route('account.hotline-poster').'"');
    }

    public function test_hotline_offers_the_poster_to_a_practice_with_its_own_number_too(): void
    {
        [$user, $order] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => false, 'compliance_hotline_number' => '(555) 555-0100']);
        $order->intakeSubmission->update(['status' => IntakeSubmissionStatus::Approved, 'submitted_at' => now()]);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->assertSeeHtml('data-hotline-poster')
            ->assertSeeHtml('href="'.route('account.hotline-poster').'"');
    }

    public function test_generating_a_document_again_bumps_its_version(): void
    {
        [, $order] = $this->client();
        $document = GeneratedDocument::factory()->create(['order_id' => $order->id]);
        $this->assertSame(1, $document->fresh()->version);

        $document->update(['generated_at' => now(), 'status' => DocumentStatus::Completed]);
        $this->assertSame(1, $document->fresh()->version);

        $document->update(['generated_at' => now()->addMinute()]);
        $this->assertSame(2, $document->fresh()->version);
    }

    // --- Practice Information ---

    public function test_practice_information_is_read_only_and_synced_for_partner_practices(): void
    {
        [$user] = $this->partnerClient();
        $user->practice->update([
            'specialty' => 'Pediatrics',
            'fax' => '(555) 010-2200',
            'phone' => '7676766767',
            'main_phone' => '5555551010',
            'main_email' => 'office@riverside.test',
            'partner_plan' => 'TALK ULTIMATE',
        ]);
        $this->actingAs($user);

        Livewire::test('account.practice-info')
            ->assertSee('Synced from your talkEHR account')
            ->assertSeeInOrder(['Practice details', 'Legal name', 'Riverside Family Medicine', 'Identifiers', 'talkEHR practice ID', '1011163', 'Contact', 'Main phone', '+1 (767) 676-6767', 'Main email', 'office@riverside.test', 'Locations', 'Primary address', 'Account', 'Admin name', 'Jane Provider', 'Plan', 'Talk Ultimate (talkEHR plan)'])
            ->assertSee('3 billable providers')
            ->assertDontSee('5555551010')
            ->assertDontSee('Specialty')
            ->assertDontSee('Pediatrics')
            ->assertDontSee('Fax')
            ->assertDontSee('(555) 010-2200')
            ->assertDontSee('Time zone')
            ->assertDontSee('Edit');
    }

    public function test_practice_information_shows_the_ein_address_and_other_locations_in_the_standard_format(): void
    {
        [$user] = $this->client();
        $user->practice->update([
            'tax_id' => '123456789',
            'address' => '7 Clyde Road,, Somerset, NJ 08873,',
            'practice_locations' => ['7 Clyde Road, Somerset, NJ 08873', '1 Main St,, Edison, NJ 08817', '9 Oak Ave, Metuchen, NJ 08840'],
        ]);
        $this->actingAs($user);

        Livewire::test('account.practice-info')
            ->assertSee('12-3456789')
            ->assertSee('7 Clyde Road, Somerset, NJ 08873')
            ->assertSeeHtmlInOrder(['<span class="block">1 Main St, Edison, NJ 08817</span>', '<span class="block">9 Oak Ave, Metuchen, NJ 08840</span>']);

        $user->practice->update(['practice_locations' => []]);
        Livewire::test('account.practice-info')->assertSeeHtml('Other locations');
    }

    public function test_the_hotline_number_shows_with_the_country_code(): void
    {
        [$user] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => false, 'compliance_hotline_number' => '(555) 555-0100']);
        $this->actingAs($user);

        Livewire::test('account.hotline')->assertSee('+1 (555) 555-0100');
    }

    public function test_an_email_practice_has_no_partner_rows(): void
    {
        [$user] = $this->client();
        $this->actingAs($user);

        Livewire::test('account.practice-info')
            ->assertSee('Shown in your compliance manuals.')
            ->assertDontSee('practice ID')
            ->assertDontSeeHtml('data-synced-from');
    }

    // --- Compliance Hotline ---

    public function test_adding_a_hotline_number_formats_it_and_flags_the_documents(): void
    {
        [$user, $order, $practice] = $this->client();
        $document = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::ComplianceEthicsManual]);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->assertSee('No number added')
            ->assertSee('Not added yet')
            ->call('edit')
            ->set('draft', '1 555 555 0100')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('(555) 555-0100')
            ->assertSee('Hotline saved.')
            ->assertSee('Your compliance manuals will be regenerated with the new details.');

        $this->assertSame('(555) 555-0100', $practice->fresh()->compliance_hotline_number);
        $this->assertTrue($document->fresh()->is_stale);
        $this->assertSame('hotline_updated', $document->fresh()->stale_reason);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'practice.hotline_updated', 'user_id' => $user->id]);
    }

    public function test_a_hotline_number_must_be_10_us_digits(): void
    {
        [$user, , $practice] = $this->client();
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->call('edit')
            ->set('draft', '555 0100')
            ->call('save')
            ->assertHasErrors(['draft']);

        // 10 digits is not enough: it has to be a dialable US number.
        foreach (['0544546564' => 'valid US phone number', '123-456-7890' => 'valid US phone number', '(555) 055-0100' => 'valid US phone number', '(411) 555-0100' => 'valid US phone number', '(555) 555-01ab' => 'digits only', '5555550100123' => '10-digit'] as $bad => $why) {
            Livewire::test('account.hotline')->call('edit')->set('draft', $bad)->call('save')->assertHasErrors(['draft'])->assertSee($why);
        }

        $this->assertNull($practice->fresh()->compliance_hotline_number);
    }

    public function test_saving_the_same_hotline_number_leaves_documents_alone(): void
    {
        [$user, $order] = $this->client(practiceAttributes: ['compliance_hotline_number' => '(555) 555-0100']);
        $document = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id]);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->assertSee('Edit')
            ->call('edit')
            ->assertSet('draft', '(555) 555-0100')
            ->call('save')
            ->assertDontSee('Hotline saved.');

        $this->assertFalse($document->fresh()->is_stale);
    }

    /** "Use the Empower compliance hotline" in the questionnaire's Team section stores no number of
     *  the practice's own — the card shows the Empower hotline instead of "No number added". */
    public function test_hotline_shows_the_empower_hotline_chosen_in_the_questionnaire(): void
    {
        [$user] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => true, 'compliance_hotline_number' => null]);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->assertSee('Empower Compliance Hotline')
            ->assertSee(Practice::EMPOWER_HOTLINE_PHONE)
            ->assertDontSee('Anonymous reporting is also available')
            ->assertSee('Use our own number')
            ->assertDontSee('No number added')
            ->assertDontSee('Not added yet');
    }

    /** "We have our own hotline" stores whatever was typed (a number and/or an email), shown as is. */
    public function test_hotline_shows_the_practices_own_hotline_from_the_questionnaire(): void
    {
        [$user] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => false, 'compliance_hotline_number' => '800-555-0199 / ethics@practice.com']);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->assertSee('800-555-0199 / ethics@practice.com')
            ->assertDontSee(Practice::EMPOWER_HOTLINE_PHONE)
            ->assertDontSee('No number added');
    }

    public function test_switching_from_the_empower_hotline_to_an_own_number_and_back(): void
    {
        [$user, $order, $practice] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => true, 'compliance_hotline_number' => null]);
        $document = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::ComplianceEthicsManual]);
        $this->actingAs($user);

        $component = Livewire::test('account.hotline')
            ->call('edit')
            ->assertSet('draft', '')
            ->set('draft', '555 555 0100')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('(555) 555-0100');

        $practice->refresh();
        $this->assertFalse($practice->uses_ehcp_hotline);
        $this->assertSame('(555) 555-0100', $practice->compliance_hotline_number);
        $this->assertTrue($document->fresh()->is_stale);

        $document->update(['is_stale' => false, 'stale_reason' => null]);

        // The way back is on the main view too, not only inside the edit form.
        $component->assertSeeHtml('data-hotline-use-empower')
            ->call('useEmpowerHotline')
            ->assertSee(Practice::EMPOWER_HOTLINE_PHONE);

        $practice->refresh();
        $this->assertTrue($practice->uses_ehcp_hotline);
        $this->assertNull($practice->compliance_hotline_number);
        $this->assertTrue($document->fresh()->is_stale);
    }

    public function test_only_a_practice_administrator_can_change_a_partner_practices_hotline(): void
    {
        [$user] = $this->partnerClient();
        $this->actingAs($user);

        // Not flagged as practice admin: read-only, and the actions refuse.
        Livewire::test('account.hotline')
            ->assertDontSeeHtml('data-hotline-edit')
            ->assertDontSeeHtml('data-hotline-use-empower')
            ->call('edit')->assertForbidden();

        $user->update(['is_practice_admin' => true]);
        Livewire::test('account.hotline')->assertSeeHtml('data-hotline-edit');
    }

    /** QA: the regeneration warning and notice must only appear when documents will really be flagged. */
    public function test_the_regeneration_warning_and_notice_appear_only_when_documents_are_flagged(): void
    {
        [$user, $order] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => false, 'compliance_hotline_number' => '(555) 555-0100']);
        $this->actingAs($user);

        // No manual has been generated yet: nothing to flag, so no warning and no promise of regeneration.
        Livewire::test('account.hotline')->call('edit')
            ->assertSeeHtml('flaggable: 0')
            ->assertSeeHtml("current: '5555550100'")
            ->assertDontSeeHtml('wire:confirm')
            ->set('draft', '5555550199')->call('save')
            ->assertSee('Hotline saved.')
            ->assertDontSee('will be regenerated');
        $this->assertSame([], ActivityLog::where('event_type', 'practice.hotline_updated')->sole()->metadata['flagged_documents']);

        // With a manual that prints the hotline: the warning (and the Empower switch's) is back, and so is the notice.
        GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::EmergencyOperationsPlan]);
        Livewire::test('account.hotline')->call('edit')
            ->assertSeeHtml('flaggable: 1')
            ->assertSeeHtml('wire:confirm="Switch to the Empower Compliance Hotline')
            ->set('draft', '5555550123')->call('save')
            ->assertSee('Your compliance manuals will be regenerated with the new details.');
    }

    public function test_a_hotline_change_asks_for_confirmation_and_logs_old_and_new(): void
    {
        [$user] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => true]);
        $this->actingAs($user);

        Livewire::test('account.hotline')
            ->call('edit')
            ->assertSeeHtml('Documents that show the hotline number will be marked for regeneration')
            ->set('draft', '5555550100')
            ->call('save');

        $log = ActivityLog::where('event_type', 'practice.hotline_updated')->sole();
        $this->assertSame('account', ClientActivity::EVENTS[$log->event_type]);
        $this->assertStringContainsString('Empower Compliance Hotline '.Practice::EMPOWER_HOTLINE_PHONE.' → (555) 555-0100', $log->description);
        $this->assertSame(['Empower Compliance Hotline '.Practice::EMPOWER_HOTLINE_PHONE, '(555) 555-0100'], [$log->metadata['old'], $log->metadata['new']]);

        Livewire::test('account.hotline')->call('useEmpowerHotline');
        $this->assertStringContainsString('(555) 555-0100 → Empower Compliance Hotline', ActivityLog::where('event_type', 'practice.hotline_updated')->latest('id')->first()->description);
    }

    public function test_only_documents_that_print_the_hotline_are_flagged_and_the_same_number_flags_nothing(): void
    {
        [$user, $order] = $this->client(practiceAttributes: ['uses_ehcp_hotline' => false, 'compliance_hotline_number' => '(555) 555-0100']);
        $prints = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::EmergencyOperationsPlan]);
        $other = GeneratedDocument::factory()->completed()->approved()->create(['order_id' => $order->id, 'document_type' => DocumentType::HipaaSecurityManual]);
        $this->actingAs($user);

        // The same number again: nothing flagged, nothing logged.
        Livewire::test('account.hotline')->call('edit')->set('draft', '5555550100')->call('save');
        $this->assertFalse($prints->fresh()->is_stale);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => 'practice.hotline_updated']);

        Livewire::test('account.hotline')->call('edit')->set('draft', '5555550199')->call('save');
        $this->assertTrue($prints->fresh()->is_stale);
        $this->assertFalse($other->fresh()->is_stale, 'This manual does not print the hotline.');
        $this->assertSame(['Emergency Operations Plan'], ActivityLog::where('event_type', 'practice.hotline_updated')->sole()->metadata['flagged_documents']);

        // The compliance team sees which document was flagged and why.
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->withoutVite()->actingAs($admin)->get(route('admin.submissions.show', $order->intakeSubmission))
            ->assertSeeHtml('data-stale-reason')
            ->assertSee("The practice's compliance hotline changed");
    }

    // --- Sign-in & Security ---

    public function test_sign_in_and_security_matches_the_v5_layout(): void
    {
        [$user] = $this->client();
        $this->actingAs($user);

        Livewire::test('account.security')
            ->assertSee('Member since')
            ->assertSee('Email and password')
            ->assertSeeHtml('data-password-toggle')
            ->assertSee('Change password')
            ->assertSeeHtml("Where you're signed in");
    }

    public function test_talkehr_and_carecloud_clients_have_no_change_password_option(): void
    {
        foreach (['talkehr' => 'talkEHR', 'cch' => 'CareCloud'] as $source => $partner) {
            [$user, , $practice] = $this->partnerClient();
            $practice->update(['source_system' => $source]);
            $user->update(['must_change_password' => true]);
            $this->actingAs($user);

            Livewire::test('account.security')
                ->assertSee("{$partner} sign-in")
                ->assertSeeHtml('data-password-managed-by-partner')
                ->assertSee("your password is managed in {$partner}")
                ->assertDontSeeHtml('data-password-toggle')
                ->assertDontSeeHtml('data-password-row')
                ->assertDontSee('Change password')
                ->assertDontSeeHtml('data-temporary-password')
                ->assertSeeHtml("Where you're signed in");

            // Two-step verification is theirs too: no controls, and no way to turn it on by hand.
            $this->assertStringNotContainsString('Turn on', Livewire::test('account.security')->html());
            Livewire::test('account.security')->assertSeeHtml('data-two-factor-managed-by-partner')->assertSee("Managed in {$partner}");
            Livewire::test('account.two-factor')->call('start', 'enable')->assertForbidden();

            // Even a hand-made request is refused.
            Livewire::test('auth.change-password-form')
                ->set('currentPassword', 'whatever')->set('password', 'New-Password-123!')->set('password_confirmation', 'New-Password-123!')
                ->call('updatePassword')
                ->assertForbidden();
        }
    }

    // --- Payment receipts (still linked from emails and the portal) ---

    public function test_a_client_can_view_the_receipt_for_their_payment(): void
    {
        [$user, $order] = $this->client();
        $payment = PaymentLog::factory()->create(['user_id' => $user->id, 'order_id' => $order->id, 'package_id' => $order->package_id, 'amount' => 3507.30, 'transaction_id' => 'TXN123']);

        $this->actingAs($user)->withoutVite()->get(route('payments.receipt', $payment))
            ->assertOk()
            ->assertSee('$3,507.30')
            ->assertSee('TXN123');
    }

    public function test_receipts_are_private_and_only_for_successful_payments(): void
    {
        [$user, $order] = $this->client();
        $someoneElses = PaymentLog::factory()->create();
        $declined = PaymentLog::factory()->declined()->create(['user_id' => $user->id, 'package_id' => $order->package_id]);

        $this->actingAs($user)->get(route('payments.receipt', $someoneElses))->assertForbidden();
        $this->actingAs($user)->get(route('payments.receipt', $declined))->assertNotFound();
    }

    public function test_card_brands_are_recognised_from_the_leading_digits(): void
    {
        $this->assertSame(CardBrand::Visa, CardBrand::fromNumber('4242424242424242'));
        $this->assertSame(CardBrand::Mastercard, CardBrand::fromNumber('5555 5555 5555 4444'));
        $this->assertSame(CardBrand::Amex, CardBrand::fromNumber('378282'));
        $this->assertSame(CardBrand::Discover, CardBrand::fromNumber('6011111111111117'));
        $this->assertNull(CardBrand::fromNumber('123456'));
    }
}
