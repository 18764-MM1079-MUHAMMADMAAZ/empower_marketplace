<?php

namespace Tests\Feature;

use App\Enums\AiExtractionStatus;
use App\Enums\DocumentType;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\IntakeUploadType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Jobs\GenerateComplianceDocument;
use App\Jobs\ProcessIntakeUpload;
use App\Models\GeneratedDocument;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\TestCase;

class AutoUnderReviewTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Order} */
    private function clientSubmitting(string $slug): array
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create([
            'slug' => $slug,
            'annual_price' => 1299,
            'is_active' => true,
            'included_document_types' => [DocumentType::ComplianceEthicsManual->value, DocumentType::HipaaPrivacyPolicy->value],
        ]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'done',
        ]);
        IntakeUpload::factory()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::NotApplicable,
        ]);

        return [$user, $order];
    }

    private function submit(User $user): void
    {
        $this->viewOrderForms();
        Livewire::actingAs($user)
            ->test('portal')
            ->set('certifiedByName', 'Jane Provider')
            ->set('certifiedByTitle', 'Owner')
            ->set('certifiedSignature', 'Jane Provider')
            ->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertHasNoErrors();
    }

    /** Essential reviews the documents the client already has, so "Skip for now" on the documents screen
     *  must not let it be submitted empty. Other packages don't depend on them. */
    public function test_an_essential_intake_with_no_documents_cannot_be_submitted(): void
    {
        [$user, $order] = $this->clientSubmitting('essential');
        $order->intakeSubmission->intakeUploads()->delete();

        $this->viewOrderForms();
        Livewire::actingAs($user)->test('portal')
            ->assertSet('step', 3)
            ->assertSee('Needs documents')
            ->assertSeeHtml('data-missing-documents')
            ->assertSeeHtml('disabled')
            ->set('certifiedByName', 'Jane Provider')->set('certifiedByTitle', 'Owner')->set('certifiedSignature', 'Jane Provider')->set('certifyChecked', true)
            ->call('finalizeIntake')
            ->assertHasErrors(['documents']);

        $this->assertSame(IntakeSubmissionStatus::Draft, $order->intakeSubmission->fresh()->status);
    }

    public function test_an_essential_intake_with_a_document_is_ready_and_can_be_submitted(): void
    {
        [$user, $order] = $this->clientSubmitting('essential');

        Livewire::actingAs($user)->test('portal')
            ->assertDontSee('Needs documents')
            ->assertDontSeeHtml('data-missing-documents');

        $this->submit($user);

        $this->assertNotSame(IntakeSubmissionStatus::Draft, $order->intakeSubmission->fresh()->status);
    }

    public function test_a_professional_intake_does_not_need_documents_to_be_submitted(): void
    {
        [$user, $order] = $this->clientSubmitting('professional');
        $order->intakeSubmission->intakeUploads()->delete();

        $this->submit($user);

        $this->assertNotSame(IntakeSubmissionStatus::Draft, $order->intakeSubmission->fresh()->status);
    }

    /** Submitting moves it to Under Review, but AI document generation waits for the admin's
     *  "Generate Documents" click on the submission page. */
    public function test_a_professional_submission_goes_straight_to_under_review_without_generating_documents(): void
    {
        Bus::fake([GenerateComplianceDocument::class, ProcessIntakeUpload::class]);
        [$user, $order] = $this->clientSubmitting('professional');

        $this->submit($user);

        $submission = $order->intakeSubmission->fresh();
        $this->assertSame(IntakeSubmissionStatus::UnderReview, $submission->status);
        $this->assertNotNull($submission->under_review_started_at);
        $this->assertNull($submission->documents_generation_started_at);

        Bus::assertDispatched(ProcessIntakeUpload::class);
        Bus::assertNotDispatched(GenerateComplianceDocument::class);
    }

    public function test_approving_one_document_for_generation_starts_only_that_document_and_the_review(): void
    {
        Bus::fake([GenerateComplianceDocument::class, ProcessIntakeUpload::class]);
        [$user, $order] = $this->clientSubmitting('professional');
        $this->submit($user);
        $admin = User::factory()->admin()->create();

        $component = Livewire::actingAs($admin)
            ->test('admin.submission-detail', ['submission' => $order->intakeSubmission->fresh()])
            ->assertDontSeeHtml('data-generate-documents')
            ->assertSee('Approve for generation');

        $manual = GeneratedDocument::where('order_id', $order->id)->where('document_type', DocumentType::ComplianceEthicsManual)->sole();
        $component->call('approveForGeneration', $manual->id)->assertSee('Approved for generation');

        $submission = $order->intakeSubmission->fresh();
        $this->assertSame(IntakeSubmissionStatus::UnderReview, $submission->status, 'An admin is now working on it.');
        $this->assertSame($admin->id, $submission->documents_generation_started_by);
        Bus::assertDispatchedTimes(GenerateComplianceDocument::class, 1);
        Bus::assertDispatched(GenerateComplianceDocument::class, fn ($job) => $job->documentType === DocumentType::ComplianceEthicsManual);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'document.generation_approved', 'user_id' => $admin->id]);
    }

    public function test_approving_the_submission_does_not_start_ai_generation(): void
    {
        Bus::fake([GenerateComplianceDocument::class, ProcessIntakeUpload::class]);
        [$user, $order] = $this->clientSubmitting('professional');
        $this->submit($user);
        $admin = User::factory()->admin()->create();

        Livewire::actingAs($admin)
            ->test('admin.submission-detail', ['submission' => $order->intakeSubmission->fresh()])
            ->call('approve');

        Bus::assertNotDispatched(GenerateComplianceDocument::class);
    }

    public function test_the_admin_page_no_longer_asks_for_a_manual_start(): void
    {
        Bus::fake();
        [$user, $order] = $this->clientSubmitting('advanced');
        $this->submit($user);

        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.submission-detail', ['submission' => $order->intakeSubmission->fresh()])
            ->assertDontSee('Mark as Under Review');
    }

    public function test_an_essential_submission_also_goes_straight_to_under_review_on_submit(): void
    {
        Bus::fake([GenerateComplianceDocument::class, ProcessIntakeUpload::class]);
        [$user, $order] = $this->clientSubmitting('essential');

        $this->submit($user);

        // Every tier now moves to under review on submit (with the client uploads' AI extraction
        // kicked off); Essential simply has no included manuals to generate beyond that.
        $submission = $order->intakeSubmission->fresh();
        $this->assertSame(IntakeSubmissionStatus::UnderReview, $submission->status);
        $this->assertNotNull($submission->under_review_started_at);

        Bus::assertDispatched(ProcessIntakeUpload::class);
        Bus::assertNotDispatched(GenerateComplianceDocument::class);

        $admin = User::factory()->create(['role' => UserRole::Admin]);

        Livewire::actingAs($admin)
            ->test('admin.submission-detail', ['submission' => $order->intakeSubmission->fresh()])
            ->assertDontSee('Mark as Under Review');
    }
}
