<?php

namespace Tests\Feature;

use App\Enums\AiExtractionStatus;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IntakeUploadType;
use App\Enums\PaymentStatus;
use App\Jobs\GenerateComplianceDocument;
use App\Mail\ClientDocumentsApprovedMail;
use App\Models\CompliancePolicy;
use App\Models\GeneratedDocument;
use App\Models\IntakeQuestion;
use App\Models\IntakeSection;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\OshaLocation;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\CompliancePdfGenerator;
use Database\Seeders\QuestionnaireSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Settings;
use Tests\TestCase;

class GenerateComplianceDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(QuestionnaireSeeder::class);
    }

    private function mockPdfGenerator(): void
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')
                ->once()
                ->andReturn('%PDF-1.4 fake-content');
        });
    }

    private function makeOrder(string $packageSlug = 'essential'): Order
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::factory()->create([
            'slug' => $packageSlug,
            'annual_price' => 999,
            'is_active' => true,
        ]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
        ]);
        IntakeSubmission::factory()->approved()->create(['order_id' => $order->id]);

        return $order;
    }

    // ── Happy path ────────────────────────────────────────────────────────

    public function test_generates_pdf_and_creates_completed_document_record(): void
    {
        Storage::fake('local');
        $this->mockPdfGenerator();

        $order = $this->makeOrder();

        GenerateComplianceDocument::dispatchSync($order, DocumentType::EmployeeHandbookBasic);

        $this->assertDatabaseHas('generated_documents', [
            'order_id' => $order->id,
            'document_type' => DocumentType::EmployeeHandbookBasic->value,
            'status' => DocumentStatus::Completed->value,
        ]);

        $doc = GeneratedDocument::where('order_id', $order->id)->first();
        $this->assertNotNull($doc->pdf_storage_path);
        $this->assertNotNull($doc->pdf_owner_password);
        $this->assertNotNull($doc->generated_at);
        Storage::disk('local')->assertExists($doc->pdf_storage_path);
    }

    public function test_generates_osha_location_report_with_location(): void
    {
        Storage::fake('local');
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake');
        });

        $order = $this->makeOrder('advanced');
        $location = OshaLocation::factory()->create([
            'practice_id' => $order->user->practice->id,
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::OshaLocationReport, $location);

        $this->assertDatabaseHas('generated_documents', [
            'order_id' => $order->id,
            'document_type' => DocumentType::OshaLocationReport->value,
            'osha_location_id' => $location->id,
            'status' => DocumentStatus::Completed->value,
        ]);
    }

    public function test_pdf_stored_at_correct_path(): void
    {
        Storage::fake('local');
        $this->mockPdfGenerator();

        $order = $this->makeOrder();

        GenerateComplianceDocument::dispatchSync($order, DocumentType::OshaSafetyPlan);

        $doc = GeneratedDocument::where([
            'order_id' => $order->id,
            'document_type' => DocumentType::OshaSafetyPlan->value,
        ])->firstOrFail();

        $this->assertStringStartsWith("private/compliance/{$order->id}/", $doc->pdf_storage_path);
        $this->assertStringEndsWith('.pdf', $doc->pdf_storage_path);
    }

    public function test_regenerating_an_approved_document_revokes_its_approval(): void
    {
        Storage::fake('local');
        $this->mockPdfGenerator();

        $order = $this->makeOrder();
        $admin = User::factory()->create();
        $document = GeneratedDocument::factory()->completed()->approved()->create([
            'order_id' => $order->id,
            'document_type' => DocumentType::EmployeeHandbookBasic,
            'reviewed_by' => $admin->id,
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::EmployeeHandbookBasic);

        $document->refresh();
        $this->assertNull($document->reviewed_at);
        $this->assertNull($document->reviewed_by);
        $this->assertEquals(DocumentStatus::Completed, $document->status);
    }

    /**
     * Reproduces a real production bug: an admin approves a submission while one of its
     * documents is still generating (or generation just hadn't started yet). The submission-level
     * Approve button is the only approval action and it's gone once the submission is Approved,
     * so without this fix the document — despite finishing successfully moments later — was
     * stranded "Pending Review" forever and never delivered to the client.
     */
    public function test_a_document_that_finishes_after_its_submission_was_already_approved_is_auto_approved(): void
    {
        Storage::fake('local');
        $this->mockPdfGenerator();
        Mail::fake();

        $order = $this->makeOrder();
        $admin = User::factory()->create();
        $order->intakeSubmission->update(['reviewed_by' => $admin->id]);

        // Never generated before — this is exactly the "still generating at approval time" case,
        // not a regeneration of something already delivered.
        $this->assertDatabaseMissing('generated_documents', ['order_id' => $order->id]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::EmployeeHandbookBasic);

        $document = GeneratedDocument::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(DocumentStatus::Completed, $document->status);
        $this->assertNotNull($document->reviewed_at);
        $this->assertEquals($admin->id, $document->reviewed_by);
        $this->assertTrue($document->isReady());

        Mail::assertQueued(ClientDocumentsApprovedMail::class, fn ($mail) => $mail->order->id === $order->id
            && $mail->documents->contains('id', $document->id));
    }

    public function test_idempotent_upsert_does_not_create_duplicate_records(): void
    {
        Storage::fake('local');
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->twice()->andReturn('%PDF-1.4 fake');
        });

        $order = $this->makeOrder();

        GenerateComplianceDocument::dispatchSync($order, DocumentType::EmployeeHandbookBasic);
        GenerateComplianceDocument::dispatchSync($order, DocumentType::EmployeeHandbookBasic);

        $this->assertDatabaseCount('generated_documents', 1);
    }

    // ── Docx-only documents (Complete tier, merged from a real .docx template) ─

    public function test_docx_only_document_completes_with_merged_docx_and_no_pdf(): void
    {
        $order = $this->makeOrder('complete');

        GenerateComplianceDocument::dispatchSync($order, DocumentType::RevenueCycleBillingManual);

        $doc = GeneratedDocument::where('order_id', $order->id)->firstOrFail();

        $this->assertEquals(DocumentStatus::Completed, $doc->status);
        $this->assertNull($doc->pdf_storage_path);
        $this->assertNull($doc->pdf_owner_password);
        $this->assertNotNull($doc->docx_storage_path);
        Storage::disk('local')->assertExists($doc->docx_storage_path);

        $bytes = Storage::disk('local')->get($doc->docx_storage_path);
        $this->assertStringStartsWith('PK', $bytes);
        $this->assertCoverShowsEffectiveAndCreatedDates($doc);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    // ── Questionnaire-linked manuals (real answers merged into the template, then
    //    converted to a protected PDF) ────────────────────────────────────────────

    public function test_compliance_ethics_manual_merges_real_answers_and_produces_a_protected_pdf(): void
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder('complete');
        $submission = $order->intakeSubmission;

        $answers = [
            'compliance_officer_name' => 'Dr. Jane Rivera',
            'compliance_officer_email' => 'jane.rivera@example.com',
            'compliance_officer_phone' => '(555) 010-2200',
            'governing_body' => 'The Board of Partners',
            'compliance_committee_members' => 'Dr. Rivera, T. Lee, R. Chen',
        ];
        for ($i = 1; $i <= 17; $i++) {
            $answers[sprintf('cmp_%02d_answer', $i)] = "Answer for question {$i}.";
        }

        IntakeUpload::factory()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => IntakeUploadType::ComplianceEthicsQuestionnaire,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => $answers,
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)
            ->where('document_type', DocumentType::ComplianceEthicsManual)
            ->firstOrFail();

        $this->assertEquals(DocumentStatus::Completed, $doc->status);
        $this->assertNotNull($doc->docx_storage_path);
        $this->assertNotNull($doc->pdf_storage_path);
        $this->assertNotNull($doc->pdf_owner_password);
        Storage::disk('local')->assertExists($doc->docx_storage_path);
        Storage::disk('local')->assertExists($doc->pdf_storage_path);
        $this->assertSame('%PDF-1.4 fake protected pdf', Storage::disk('local')->get($doc->pdf_storage_path));

        // The merged docx must contain the client's real answers, not the template's blanks.
        $absoluteDocxPath = Storage::disk('local')->path($doc->docx_storage_path);
        $zip = new \ZipArchive;
        $zip->open($absoluteDocxPath);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('Answer for question 1.', $xml);
        $this->assertStringContainsString('Answer for question 17.', $xml);
        $this->assertStringContainsString('Dr. Jane Rivera', $xml);
        $this->assertStringNotContainsString('Click or tap here to enter text.', $xml);
        $this->assertStringNotContainsString('COMPANY', $xml);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    public function test_the_compliance_committee_identification_form_is_filled_in(): void
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder('complete');

        IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ComplianceEthicsQuestionnaire,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => [
                'compliance_officer_name' => 'Dr. Jane Rivera',
                'compliance_officer_email' => 'jane.rivera@example.com',
                'compliance_committee_members' => 'Dr. Rivera (Chair); T. Lee (Billing)',
            ],
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)->where('document_type', DocumentType::ComplianceEthicsManual)->firstOrFail();

        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($doc->docx_storage_path));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        // The form (not the table of contents entry) is the last occurrence of the heading.
        $formStart = strrpos($xml, 'Compliance Committee Identification');
        $form = substr($xml, $formStart, strpos($xml, 'General Standards of Conduct', $formStart) - $formStart);
        $text = strip_tags(str_replace('</w:p>', "\n", $form));

        $this->assertStringContainsString(now()->format('F j, Y'), $text);
        $this->assertStringContainsString('Practice Name:', $text);
        $this->assertStringContainsString('Dr. Jane Rivera', $text);
        $this->assertStringContainsString('jane.rivera@example.com', $text);
        $this->assertStringContainsString('Deputy Compliance Officer (if applicable):', $text);
        $this->assertStringNotContainsString('${', $text);

        // Each committee member gets their own Name / Title row, plus blank rows to fill in.
        $this->assertMatchesRegularExpression("/\nDr\. Rivera\nChair\n\n/", $text);
        $this->assertMatchesRegularExpression("/\nT\. Lee\nBilling\n\n/", $text);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    public function test_the_manual_names_the_practice_hotline_or_the_empower_hotline(): void
    {
        $order = $this->makeOrder('complete');
        $order->user->practice->update(['uses_ehcp_hotline' => false, 'compliance_hotline_number' => '1-800-555-0100', 'compliance_hotline_email' => 'report@practice.test']);

        $text = $this->complianceManualTextFor($order);

        $this->assertStringContainsString('may call the hotline at 1-800-555-0100 or email report@practice.test.', $text);
        $this->assertStringContainsString('calling the hotline number 1-800-555-0100 or emailing report@practice.test.', $text);
        $this->assertStringNotContainsString(Practice::EMPOWER_HOTLINE_PHONE, $text);

        $order->user->practice->update(['uses_ehcp_hotline' => true]);
        $text = $this->complianceManualTextFor($order);

        $this->assertStringContainsString('may call the hotline at (877) 204-7634 or email empowerhcp@compliancehotline.com.', $text);
    }

    public function test_unanswered_officer_and_board_fields_show_a_labelled_blank(): void
    {
        $order = $this->makeOrder('complete');
        $order->user->practice->update([
            'compliance_officer_name' => null, 'compliance_officer_email' => null, 'compliance_officer_phone' => null,
            'compliance_governing_board_members' => null, 'compliance_committee_members' => null,
            'uses_ehcp_hotline' => false, 'compliance_hotline_number' => null, 'compliance_hotline_email' => null,
        ]);
        // The Practice Intake wizard flow (policy-driven), where these come from the Team screens.
        CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-01', 'title' => 'Oversight', 'requirements' => []]);

        $text = $this->complianceManualTextFor($order);

        $this->assertStringContainsString('Governing Board: [Governing Board Member or Owner Names]', $text);
        $this->assertStringContainsString('Compliance Officer: [Compliance Officer Name]', $text);
        $this->assertStringContainsString('[Compliance Officer Email]', $text);
        $this->assertStringContainsString('[Compliance Hotline Telephone]', $text);
        // The board resolution keeps its own fill-in line.
        $this->assertStringContainsString('VOTED: That ________________________ is appointed the Compliance Officer.', $text);
    }

    public function test_the_manual_carries_the_revised_policy_language_and_current_no_surprises_notice(): void
    {
        $text = $this->complianceManualText();

        $this->assertStringContainsString('Governing Board:', $text);
        $this->assertStringNotContainsString('Governing Body:', $text);
        $this->assertStringContainsString('Civil False Claims (False Claims Act, 31 U.S.C. §§ 3729 through 3733)', $text);
        $this->assertStringContainsString('The antikickback statute is a criminal prohibition', $text);
        $this->assertStringContainsString('Expiration Date: 12/31/2028', $text);
        $this->assertStringNotContainsString('Expiration Date: 05/31/2025', $text);
        $this->assertStringNotContainsString('Appendix C', $text);
        $this->assertStringNotContainsString('Compliance Code of Conduct', $text);
        $this->assertStringNotContainsString('he/she', $text);
        $this->assertStringNotContainsString('empowerhcp@compliancehotline.com', $text, 'the hotline comes from the practice, not hard-coded text');
    }

    private function complianceManualTextFor(Order $order): string
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->andReturn('%PDF-1.4 fake protected pdf');
        });

        GenerateComplianceDocument::dispatchSync($order->fresh(), DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)->where('document_type', DocumentType::ComplianceEthicsManual)->firstOrFail();
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($doc->docx_storage_path));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");

        return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)));
    }

    private function complianceManualText(string $slug = 'complete', array $answers = []): string
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder($slug);

        if ($answers !== []) {
            IntakeUpload::factory()->create([
                'intake_submission_id' => $order->intakeSubmission->id,
                'upload_type' => IntakeUploadType::ComplianceEthicsQuestionnaire,
                'ai_extraction_status' => AiExtractionStatus::Completed,
                'ai_extracted_data' => $answers,
            ]);
        }

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)->where('document_type', DocumentType::ComplianceEthicsManual)->firstOrFail();
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($doc->docx_storage_path));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");

        return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)));
    }

    public function test_the_board_resolution_names_the_compliance_officer_and_committee(): void
    {
        $text = $this->complianceManualText('complete', [
            'compliance_officer_name' => 'Dr. Jane Rivera',
            'compliance_committee_members' => 'Dr. Rivera (Chair); T. Lee (Billing)',
        ]);

        $this->assertStringContainsString('VOTED: That Dr. Jane Rivera is appointed the Compliance Officer.', $text);
        $this->assertStringContainsString('VOTED: That Dr. Jane Rivera shall be responsible for overseeing', $text);
        $this->assertStringContainsString('monitoring of the Program.  Dr. Jane Rivera is hereby authorized', $text);
        $this->assertStringNotContainsString('(List Name of Compliance Committee Members)', $text);
        $this->assertGreaterThanOrEqual(2, substr_count($text, 'Dr. Rivera (Chair); T. Lee (Billing)'));
    }

    public function test_the_board_resolution_keeps_its_blank_lines_when_the_intake_has_no_officer_or_committee(): void
    {
        $text = $this->complianceManualText();

        $this->assertStringContainsString('VOTED: That ________________________ is appointed the Compliance Officer.', $text);
        $this->assertStringContainsString('(List Name of Compliance Committee Members)', $text);
    }

    public function test_the_committee_charter_names_the_practice_without_the_template_placeholder_text(): void
    {
        $text = $this->complianceManualText();

        $this->assertStringNotContainsString(' NAME)', $text);
        $this->assertDoesNotMatchRegularExpression('/\(\S[^)]*NAME\)/', $text);
    }

    public function test_hipaa_business_associate_manual_merges_real_answers_and_produces_a_protected_pdf(): void
    {
        $this->assertQuestionnaireManualMergesRealAnswers(
            documentType: DocumentType::HipaaBusinessAssociateManual,
            uploadType: IntakeUploadType::HipaaBusinessAssociateQuestionnaire,
            extraAnswers: [
                'ba_officer_name' => 'Dr. Jane Rivera',
                'ba_officer_email' => 'jane.rivera@example.com',
                'ba_officer_phone' => '(555) 010-2200',
            ],
            questionPrefix: 'ba',
            questionCount: 46,
        );
    }

    public function test_hipaa_security_manual_merges_real_answers_and_produces_a_protected_pdf(): void
    {
        $this->assertQuestionnaireManualMergesRealAnswers(
            documentType: DocumentType::HipaaSecurityManual,
            uploadType: IntakeUploadType::HipaaSecurityQuestionnaire,
            extraAnswers: [
                'security_officer_name' => 'Dr. Jane Rivera',
                'security_officer_email' => 'jane.rivera@example.com',
                'security_officer_phone' => '(555) 010-2200',
            ],
            questionPrefix: 'sec',
            questionCount: 46,
        );
    }

    public function test_hipaa_privacy_policy_merges_real_answers_and_produces_a_protected_pdf(): void
    {
        $this->assertQuestionnaireManualMergesRealAnswers(
            documentType: DocumentType::HipaaPrivacyPolicy,
            uploadType: IntakeUploadType::HipaaPrivacyQuestionnaire,
            extraAnswers: [
                'privacy_officer_name' => 'Dr. Jane Rivera',
                'privacy_officer_email' => 'jane.rivera@example.com',
                'privacy_officer_phone' => '(555) 010-2200',
            ],
            questionPrefix: 'prv',
            questionCount: 38,
        );
    }

    /** @param array<string, string> $extraAnswers */
    private function assertQuestionnaireManualMergesRealAnswers(
        DocumentType $documentType,
        IntakeUploadType $uploadType,
        array $extraAnswers,
        string $questionPrefix,
        int $questionCount,
    ): void {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            // The PDF cover prints the Effective Date alongside the Date Created.
            $mock->shouldReceive('generate')->once()
                ->withArgs(fn ($html, $password, $manual) => $manual['effectiveDate'] === 'November 2026' && $manual['date'] === now()->format('F j, Y'))
                ->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder('complete');
        $submission = $order->intakeSubmission;

        $answers = $extraAnswers;
        for ($i = 1; $i <= $questionCount; $i++) {
            $answers[sprintf('%s_%02d_answer', $questionPrefix, $i)] = "Answer for question {$i}.";
        }

        IntakeUpload::factory()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => $uploadType,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => $answers,
        ]);

        GenerateComplianceDocument::dispatchSync($order, $documentType);

        $doc = GeneratedDocument::where('order_id', $order->id)
            ->where('document_type', $documentType)
            ->firstOrFail();

        $this->assertEquals(DocumentStatus::Completed, $doc->status);
        $this->assertNotNull($doc->docx_storage_path);
        $this->assertNotNull($doc->pdf_storage_path);
        $this->assertNotNull($doc->pdf_owner_password);
        Storage::disk('local')->assertExists($doc->docx_storage_path);
        Storage::disk('local')->assertExists($doc->pdf_storage_path);
        $this->assertSame('%PDF-1.4 fake protected pdf', Storage::disk('local')->get($doc->pdf_storage_path));

        $absoluteDocxPath = Storage::disk('local')->path($doc->docx_storage_path);
        $zip = new \ZipArchive;
        $zip->open($absoluteDocxPath);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('Answer for question 1.', $xml);
        $this->assertStringContainsString("Answer for question {$questionCount}.", $xml);
        $this->assertStringContainsString(reset($extraAnswers), $xml);
        $this->assertStringNotContainsString('Click or tap here to enter text.', $xml);
        $this->assertStringNotContainsString('COMPANY', $xml);
        $this->assertCoverShowsEffectiveAndCreatedDates($doc);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    /** Effective Date is the templates' regulatory revision (config/documents.php); Date Created is today. */
    private function assertCoverShowsEffectiveAndCreatedDates(GeneratedDocument $doc): void
    {
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($doc->docx_storage_path));
        $text = strip_tags($zip->getFromName('word/document.xml'));
        $zip->close();

        $this->assertStringContainsString('Effective Date: November 2026', $text);
        $this->assertStringContainsString('Date Created: '.now()->format('F j, Y'), $text);
        $this->assertStringNotContainsString('${effective_date}', $text);
        $this->assertStringNotContainsString('01/01/2014', $text);
    }

    public function test_every_hipaa_privacy_policy_is_effective_from_the_configured_date(): void
    {
        config(['documents.effective_date' => 'December 2027']);
        $template = new \ZipArchive;
        $this->assertSame(true, $template->open(base_path('storage/app/templates/hipaa_privacy_policy.docx')));
        $expectedDateCount = substr_count($template->getFromName('word/document.xml'), '${effective_date}');
        $template->close();

        $this->mock(CompliancePdfGenerator::class, fn ($mock) => $mock->shouldReceive('generate')->andReturn('%PDF-1.4'));
        $order = $this->makeOrder('complete');

        GenerateComplianceDocument::dispatchSync($order, DocumentType::HipaaPrivacyPolicy);

        $doc = GeneratedDocument::where('order_id', $order->id)->firstOrFail();
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($doc->docx_storage_path));
        $text = strip_tags($zip->getFromName('word/document.xml'));
        $zip->close();

        $this->assertSame($expectedDateCount, substr_count($text, 'December 2027'));
        $this->assertStringNotContainsString('04/01/2024', $text);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    public function test_compliance_ethics_manual_defaults_missing_answers_when_questionnaire_not_uploaded(): void
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake');
        });

        $order = $this->makeOrder('complete');

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)
            ->where('document_type', DocumentType::ComplianceEthicsManual)
            ->firstOrFail();

        $this->assertEquals(DocumentStatus::Completed, $doc->status);

        $absoluteDocxPath = Storage::disk('local')->path($doc->docx_storage_path);
        $zip = new \ZipArchive;
        $zip->open($absoluteDocxPath);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('[No response provided]', $xml);
        $this->assertStringNotContainsString('Click or tap here to enter text.', $xml);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    // ── Practice Intake wizard-driven manuals (policy/answer based) ──────────

    public function test_compliance_ethics_manual_merges_intake_answers_and_removes_unanswered_policy_sections(): void
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder('complete');
        $submission = $order->intakeSubmission;

        $order->user->practice->update([
            'compliance_officer_name' => 'Dr. Jane Rivera',
            'compliance_officer_email' => 'jane.rivera@example.com',
            'compliance_officer_phone' => '(555) 010-2200',
        ]);

        $section = IntakeSection::create(['key' => 'compliance_program', 'label' => 'Compliance program', 'sort_order' => 1]);
        $policyAnswered = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-01', 'title' => 'Oversight', 'requirements' => []]);
        $policyUnanswered = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-02', 'title' => 'Management', 'requirements' => []]);

        $questionAnswered = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 1, 'title' => 'Owner & board oversight']);
        $questionAnswered->policies()->attach($policyAnswered->id);
        $questionUnanswered = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 2, 'title' => "Management's role"]);
        $questionUnanswered->policies()->attach($policyUnanswered->id);

        $submission->intakeAnswers()->create([
            'intake_question_id' => $questionAnswered->id,
            'response' => 'The board reviews the compliance program every quarter.',
            'has_documented_process' => true,
            'answered_at' => now(),
        ]);
        $submission->intakeAnswers()->create([
            'intake_question_id' => $questionUnanswered->id,
            'response' => null,
            'has_documented_process' => false,
            'answered_at' => now(),
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)
            ->where('document_type', DocumentType::ComplianceEthicsManual)
            ->firstOrFail();
        $this->assertEquals(DocumentStatus::Completed, $doc->status);

        $absoluteDocxPath = Storage::disk('local')->path($doc->docx_storage_path);
        $zip = new \ZipArchive;
        $zip->open($absoluteDocxPath);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString('The board reviews the compliance program every quarter.', $xml);
        $this->assertStringContainsString('Dr. Jane Rivera', $xml);

        // The unanswered policy's whole section is gone — not left with placeholder text.
        $this->assertStringNotContainsString('cmp_02_block', $xml);
        $this->assertStringNotContainsString('cmp_02_answer', $xml);
        $this->assertStringNotContainsString('[No response provided]', $xml);

        // The answered section is just its heading and the practice's own words: no questionnaire
        // prompt or "Practice Workflow:" label, only an invisible CMP_01 bookmark on the answer.
        $text = html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)));
        $this->assertMatchesRegularExpression("/Governing Board Responsibilities Practice Specific Workflow Description\n+The board reviews the compliance program every quarter\\./", $text);
        $this->assertStringNotContainsString('Questionnaire CMP-', $text);
        $this->assertStringNotContainsString('Practice Workflow:', $text);
        $this->assertStringContainsString('w:name="CMP_01"', $xml);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    /**
     * Regression test: Settings::setOutputEscapingEnabled() is a process-wide static flag PhpWord
     * checks in two unrelated places — TemplateProcessor::setValue() (which needs it on, to safely
     * merge answers containing '&', '<' etc.) and the HTML Writer used to convert the merged docx
     * to HTML for the PDF (which must NOT have it on, since PhpWord's own docx reader already
     * carries characters like '&' forward in their escaped XML form for certain elements — leaving
     * escaping on for the HTML writer re-escapes that, turning "&" into the literal text "&amp;amp;"
     * in the final PDF). Left on past the merge step, the cover title ("Compliance & Ethics
     * Program", static text inside the template's cover text box) renders as literal "&amp;".
     */
    public function test_compliance_ethics_manual_cover_title_is_not_double_escaped(): void
    {
        $capturedTitle = null;
        $this->mock(CompliancePdfGenerator::class, function ($mock) use (&$capturedTitle) {
            $mock->shouldReceive('generate')
                ->once()
                ->withArgs(function ($html, $ownerPassword, $manual) use (&$capturedTitle) {
                    $capturedTitle = $manual['title'] ?? null;

                    return true;
                })
                ->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder('complete');

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $this->assertSame('Compliance & Ethics Program', $capturedTitle);
        $this->assertFalse(Settings::isOutputEscapingEnabled());

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    public function test_a_policy_fed_by_multiple_questions_concatenates_every_answered_response(): void
    {
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->once()->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder('complete');
        $submission = $order->intakeSubmission;

        $section = IntakeSection::create(['key' => 'compliance_program', 'label' => 'Compliance program', 'sort_order' => 1]);
        $sharedPolicy = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-05', 'title' => 'Staff sign-offs', 'requirements' => []]);

        $questionA = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 1, 'title' => 'Compliance & HIPAA training']);
        $questionA->policies()->attach($sharedPolicy->id);
        $questionB = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 2, 'title' => 'Reporting concerns']);
        $questionB->policies()->attach($sharedPolicy->id);

        $submission->intakeAnswers()->create([
            'intake_question_id' => $questionA->id,
            'response' => 'Staff complete annual HIPAA training.',
            'has_documented_process' => true,
            'answered_at' => now(),
        ]);
        $submission->intakeAnswers()->create([
            'intake_question_id' => $questionB->id,
            'response' => 'Concerns are reported to the compliance hotline.',
            'has_documented_process' => true,
            'answered_at' => now(),
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)
            ->where('document_type', DocumentType::ComplianceEthicsManual)
            ->firstOrFail();

        $absoluteDocxPath = Storage::disk('local')->path($doc->docx_storage_path);
        $zip = new \ZipArchive;
        $zip->open($absoluteDocxPath);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        // Both source questions' answers appear in the shared policy's merge field, each
        // labeled by its own question title, and the section is kept (not removed).
        $this->assertStringContainsString('Compliance &amp; HIPAA training', $xml);
        $this->assertStringContainsString('Staff complete annual HIPAA training.', $xml);
        $this->assertStringContainsString('Reporting concerns', $xml);
        $this->assertStringContainsString('Concerns are reported to the compliance hotline.', $xml);
        $this->assertStringNotContainsString('cmp_05_block', $xml);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    public function test_docx_only_document_fails_cleanly_when_template_is_missing(): void
    {
        $order = $this->makeOrder('complete');

        $templatePath = storage_path('app/templates/revenue_cycle_billing_manual.docx');
        $backupPath = $templatePath.'.bak';
        rename($templatePath, $backupPath);

        try {
            GenerateComplianceDocument::dispatchSync($order, DocumentType::RevenueCycleBillingManual);
        } finally {
            rename($backupPath, $templatePath);
        }

        $doc = GeneratedDocument::where('order_id', $order->id)->firstOrFail();

        $this->assertEquals(DocumentStatus::Failed, $doc->status);
        $this->assertNotNull($doc->failure_reason);
        $this->assertNull($doc->docx_storage_path);
    }

    // ── AI-polished client documents (upload for review) ────────────────────

    public function test_generates_a_pdf_only_polished_document_from_the_uploads_ai_html(): void
    {
        Storage::fake('local');
        $this->mockPdfGenerator();

        $order = $this->makeOrder();
        $upload = IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => ['html' => '<p>Polished content.</p>'],
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::PolishedClientDocument, null, $upload);

        $doc = GeneratedDocument::where('order_id', $order->id)->firstOrFail();

        $this->assertEquals(DocumentStatus::Completed, $doc->status);
        $this->assertSame($upload->id, $doc->intake_upload_id);
        $this->assertNotNull($doc->pdf_storage_path);
        $this->assertNull($doc->docx_storage_path);
        $this->assertNotNull($doc->pdf_owner_password);
        Storage::disk('local')->assertExists($doc->pdf_storage_path);
    }

    public function test_two_uploads_of_the_same_type_produce_two_distinct_generated_document_rows(): void
    {
        Storage::fake('local');
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->twice()->andReturn('%PDF-1.4 fake');
        });

        $order = $this->makeOrder();
        $uploadA = IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => ['html' => '<p>First.</p>'],
        ]);
        $uploadB = IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => ['html' => '<p>Second.</p>'],
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::PolishedClientDocument, null, $uploadA);
        GenerateComplianceDocument::dispatchSync($order, DocumentType::PolishedClientDocument, null, $uploadB);

        $this->assertDatabaseCount('generated_documents', 2);
        $this->assertDatabaseHas('generated_documents', ['intake_upload_id' => $uploadA->id]);
        $this->assertDatabaseHas('generated_documents', ['intake_upload_id' => $uploadB->id]);
    }

    public function test_regenerating_a_polished_document_reuses_its_existing_row_via_intake_upload_id(): void
    {
        Storage::fake('local');
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->twice()->andReturn('%PDF-1.4 fake');
        });

        $order = $this->makeOrder();
        $upload = IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => ['html' => '<p>Polished.</p>'],
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::PolishedClientDocument, null, $upload);
        GenerateComplianceDocument::dispatchSync($order, DocumentType::PolishedClientDocument, null, $upload);

        $this->assertDatabaseCount('generated_documents', 1);
    }

    public function test_polished_document_generation_fails_gracefully_when_source_upload_has_no_html_yet(): void
    {
        Storage::fake('local');

        $order = $this->makeOrder();
        $upload = IntakeUpload::factory()->create([
            'intake_submission_id' => $order->intakeSubmission->id,
            'upload_type' => IntakeUploadType::ClientDocumentForReview,
            'ai_extraction_status' => AiExtractionStatus::Pending,
            'ai_extracted_data' => null,
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::PolishedClientDocument, null, $upload);

        $doc = GeneratedDocument::where('order_id', $order->id)->firstOrFail();

        $this->assertEquals(DocumentStatus::Failed, $doc->status);
        $this->assertNotNull($doc->failure_reason);
        $this->assertNull($doc->pdf_storage_path);
    }

    // ── Manual-upload-only reports (SRA, Mini Audit, Exclusions Screening) ───

    /** These are prepared by Empower's compliance team and uploaded by an admin: the job must never
     *  call the AI, and must leave an existing document (and its uploaded file) exactly as it is. */
    public function test_manual_upload_only_reports_are_never_ai_generated(): void
    {
        Storage::fake('local');
        Http::fake();

        $order = $this->makeOrder();

        foreach ([DocumentType::SecurityRiskAssessment, DocumentType::CodingMiniAuditReport, DocumentType::ExclusionsScreeningReport] as $type) {
            $this->assertTrue($type->isManualUploadOnly());
            $this->assertFalse($type->isAiSynthesizedReport());

            $doc = GeneratedDocument::factory()->create([
                'order_id' => $order->id,
                'document_type' => $type,
                'status' => DocumentStatus::Pending,
                'custom_storage_path' => "private/compliance/{$order->id}/custom/{$type->value}.pdf",
                'custom_original_filename' => "{$type->value}.pdf",
                'delivery_source' => 'custom',
                'reviewed_at' => now(),
            ]);

            GenerateComplianceDocument::dispatchSync($order, $type);

            $fresh = $doc->fresh();
            $this->assertSame(DocumentStatus::Pending, $fresh->status);
            $this->assertNull($fresh->pdf_storage_path);
            $this->assertNotNull($fresh->reviewed_at);
            $this->assertSame("{$type->value}.pdf", $fresh->custom_original_filename);
        }

        Http::assertNothingSent();
    }

    // ── Failure handling ──────────────────────────────────────────────────

    public function test_marks_document_failed_when_view_not_found(): void
    {
        Storage::fake('local');
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->andThrow(new \RuntimeException('view not found'));
        });

        $order = $this->makeOrder();

        GenerateComplianceDocument::dispatchSync($order, DocumentType::EmployeeHandbookBasic);

        $this->assertDatabaseHas('generated_documents', [
            'order_id' => $order->id,
            'status' => DocumentStatus::Failed->value,
        ]);

        $doc = GeneratedDocument::where('order_id', $order->id)->first();
        $this->assertNotNull($doc->failure_reason);
    }

    // ── Manual History table ────────────────────────────────────────────────

    public function test_manual_history_row_is_stamped_new_on_first_generation_and_revision_on_regeneration(): void
    {
        Storage::fake('local');
        $this->mock(CompliancePdfGenerator::class, function ($mock) {
            $mock->shouldReceive('generate')->twice()->andReturn('%PDF-1.4 fake protected pdf');
        });

        $order = $this->makeOrder();
        $submission = $order->intakeSubmission;

        $answers = ['compliance_officer_name' => 'Dr. Jane Rivera'];
        for ($i = 1; $i <= 17; $i++) {
            $answers[sprintf('cmp_%02d_answer', $i)] = "Answer for question {$i}.";
        }

        IntakeUpload::factory()->create([
            'intake_submission_id' => $submission->id,
            'upload_type' => IntakeUploadType::ComplianceEthicsQuestionnaire,
            'ai_extraction_status' => AiExtractionStatus::Completed,
            'ai_extracted_data' => $answers,
        ]);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc = GeneratedDocument::where('order_id', $order->id)
            ->where('document_type', DocumentType::ComplianceEthicsManual)
            ->firstOrFail();

        $xml = $this->readDocxXml($doc->docx_storage_path);
        $this->assertStringContainsString('Initial policy generated.', $xml);
        $this->assertStringNotContainsString('Policy regenerated following an update.', $xml);

        GenerateComplianceDocument::dispatchSync($order, DocumentType::ComplianceEthicsManual);

        $doc->refresh();
        $xml = $this->readDocxXml($doc->docx_storage_path);
        $this->assertStringContainsString('Policy regenerated following an update.', $xml);
        $this->assertStringNotContainsString('Initial policy generated.', $xml);

        Storage::disk('local')->deleteDirectory("private/compliance/{$order->id}");
    }

    private function readDocxXml(string $storagePath): string
    {
        $zip = new \ZipArchive;
        $zip->open(Storage::disk('local')->path($storagePath));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }
}
