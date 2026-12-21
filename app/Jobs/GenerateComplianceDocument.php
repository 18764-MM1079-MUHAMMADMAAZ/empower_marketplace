<?php

namespace App\Jobs;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IntakeSubmissionStatus;
use App\Mail\ClientDocumentsApprovedMail;
use App\Models\ActivityLog;
use App\Models\AiUsageLog;
use App\Models\CompliancePolicy;
use App\Models\GeneratedDocument;
use App\Models\IntakeAnswer;
use App\Models\IntakeSection;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\OshaLocation;
use App\Models\Practice;
use App\Services\CompliancePdfGenerator;
use App\Support\ManualQuestionSets;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use ZipArchive;

class GenerateComplianceDocument implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** A second "regenerate" for the same document while one is queued or running is dropped, so two
     *  workers never write the same files at once. The lock frees itself after 10 minutes at most. */
    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return implode(':', [$this->order->id, $this->documentType->value, $this->oshaLocation?->id ?? 0, $this->intakeUpload?->id ?? 0]);
    }

    public function __construct(
        public readonly Order $order,
        public readonly DocumentType $documentType,
        public readonly ?OshaLocation $oshaLocation = null,
        public readonly ?IntakeUpload $intakeUpload = null,
    ) {}

    /**
     * Whether this document was already approved (and so already delivered to the client)
     * before this run — captured before the "revoke prior approval" step below overwrites it.
     * finalizeGeneration() uses this to tell an untouched document that's simply finishing late
     * apart from one that's being deliberately regenerated after already going out; only the
     * former is safe to auto-approve.
     */
    private bool $wasApprovedBeforeThisRun = false;

    /**
     * Called when the worker gives up on this job, including when it stops the job for running too
     * long (handle()'s own catch never runs then). Without it the document would say "Generating" for ever.
     */
    public function failed(?\Throwable $e): void
    {
        GeneratedDocument::where('order_id', $this->order->id)
            ->where('document_type', $this->documentType)
            ->where('osha_location_id', $this->oshaLocation?->id)
            ->where('intake_upload_id', $this->intakeUpload?->id)
            ->where('status', DocumentStatus::Generating)
            ->update(['status' => DocumentStatus::Failed, 'failure_reason' => 'Generating this document took too long, or the background job stopped. Please try again.']);
    }

    public function handle(CompliancePdfGenerator $pdfGenerator): void
    {
        // Uploaded by an admin, never generated. Nothing should dispatch these, but older
        // "regenerate" actions still can: leave the document (and any uploaded file) untouched.
        if ($this->documentType->isManualUploadOnly()) {
            return;
        }

        $doc = GeneratedDocument::firstOrCreateOnce(
            [
                'order_id' => $this->order->id,
                'document_type' => $this->documentType,
                'osha_location_id' => $this->oshaLocation?->id,
                'intake_upload_id' => $this->intakeUpload?->id,
            ],
            ['status' => DocumentStatus::Pending]
        );

        $this->wasApprovedBeforeThisRun = $doc->isApproved();

        // Revoke any prior admin approval — a (re)generated document must be reviewed again.
        $doc->update(['status' => DocumentStatus::Generating, 'reviewed_at' => null, 'reviewed_by' => null]);

        try {
            $viewData = $this->buildViewData();
            $basePath = 'private/compliance/'.$this->order->id;
            $slug = $this->documentType->value
                .($this->oshaLocation ? '_'.$this->oshaLocation->id : '')
                .($this->intakeUpload ? '_upload'.$this->intakeUpload->id : '');

            // An AI-polished 1:1 rendering of the client's own uploaded document — no merge
            // template involved, so this must be checked before the linked-questionnaire
            // branch below even though this type does have a linkedQuestionnaireType().
            if ($this->documentType->isPerUpload()) {
                $this->generateFromPolishedUpload($doc, $pdfGenerator, $basePath, $slug);

                return;
            }

            // A report AI synthesizes from the practice's own workflow answers, rather than
            // merging into a fixed template.
            if ($this->documentType->isAiSynthesizedReport()) {
                $this->generateAiSynthesizedReport($doc, $pdfGenerator, $basePath, $slug);

                return;
            }

            // A manual assembled from the client's own questionnaire answers — merge the
            // real answers into the template, then convert the result to a protected PDF.
            if ($this->documentType->linkedQuestionnaireType() !== null) {
                $this->generateFromQuestionnaireTemplate($doc, $pdfGenerator, $basePath, $slug, $viewData);

                return;
            }

            if ($this->documentType->isDocxOnly()) {
                $docxPath = $this->generateDocx($basePath, $slug, $viewData, $doc);

                if (! $docxPath) {
                    throw new \RuntimeException("Template not found for {$this->documentType->value}");
                }

                $this->finalizeGeneration($doc, [
                    'status' => DocumentStatus::Completed,
                    'pdf_storage_path' => null,
                    'docx_storage_path' => $docxPath,
                    'pdf_owner_password' => null,
                    'is_stale' => false,
                    'failure_reason' => null,
                    'generated_at' => now(),
                ]);

                return;
            }

            $html = view('documents.'.$this->documentType->value, $viewData)->render();

            $ownerPassword = Str::random(32);
            $pdfContent = $pdfGenerator->generate($html, $ownerPassword);

            $pdfPath = "{$basePath}/{$slug}.pdf";
            Storage::disk('local')->put($pdfPath, $pdfContent);

            $docxPath = $this->generateDocx($basePath, $slug, $viewData, $doc);

            $this->finalizeGeneration($doc, [
                'status' => DocumentStatus::Completed,
                'pdf_storage_path' => $pdfPath,
                'docx_storage_path' => $docxPath,
                'pdf_owner_password' => $ownerPassword,
                'is_stale' => false,
                'failure_reason' => null,
                'generated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('GenerateComplianceDocument failed', [
                'order_id' => $this->order->id,
                'document_type' => $this->documentType->value,
                'error' => $e->getMessage(),
            ]);

            $doc->update([
                'status' => DocumentStatus::Failed,
                'failure_reason' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Applies a successful generation result, then — only for a document completing for the
     * first time, never previously approved/delivered — if the submission was already approved
     * before it finished (e.g. it was still generating at approval time), immediately replays
     * that approval decision onto it. Approving a submission is meant to be a one-time decision
     * covering every document for the order (see SubmissionDetail::approve()), not just whichever
     * ones happened to be ready at that exact moment; without this, a late-finishing document is
     * stranded "Pending Review" forever, since the only approval action is hidden once the
     * submission itself is no longer awaiting review.
     *
     * A document that WAS already approved before this run (wasApprovedBeforeThisRun) is
     * deliberately excluded: that means it was already delivered and is now being regenerated,
     * which per the "revoke any prior admin approval" step above must go through a real human
     * re-review before going out again, submission status notwithstanding.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function finalizeGeneration(GeneratedDocument $doc, array $attributes): void
    {
        $doc->update($attributes);

        $submission = $this->order->intakeSubmission;

        if ($this->wasApprovedBeforeThisRun
            || ! $submission
            || $submission->status !== IntakeSubmissionStatus::Approved
            || ! $doc->canBeApproved()) {
            return;
        }

        $doc->update(['reviewed_at' => now(), 'reviewed_by' => $submission->reviewed_by, 'revoked_at' => null]);

        ActivityLog::record(
            'documents.approved',
            "{$doc->document_type->label()} for order #{$this->order->id} auto-approved after finishing generation (the submission was already approved).",
            user: $submission->reviewer,
            order: $this->order,
            subject: $doc,
        );

        try {
            Mail::to($this->order->user->email)->send(new ClientDocumentsApprovedMail($this->order, $doc->newCollection([$doc])));
        } catch (\Throwable $e) {
            Log::error('Failed to send the documents-ready email for an auto-approved document', [
                'order_id' => $this->order->id,
                'document_id' => $doc->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Renders the AI-polished HTML produced for this specific upload straight to a
     * protected PDF — no merge template exists for arbitrary client-uploaded content, so
     * unlike the questionnaire-linked manuals this document type is PDF-only.
     */
    private function generateFromPolishedUpload(
        GeneratedDocument $doc,
        CompliancePdfGenerator $pdfGenerator,
        string $basePath,
        string $slug,
    ): void {
        $upload = $this->intakeUpload ?? throw new \RuntimeException('Missing source upload for polished document.');

        $html = $upload->fresh()->ai_extracted_data['html'] ?? null;

        if (! $html) {
            throw new \RuntimeException('Source upload has no AI-polished content yet.');
        }

        $ownerPassword = Str::random(32);
        $pdfContent = $pdfGenerator->generate($html, $ownerPassword);

        $pdfPath = "{$basePath}/{$slug}.pdf";
        Storage::disk('local')->put($pdfPath, $pdfContent);

        $this->finalizeGeneration($doc, [
            'status' => DocumentStatus::Completed,
            'pdf_storage_path' => $pdfPath,
            'docx_storage_path' => null,
            'pdf_owner_password' => $ownerPassword,
            'is_stale' => false,
            'failure_reason' => null,
            'generated_at' => now(),
        ]);
    }

    /** Routes to the right AI-synthesis prompt for this document type and renders the result
     *  straight to a protected PDF (no merge template exists for it). */
    private function generateAiSynthesizedReport(
        GeneratedDocument $doc,
        CompliancePdfGenerator $pdfGenerator,
        string $basePath,
        string $slug,
    ): void {
        $html = match ($this->documentType) {
            DocumentType::TrainingPlanLmsEnrollment => $this->synthesizeTrainingPlanReport(),
            default => throw new \RuntimeException("No AI synthesis defined for {$this->documentType->value}"),
        };

        $ownerPassword = Str::random(32);
        $pdfContent = $pdfGenerator->generate($html, $ownerPassword);

        $pdfPath = "{$basePath}/{$slug}.pdf";
        Storage::disk('local')->put($pdfPath, $pdfContent);

        $this->finalizeGeneration($doc, [
            'status' => DocumentStatus::Completed,
            'pdf_storage_path' => $pdfPath,
            'docx_storage_path' => null,
            'pdf_owner_password' => $ownerPassword,
            'is_stale' => false,
            'failure_reason' => null,
            'generated_at' => now(),
        ]);
    }

    /**
     * Synthesizes the Professional tier's Training Plan & LMS Enrollment report from the
     * practice's own answer to the "Compliance & HIPAA training" workflow question — an actual
     * training plan (what's assigned, to whom, on what cadence) rather than a restatement of the
     * single answer.
     */
    private function synthesizeTrainingPlanReport(): string
    {
        $practice = $this->order->user->practice;
        $submission = $this->order->intakeSubmission;

        $question = IntakeSection::where('key', 'compliance_program')->first()
            ?->questions->firstWhere('title', 'Compliance & HIPAA training');
        $answer = $question ? $submission?->intakeAnswers()->where('intake_question_id', $question->id)->first() : null;

        $response = match (true) {
            $answer === null => 'Not yet answered.',
            (bool) $answer->has_documented_process => (string) $answer->response,
            default => 'No documented process — the policy default language applies.',
        };

        $prompt = <<<PROMPT
You are a healthcare compliance consultant producing a Training Plan & LMS Enrollment report as part of a practice's compliance review. Using ONLY the practice's own answer below, write the report as an HTML fragment (use <h2>, <h3>, <p>, <ul>/<li>, <table> — do not include <html>, <head> or <body> tags, and do not use markdown).

Structure the report with these sections:
<h2>Training Plan &amp; LMS Enrollment</h2>
<h3>Current Training Process</h3> — restate, in consulting language, what the practice described for how compliance, HIPAA privacy and security training is delivered and tracked.
<h3>Recommended Training Plan</h3> — a table with columns Course, Audience, Frequency, covering at minimum: HIPAA Privacy & Security Awareness, Compliance & Code of Conduct, and role-specific training where the practice's answer indicates extra training for certain staff.
<h3>LMS Enrollment</h3> — a short numbered list of next steps to enroll staff in Empower's learning management system (LMS) and track completion, based on what the practice described (or, if nothing was described, as a fresh setup).

Rules:
- Base every statement strictly on the practice's own answer below. Do not invent systems, vendors, dates, or figures not present in it.
- Where the answer is "Not yet answered" or says there is no documented process, treat the whole report as a fresh training plan recommendation rather than a description of an existing one.
- Practice name: {$practice?->name}. Specialty: {$practice?->specialty}.

Practice's answer to "How is compliance, HIPAA privacy and security training delivered and tracked?":
{$response}
PROMPT;

        return $this->callOpenAiForHtmlReport($prompt, 'training_plan_lms_enrollment');
    }

    private function callOpenAiForHtmlReport(string $prompt, string $usagePurpose): string
    {
        $response = Http::withToken(config('services.openai.key'))->timeout(180)->post(
            'https://api.openai.com/v1/chat/completions',
            [
                'model' => config('services.openai.model'),
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ]
        );

        AiUsageLog::record(
            purpose: $usagePurpose,
            success: $response->successful(),
            model: $response->json('model'),
            promptTokens: $response->json('usage.prompt_tokens'),
            completionTokens: $response->json('usage.completion_tokens'),
            totalTokens: $response->json('usage.total_tokens'),
            message: $response->failed() ? 'OpenAI API error: '.$response->status() : null,
        );

        if ($response->failed()) {
            throw new \RuntimeException('OpenAI API error: '.$response->status());
        }

        $html = trim((string) $response->json('choices.0.message.content', ''));

        if ($html === '') {
            throw new \RuntimeException('OpenAI returned an empty report.');
        }

        return $html;
    }

    /** @param array<string, mixed> $viewData */
    private function generateFromQuestionnaireTemplate(
        GeneratedDocument $doc,
        CompliancePdfGenerator $pdfGenerator,
        string $basePath,
        string $slug,
        array $viewData,
    ): void {
        $docxPath = $this->generateDocx($basePath, $slug, $viewData, $doc);

        if (! $docxPath) {
            throw new \RuntimeException("Template not found for {$this->documentType->value}");
        }

        $html = $this->convertDocxToHtml($docxPath);

        $schema = ManualQuestionSets::forDocumentType($this->documentType);
        $officer = $this->resolveOfficerInfo($schema, $viewData['aiData'], $viewData['practice']);

        $ownerPassword = Str::random(32);
        $pdfContent = $pdfGenerator->generate($html, $ownerPassword, [
            'title' => $this->extractCoverTitle($html) ?? $this->documentType->label(),
            'logoPath' => $this->resolvePracticeLogoPath($viewData['practice']),
            'officerLabel' => $this->officerLabel(),
            'officerName' => $officer['name'],
            'officerEmail' => $officer['email'],
            'officerPhone' => $officer['phone'],
            'date' => $viewData['generatedAt']->format('F j, Y'),
            'effectiveDate' => (string) config('documents.effective_date'),
        ]);

        $pdfPath = "{$basePath}/{$slug}.pdf";
        Storage::disk('local')->put($pdfPath, $pdfContent);

        $this->finalizeGeneration($doc, [
            'status' => DocumentStatus::Completed,
            'pdf_storage_path' => $pdfPath,
            'docx_storage_path' => $docxPath,
            'pdf_owner_password' => $ownerPassword,
            'is_stale' => false,
            'failure_reason' => null,
            'generated_at' => now(),
        ]);
    }

    private function convertDocxToHtml(string $docxPath): string
    {
        // Converting a large, heavily-formatted manual to HTML and then parsing that HTML's
        // CSS in TCPDF comfortably exceeds PHP's default 128M CLI/worker memory limit.
        if ((int) ini_get('memory_limit') !== -1 && $this->parseMemoryLimit(ini_get('memory_limit')) < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }

        $absoluteDocxPath = Storage::disk('local')->path($docxPath);
        $phpWord = IOFactory::load($absoluteDocxPath);
        $writer = IOFactory::createWriter($phpWord, 'HTML');

        $tempHtmlPath = tempnam(sys_get_temp_dir(), 'compliance_doc_').'.html';

        try {
            $writer->save($tempHtmlPath);

            return (string) file_get_contents($tempHtmlPath);
        } finally {
            if (file_exists($tempHtmlPath)) {
                unlink($tempHtmlPath);
            }
        }
    }

    private function parseMemoryLimit(string $limit): int
    {
        $unit = strtolower(substr($limit, -1));
        $value = (int) $limit;

        return match ($unit) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    /** @return array<string, mixed> */
    private function buildViewData(): array
    {
        $order = $this->order->load([
            'package', 'user.practice',
            'intakeSubmission.intakeUploads',
            'intakeSubmission.intakeAnswers.question.policies',
        ]);
        $practice = $order->user->practice;
        $submission = $order->intakeSubmission;

        $aiData = [];
        if ($submission) {
            foreach ($submission->intakeUploads as $upload) {
                if ($upload->ai_extracted_data) {
                    $aiData = array_merge($aiData, $upload->ai_extracted_data);
                }
            }
        }

        return [
            'practice' => $practice,
            'order' => $order,
            'handbookAnswers' => $submission?->handbook_answers ?? [],
            'aiData' => $aiData,
            'intakeAnswers' => $submission?->intakeAnswers ?? collect(),
            'oshaLocation' => $this->oshaLocation,
            'documentType' => $this->documentType,
            'generatedAt' => now(),
        ];
    }

    /** @param array<string, mixed> $viewData */
    private function generateDocx(string $basePath, string $slug, array $viewData, GeneratedDocument $doc): ?string
    {
        $templatePath = storage_path("app/templates/{$this->documentType->value}.docx");

        if (! file_exists($templatePath)) {
            return null;
        }

        $docxPath = "{$basePath}/{$slug}.docx";
        $absoluteOutput = Storage::disk('local')->path($docxPath);

        $dir = dirname($absoluteOutput);
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $practice = $viewData['practice'];

        // PhpWord's TemplateProcessor::setValue() does NOT XML-escape replacement text unless
        // this is explicitly enabled — without it, a practice's own answer containing '&', '<',
        // or '>' (e.g. "Smith & Jones Family Practice") corrupts the merged document's XML.
        Settings::setOutputEscapingEnabled(true);
        $processor = new TemplateProcessor($templatePath);

        $values = [
            'practice_name' => $practice?->name ?? '',
            'practice_address' => $practice?->address ?? '',
            'specialty' => $practice?->specialty ?? '',
            'provider_count' => (string) ($practice?->billable_providers_count ?? ''),
            'package_name' => $viewData['order']->package?->name ?? '',
            // Date Created: the day this client's copy is made. Effective Date: the regulatory
            // revision of the templates themselves (config/documents.php), the same on every copy.
            'date' => $viewData['generatedAt']->format('F j, Y'),
            'effective_date' => (string) config('documents.effective_date'),
            'osha_location_name' => $viewData['oshaLocation']?->name ?? '',
            'manual_history_change_type' => $doc->wasRecentlyCreated ? 'New' : 'Revision',
            'manual_history_description' => $doc->wasRecentlyCreated
                ? 'Initial policy generated.'
                : 'Policy regenerated following an update.',
            // Every questionnaire-linked manual's cover/Section 1 fields — harmless no-ops via
            // setValues() for whichever ones a given template doesn't actually declare.
            'compliance_officer_name' => $practice?->compliance_officer_name ?? '',
            'compliance_officer_email' => $practice?->compliance_officer_email ?? '',
            'compliance_officer_phone' => $practice?->compliance_officer_phone ?? '',
            'privacy_officer_name' => $practice?->hipaa_privacy_officer_name ?? '',
            'privacy_officer_email' => $practice?->hipaa_privacy_officer_email ?? '',
            'privacy_officer_phone' => $practice?->hipaa_privacy_officer_phone ?? '',
            'security_officer_name' => $practice?->hipaa_security_officer_name ?? '',
            'security_officer_email' => $practice?->hipaa_security_officer_email ?? '',
            'security_officer_phone' => $practice?->hipaa_security_officer_phone ?? '',
            'compliance_committee_members' => $this->formatMembers($practice?->compliance_committee_members),
            'governing_body' => $this->formatMembers($practice?->compliance_governing_board_members),
            ...$this->hotlineValues($practice),
        ];

        $policies = CompliancePolicy::where('manual', $this->documentType->value)->get();
        $blocksToRemove = [];

        if ($policies->isNotEmpty()) {
            [$policyValues, $blocksToRemove] = $this->buildPolicyMergeValues($policies, $viewData['intakeAnswers']);
            $values = array_merge($values, $policyValues);
        } else {
            $schema = ManualQuestionSets::forDocumentType($this->documentType);

            if ($schema !== null) {
                $aiData = $viewData['aiData'];

                foreach (ManualQuestionSets::mergeFieldNames($schema) as $field) {
                    $values[$field] = (string) ($aiData[$field] ?? '[No response provided]');
                }
            }
        }

        // The board resolution's fill-in blanks: the real answer when there is one, otherwise the
        // template's own blank line / prompt, so a copy filled in by hand still works.
        $answered = fn (string $key) => ($values[$key] ?? '') !== '' && $values[$key] !== '[No response provided]';
        $values['compliance_officer_name_line'] = $answered('compliance_officer_name') ? $values['compliance_officer_name'] : '________________________';
        $values['compliance_committee_members_line'] = $answered('compliance_committee_members') ? $values['compliance_committee_members'] : '(List Name of Compliance Committee Members)';

        // The Compliance Committee Identification form's member table: one row per member (when
        // the template has it), padded with blank rows for the practice to fill in by hand.
        if (in_array('committee_member_name', $processor->getVariables(), true)) {
            $processor->cloneRowAndSetValues('committee_member_name', $this->committeeRows($practice, $answered('compliance_committee_members') ? $values['compliance_committee_members'] : ''));
        }

        // Fields the practice hasn't filled in yet show a labelled blank, not an empty line.
        foreach ([
            'governing_body' => '[Governing Board Member or Owner Names]',
            'compliance_officer_name' => '[Compliance Officer Name]',
            'compliance_officer_email' => '[Compliance Officer Email]',
            'compliance_officer_phone' => '[Compliance Officer Telephone]',
            'compliance_committee_members' => '[Compliance Committee Member Names and Titles]',
            'privacy_officer_name' => '[Privacy Officer Name]',
            'privacy_officer_email' => '[Privacy Officer Email]',
            'privacy_officer_phone' => '[Privacy Officer Telephone]',
            'security_officer_name' => '[Security Officer Name]',
            'security_officer_email' => '[Security Officer Email]',
            'security_officer_phone' => '[Security Officer Telephone]',
        ] as $key => $blank) {
            if (($values[$key] ?? '') === '') {
                $values[$key] = $blank;
            }
        }

        $processor->setValues($values);
        $this->setPracticeLogo($processor, $practice);
        $processor->saveAs($absoluteOutput);

        // Settings::setOutputEscapingEnabled() is a process-wide static flag, not scoped to this
        // TemplateProcessor instance — left on, it also makes PhpWord's HTML Writer (used right
        // after this by convertDocxToHtml()) run its own htmlspecialchars() pass over text that,
        // for shape/textbox content in particular, PhpWord already carries forward in its raw
        // escaped XML form — doubly-escaping "&", "'", "<", ">" into visible "&amp;amp;" etc. in
        // the final PDF. Only the merge above needed escaping enabled, so it's turned back off
        // the moment that merge is done.
        Settings::setOutputEscapingEnabled(false);

        if ($blocksToRemove !== []) {
            $this->removeUnansweredPolicyBlocks($absoluteOutput, $blocksToRemove);
        }

        return $docxPath;
    }

    /**
     * The compliance hotline the manual tells staff to use: Empower's shared hotline when the
     * practice chose it, otherwise the practice's own number/email, otherwise a labelled blank.
     *
     * @return array{compliance_hotline_phone: string, compliance_hotline_email: string}
     */
    private function hotlineValues(?Practice $practice): array
    {
        if ($practice?->uses_ehcp_hotline) {
            return [
                'compliance_hotline_phone' => Practice::EMPOWER_HOTLINE_PHONE,
                'compliance_hotline_email' => Practice::EMPOWER_HOTLINE_EMAIL,
            ];
        }

        return [
            'compliance_hotline_phone' => trim((string) $practice?->compliance_hotline_number) ?: '[Compliance Hotline Telephone]',
            'compliance_hotline_email' => trim((string) $practice?->compliance_hotline_email) ?: '[Compliance Hotline Email]',
        ];
    }

    /**
     * Rows for the Compliance Committee Identification form's Name / Title / Department table:
     * the practice's committee members, or (for older questionnaire uploads) the "Name (Title); …"
     * answer split apart, padded to at least six rows.
     *
     * @return array<int, array{committee_member_name: string, committee_member_title: string, committee_member_department: string}>
     */
    private function committeeRows(?Practice $practice, string $fallback): array
    {
        $members = collect($practice?->compliance_committee_members ?? [])
            ->filter(fn ($m) => trim($m['name'] ?? '') !== '')
            ->map(fn ($m) => ['name' => trim($m['name']), 'title' => trim($m['title'] ?? '')]);

        if ($members->isEmpty() && trim($fallback) !== '') {
            $members = collect(preg_split('/\s*;\s*/', trim($fallback)))
                ->filter()
                ->map(fn ($entry) => preg_match('/^(.*?)\s*\(([^)]*)\)$/', $entry, $m)
                    ? ['name' => $m[1], 'title' => $m[2]]
                    : ['name' => $entry, 'title' => '']);
        }

        $rows = $members->values()->map(fn ($m) => [
            'committee_member_name' => $m['name'],
            'committee_member_title' => $m['title'],
            'committee_member_department' => '',
        ])->all();

        while (count($rows) < 6) {
            $rows[] = ['committee_member_name' => '', 'committee_member_title' => '', 'committee_member_department' => ''];
        }

        return $rows;
    }

    /** @param array<int, array{name: string, title: string}>|null $members */
    private function formatMembers(?array $members): string
    {
        if (empty($members)) {
            return '';
        }

        return collect($members)
            ->filter(fn ($m) => trim($m['name'] ?? '') !== '')
            ->map(fn ($m) => trim($m['title'] ?? '') !== '' ? "{$m['name']} ({$m['title']})" : $m['name'])
            ->implode('; ');
    }

    /**
     * Builds the merge-field values for every policy this manual covers, and names the
     * cloneBlock-style markers (see InsertPolicyBlockMarkers) of every policy with no real
     * answer — those whole "Practice Specific Workflow Description" sections get physically
     * removed from the saved docx by removeUnansweredPolicyBlocks() rather than left showing
     * placeholder text. A policy fed by more than one wizard question (e.g. PRV-36) gets every
     * non-empty answer concatenated, each labeled by its source question.
     *
     * @param  Collection<int, CompliancePolicy>  $policies
     * @param  Collection<int, IntakeAnswer>  $answers
     * @return array{0: array<string, string>, 1: array<int, string>}
     */
    private function buildPolicyMergeValues(Collection $policies, Collection $answers): array
    {
        $entriesByPolicyId = [];

        foreach ($answers as $answer) {
            if (! $answer->has_documented_process || trim((string) $answer->response) === '') {
                continue;
            }

            foreach ($answer->question->policies as $policy) {
                $entriesByPolicyId[$policy->id][] = [
                    'title' => $answer->question->title,
                    'response' => $answer->response,
                ];
            }
        }

        $values = [];
        $blocksToRemove = [];

        foreach ($policies as $policy) {
            [$prefix, $number] = $policy->mergeFieldParts();
            $entries = $entriesByPolicyId[$policy->id] ?? [];

            if ($entries === []) {
                $blocksToRemove[] = "{$prefix}_{$number}_block";

                continue;
            }

            $values["{$prefix}_{$number}_answer"] = count($entries) > 1
                ? collect($entries)->map(fn ($e) => "{$e['title']}: {$e['response']}")->implode("\n\n")
                : $entries[0]['response'];

            // The block markers themselves are never removed for an answered policy (its
            // section is kept), but they still need a value — otherwise setValues() leaves
            // their literal "${cmp_01_block}" macro text sitting in the output.
            $values["{$prefix}_{$number}_block"] = '';
            $values["/{$prefix}_{$number}_block"] = '';
        }

        return [$values, $blocksToRemove];
    }

    /**
     * Physically deletes each unanswered policy's whole "Practice Specific Workflow
     * Description" section — the paragraphs between (and including) its
     * ${prefix_nn_block}/${/prefix_nn_block} markers — directly in the saved docx's XML.
     *
     * Deliberately not PhpWord's TemplateProcessor::cloneBlock(): its block regex hits PHP's
     * pcre.backtrack_limit against a document this size (confirmed empirically — see
     * InsertPolicyBlockMarkers, which inserted these same markers and documents the same
     * finding). A template that hasn't been migrated with these markers yet (e.g. the
     * business-associate manual, out of scope for now) simply has no matching markers, so this
     * is a safe no-op for it.
     *
     * @param  array<int, string>  $blockNames
     */
    private function removeUnansweredPolicyBlocks(string $absoluteDocxPath, array $blockNames): void
    {
        $zip = new ZipArchive;
        $zip->open($absoluteDocxPath);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        foreach ($blockNames as $blockName) {
            $startMarker = '<w:p><w:r><w:t>${'.$blockName.'}</w:t></w:r></w:p>';
            $endMarker = '<w:p><w:r><w:t>${/'.$blockName.'}</w:t></w:r></w:p>';

            $startPos = strpos($xml, $startMarker);
            $endPos = strpos($xml, $endMarker);

            if ($startPos === false || $endPos === false) {
                continue;
            }

            $removeLength = ($endPos + strlen($endMarker)) - $startPos;
            $xml = substr_replace($xml, '', $startPos, $removeLength);
        }

        $zip = new ZipArchive;
        $zip->open($absoluteDocxPath);
        $zip->deleteName('word/document.xml');
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
    }

    /**
     * Swaps the ${practice_logo} macro (present only on the questionnaire-linked
     * manual covers) for the practice's uploaded logo. PhpWord can only embed
     * raster formats it can read dimensions from (png/jpg/gif) — an uploaded
     * SVG, or no logo at all, leaves the macro blank rather than broken.
     */
    private function setPracticeLogo(TemplateProcessor $processor, ?Practice $practice): void
    {
        $logoPath = $this->resolvePracticeLogoPath($practice);

        if ($logoPath === null) {
            $processor->setValue('practice_logo', '');

            return;
        }

        $processor->setImageValue('practice_logo', [
            'path' => $logoPath,
            'width' => 200,
            'height' => 200,
            'ratio' => true,
        ]);
    }

    /**
     * The manual's own cover-page title (e.g. "Compliance & Ethics Program"), used
     * as the running header text so it matches the source template verbatim rather
     * than our internal DocumentType label wording.
     */
    private function extractCoverTitle(string $html): ?string
    {
        if (! preg_match('/<span style="font-size: 12pt;">(.*?)<\/span>/s', $html, $matches)) {
            return null;
        }

        $title = trim(html_entity_decode(strip_tags($matches[1]), ENT_QUOTES));

        return $title !== '' ? $title : null;
    }

    /** Absolute path to the practice's uploaded logo, or null if there isn't one usable. */
    private function resolvePracticeLogoPath(?Practice $practice): ?string
    {
        $logoPath = $practice?->logo_path
            ? Storage::disk('public')->path($practice->logo_path)
            : null;

        if (! $logoPath || ! file_exists($logoPath) || strtolower(pathinfo($logoPath, PATHINFO_EXTENSION)) === 'svg') {
            return null;
        }

        return $logoPath;
    }

    /** The cover page's officer role label, matching each template's own wording exactly. */
    private function officerLabel(): string
    {
        return match ($this->documentType) {
            DocumentType::ComplianceEthicsManual => 'Compliance Officer',
            DocumentType::HipaaSecurityManual => 'Security Officer',
            DocumentType::HipaaPrivacyPolicy => 'Privacy Officer',
            default => 'Officer',
        };
    }

    /**
     * Prefers the practice's own officer contact fields (captured on the Practice Intake
     * wizard's Team screen) — falls back to the AI-extracted questionnaire schema only for
     * manuals not yet on that flow (the business-associate manual).
     *
     * @param  array{prefix: string, count: int, extra_fields: array<string, string>}|null  $schema
     * @param  array<string, mixed>  $aiData
     * @return array{name: string, email: string, phone: string}
     */
    private function resolveOfficerInfo(?array $schema, array $aiData, ?Practice $practice): array
    {
        $fromPractice = match ($this->documentType) {
            DocumentType::ComplianceEthicsManual => [
                'name' => $practice?->compliance_officer_name,
                'email' => $practice?->compliance_officer_email,
                'phone' => $practice?->compliance_officer_phone,
            ],
            DocumentType::HipaaPrivacyPolicy => [
                'name' => $practice?->hipaa_privacy_officer_name,
                'email' => $practice?->hipaa_privacy_officer_email,
                'phone' => $practice?->hipaa_privacy_officer_phone,
            ],
            DocumentType::HipaaSecurityManual => [
                'name' => $practice?->hipaa_security_officer_name,
                'email' => $practice?->hipaa_security_officer_email,
                'phone' => $practice?->hipaa_security_officer_phone,
            ],
            default => null,
        };

        if ($fromPractice !== null && filled($fromPractice['name'])) {
            return [
                'name' => (string) $fromPractice['name'],
                'email' => (string) $fromPractice['email'],
                'phone' => (string) $fromPractice['phone'],
            ];
        }

        if ($schema === null) {
            return ['name' => '', 'email' => '', 'phone' => ''];
        }

        $find = function (string $suffix) use ($schema, $aiData): string {
            foreach (array_keys($schema['extra_fields']) as $key) {
                if (str_ends_with($key, $suffix)) {
                    return (string) ($aiData[$key] ?? '[No response provided]');
                }
            }

            return '';
        };

        return [
            'name' => $find('_officer_name'),
            'email' => $find('_officer_email'),
            'phone' => $find('_officer_phone'),
        ];
    }
}
