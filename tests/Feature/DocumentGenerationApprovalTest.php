<?php

namespace Tests\Feature;

use App\Enums\AiExtractionStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\IntakeUploadType;
use App\Enums\UserRole;
use App\Jobs\GenerateComplianceDocument;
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

/** Per-document AI generation on the admin submission page: the Actions menu. */
class DocumentGenerationApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private IntakeSubmission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([GenerateComplianceDocument::class]);

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'name' => 'Rita Reviewer']);
        $client = User::factory()->create();
        Practice::factory()->create(['user_id' => $client->id]);
        $order = Order::factory()->create(['user_id' => $client->id, 'package_id' => Package::factory()->create(['included_document_types' => ['hipaa_privacy_policy']])->id]);
        $this->submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => IntakeSubmissionStatus::UnderReview, 'submitted_at' => now()]);
    }

    private function document(array $attributes = []): GeneratedDocument
    {
        return GeneratedDocument::factory()->create([
            'order_id' => $this->submission->order_id,
            'document_type' => DocumentType::HipaaPrivacyPolicy,
            ...$attributes,
        ]);
    }

    /** @return array<int, string> the actions offered in this document's menu */
    private function menu(GeneratedDocument $document): array
    {
        $html = $this->withoutVite()->actingAs($this->admin)->get(route('admin.submissions.show', $this->submission))->getContent();
        $start = strpos($html, 'data-document-actions="'.$document->id.'"');
        $this->assertNotFalse($start, 'No Actions menu.');
        $menu = substr($html, $start, strpos($html, 'data-document-actions', $start + 30) ?: 4000);
        preg_match_all('/data-menu-action="(\w+)"(\s+data-disabled)?/', $menu, $m, PREG_SET_ORDER);

        return array_map(fn ($match) => $match[1].(isset($match[2]) && $match[2] !== '' ? ':disabled' : ''), $m);
    }

    public function test_a_document_not_generated_yet_offers_approve_for_generation_and_delete(): void
    {
        $document = $this->document(['status' => DocumentStatus::Pending]);

        $this->assertSame(['approveForGeneration', 'deleteDocument'], $this->menu($document));
    }

    public function test_a_generated_and_approved_document_offers_regenerate_revoke_and_delete(): void
    {
        $document = $this->document(['status' => DocumentStatus::Completed, 'pdf_storage_path' => 'private/x.pdf', 'reviewed_at' => now(), 'reviewed_by' => $this->admin->id]);

        $this->assertSame(['regenerateDocument', 'revokeApproval', 'deleteDocument'], $this->menu($document));
    }

    public function test_a_failed_document_can_be_regenerated(): void
    {
        $document = $this->document(['status' => DocumentStatus::Failed, 'generation_approved_at' => now()->subHour()]);

        $this->assertContains('regenerateDocument', $this->menu($document));

        Livewire::actingAs($this->admin)->test('admin.submission-detail', ['submission' => $this->submission])
            ->call('regenerateDocument', $document->id)
            ->assertDispatched('toast', type: 'success');

        Bus::assertDispatchedTimes(GenerateComplianceDocument::class, 1);
        $this->assertSame(DocumentStatus::Pending, $document->fresh()->status, 'Shown as in progress again.');
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'document.regenerate_approved']);
    }

    public function test_only_the_generating_document_shows_a_spinner(): void
    {
        $generating = $this->document(['status' => DocumentStatus::Pending, 'generation_approved_at' => now()]);
        $this->document(['document_type' => DocumentType::HipaaSecurityManual, 'status' => DocumentStatus::Pending]);

        $html = $this->withoutVite()->actingAs($this->admin)->get(route('admin.submissions.show', $this->submission))->getContent();

        $this->assertSame(1, substr_count($html, 'data-generating'), 'One card, not a banner for all.');
        $this->assertStringNotContainsString('Documents are being generated', $html);
        // Document Review keeps refreshing until it finishes.
        $polling = '/data-tour="document-review"\s+wire:poll\.5s/';
        $this->assertMatchesRegularExpression($polling, $html);

        $generating->update(['status' => DocumentStatus::Completed, 'pdf_storage_path' => 'private/x.pdf']);
        $html = $this->withoutVite()->actingAs($this->admin)->get(route('admin.submissions.show', $this->submission))->getContent();
        $this->assertStringNotContainsString('data-generating', $html);
        $this->assertDoesNotMatchRegularExpression($polling, $html);
    }

    public function test_a_document_in_progress_offers_no_second_generation(): void
    {
        $document = $this->document(['status' => DocumentStatus::Pending, 'generation_approved_at' => now()]);

        $this->assertSame(['deleteDocument'], $this->menu($document));

        // A request that never finished can be sent again after ten minutes.
        $document->update(['generation_approved_at' => now()->subMinutes(11)]);
        $this->assertSame(['regenerateDocument', 'deleteDocument'], $this->menu($document));
    }

    public function test_a_document_waiting_on_its_upload_is_blocked_with_the_reason(): void
    {
        $upload = IntakeUpload::factory()->create([
            'intake_submission_id' => $this->submission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::Processing,
        ]);
        $document = $this->document(['document_type' => DocumentType::PolishedClientDocument, 'intake_upload_id' => $upload->id, 'status' => DocumentStatus::Pending]);

        $this->assertSame(['approveForGeneration:disabled', 'deleteDocument'], $this->menu($document));

        Livewire::actingAs($this->admin)->test('admin.submission-detail', ['submission' => $this->submission])
            ->call('approveForGeneration', $document->id)
            ->assertDispatched('toast', type: 'error', message: 'The client\'s uploaded file is still being read. Try again in a minute.');

        Bus::assertNotDispatched(GenerateComplianceDocument::class);
    }

    public function test_nothing_is_generated_before_the_intake_is_submitted(): void
    {
        $this->submission->update(['status' => IntakeSubmissionStatus::Draft]);
        $document = $this->document(['status' => DocumentStatus::Pending]);

        Livewire::actingAs($this->admin)->test('admin.submission-detail', ['submission' => $this->submission])
            ->call('approveForGeneration', $document->id);

        Bus::assertNotDispatched(GenerateComplianceDocument::class);
    }

    public function test_a_clients_update_request_shows_on_the_card_and_regenerating_clears_it(): void
    {
        $document = $this->document(['status' => DocumentStatus::Completed, 'pdf_storage_path' => 'private/x.pdf', 'is_stale' => true, 'update_requested_at' => now()]);

        $this->withoutVite()->actingAs($this->admin)->get(route('admin.submissions.show', $this->submission))
            ->assertSeeHtml('data-update-requested')
            ->assertSee('The client asked for an update');

        Livewire::actingAs($this->admin)->test('admin.submission-detail', ['submission' => $this->submission])
            ->call('regenerateDocument', $document->id);

        $this->assertNull($document->fresh()->update_requested_at);
        $this->assertSame($this->admin->id, $document->fresh()->generation_approved_by);
    }

    public function test_the_release_to_client_approve_link_stays_beside_the_menu(): void
    {
        $this->document(['status' => DocumentStatus::Completed, 'pdf_storage_path' => 'private/x.pdf']);

        $this->withoutVite()->actingAs($this->admin)->get(route('admin.submissions.show', $this->submission))
            ->assertSeeHtml('data-approve-document');
    }
}
