<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\IntakeUploadType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\NewSpecialistCallRequestMail;
use App\Models\CompliancePolicy;
use App\Models\IntakeQuestion;
use App\Models\IntakeSection;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\SpecialistCallSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class PracticeIntakeWizardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    /** Two sections, three questions total — enough to exercise ordering, skip, and completion
     *  without depending on the full 66-question production seed. */
    private function seedWorkflowQuestions(): void
    {
        $policyA = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-01', 'title' => 'Oversight', 'requirements' => ['bullets' => ['Names who oversees the program.']]]);
        $policyB = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-02', 'title' => 'Management', 'requirements' => ['bullets' => ['Names who supervises staff.']]]);
        $policyC = CompliancePolicy::create(['manual' => 'hipaa_security_manual', 'code' => 'SEC-01', 'title' => 'Access control', 'requirements' => ['bullets' => ['Describes access review cadence.']]]);

        $sectionOne = IntakeSection::create(['key' => 'compliance_program', 'label' => 'Compliance program', 'sort_order' => 1]);
        $sectionTwo = IntakeSection::create(['key' => 'security', 'label' => 'Security', 'sort_order' => 2]);

        $q1 = IntakeQuestion::create(['intake_section_id' => $sectionOne->id, 'sort_order' => 1, 'title' => 'Owner & board oversight']);
        $q1->policies()->attach($policyA->id);

        $q2 = IntakeQuestion::create(['intake_section_id' => $sectionOne->id, 'sort_order' => 2, 'title' => "Management's role"]);
        $q2->policies()->attach($policyB->id);

        $q3 = IntakeQuestion::create(['intake_section_id' => $sectionTwo->id, 'sort_order' => 1, 'title' => 'Access control policy']);
        $q3->policies()->attach($policyC->id);
    }

    /** A small gate-aware fixture — enough to exercise the services checklist, section gates,
     *  the Compliance Committee skip and IT-vendor consolidation, without seeding the full real
     *  66-question/101-policy production data. */
    private function seedGatedQuestions(): array
    {
        $policyCommittee = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-04', 'title' => 'Compliance Committee', 'requirements' => []]);
        $policyLab = CompliancePolicy::create(['manual' => 'compliance_ethics_manual', 'code' => 'CMP-11', 'title' => 'Medical necessity', 'requirements' => []]);
        $policyPasswords = CompliancePolicy::create(['manual' => 'hipaa_security_manual', 'code' => 'SEC-17', 'title' => 'Passwords', 'requirements' => []]);
        $policyFirewall = CompliancePolicy::create(['manual' => 'hipaa_security_manual', 'code' => 'SEC-33', 'title' => 'Firewall', 'requirements' => []]);

        $sectionCompliance = IntakeSection::create(['key' => 'compliance_program', 'label' => 'Compliance program', 'sort_order' => 1]);
        $sectionSecurity = IntakeSection::create(['key' => 'security_systems_network', 'label' => 'Security: systems & network', 'sort_order' => 2]);

        $committeeQuestion = IntakeQuestion::create(['intake_section_id' => $sectionCompliance->id, 'sort_order' => 1, 'title' => 'Compliance Committee', 'requires_compliance_committee' => true]);
        $committeeQuestion->policies()->attach($policyCommittee->id);

        $labQuestion = IntakeQuestion::create(['intake_section_id' => $sectionCompliance->id, 'sort_order' => 2, 'title' => 'Medical necessity', 'service_key' => 'lab']);
        $labQuestion->policies()->attach($policyLab->id);

        $passwordsQuestion = IntakeQuestion::create(['intake_section_id' => $sectionSecurity->id, 'sort_order' => 1, 'title' => 'Passwords', 'is_it_managed_topic' => true]);
        $passwordsQuestion->policies()->attach($policyPasswords->id);

        $firewallQuestion = IntakeQuestion::create(['intake_section_id' => $sectionSecurity->id, 'sort_order' => 2, 'title' => 'Firewall', 'is_it_managed_topic' => true]);
        $firewallQuestion->policies()->attach($policyFirewall->id);

        return compact('sectionCompliance', 'sectionSecurity', 'committeeQuestion', 'labQuestion', 'passwordsQuestion', 'firewallQuestion');
    }

    public function test_services_screen_requires_a_choice_before_continuing(): void
    {
        $this->seedGatedQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'services')
            ->call('continueFromServices')
            ->assertHasErrors(['services']);
    }

    public function test_select_all_services_can_be_toggled_off_without_marking_none(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'services')
            ->call('toggleAllServices');

        $this->assertTrue($component->instance()->allServicesSelected);
        $this->assertCount(12, $component->instance()->selectedServices);

        $component->call('toggleAllServices');

        $this->assertFalse($component->instance()->allServicesSelected);
        $this->assertSame([], $component->instance()->selectedServices);
        $this->assertNull($component->instance()->currentSubmission->wizard_selected_services);
    }

    public function test_select_all_services_label_switches_to_deselect_all_when_all_are_selected(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'services')
            ->call('toggleAllServices')
            ->assertSee('Deselect all');
    }

    public function test_unchecking_a_service_excludes_its_mapped_question_from_the_gate(): void
    {
        $fixture = $this->seedGatedQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'services')
            ->call('setServicesNone')
            ->call('continueFromServices');

        $topics = $component->instance()->gateTopicsForSection($fixture['sectionCompliance']->fresh());
        $this->assertFalse($topics->contains('id', $fixture['labQuestion']->id));

        $component->call('toggleService', 'lab');
        $topicsAfter = $component->instance()->gateTopicsForSection($fixture['sectionCompliance']->fresh());
        $this->assertTrue($topicsAfter->contains('id', $fixture['labQuestion']->id));
    }

    public function test_compliance_committee_question_is_skipped_without_a_committee(): void
    {
        $fixture = $this->seedGatedQuestions();
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id, 'committee_none' => true]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]]);

        $topics = $component->instance()->gateTopicsForSection($fixture['sectionCompliance']->fresh());
        $this->assertFalse($topics->contains('id', $fixture['committeeQuestion']->id));

        $practice->update(['committee_none' => false]);
        $user->unsetRelation('practice');
        unset($component->instance()->practice, $component->instance()->hasNoCommittee);
        $topicsWithCommittee = $component->instance()->gateTopicsForSection($fixture['sectionCompliance']->fresh());
        $this->assertTrue($topicsWithCommittee->contains('id', $fixture['committeeQuestion']->id));
    }

    public function test_it_managed_questions_combine_into_one_question_when_outsourced(): void
    {
        $fixture = $this->seedGatedQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'it_mode' => 'vendor', 'it_vendor_name' => 'Acme IT']);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('setServicesNone')
            ->call('continueFromServices')
            ->call('chooseGateMode', $fixture['sectionCompliance']->id, 'none');

        $securityTopics = $component->instance()->gateTopicsForSection($fixture['sectionSecurity']->fresh());
        $this->assertFalse($securityTopics->contains('id', $fixture['passwordsQuestion']->id));
        $this->assertFalse($securityTopics->contains('id', $fixture['firewallQuestion']->id));
        $combo = $securityTopics->firstWhere('id', -1);
        $this->assertNotNull($combo);
        $this->assertStringContainsString('Acme IT', $combo->prompt_summary);

        $component->call('chooseGateMode', $fixture['sectionSecurity']->id, 'some')
            ->call('toggleGateTopic', $fixture['sectionSecurity']->id, -1)
            ->call('continueFromGate', $fixture['sectionSecurity']->id)
            ->assertSet('currentQuestionId', -1)
            ->set('currentResponse', 'Acme IT patches and firewalls everything monthly.')
            ->call('chooseDocumentedProcess')
            ->call('saveCurrentAnswer');

        $this->assertDatabaseHas('intake_answers', [
            'intake_question_id' => $fixture['passwordsQuestion']->id,
            'response' => 'Acme IT patches and firewalls everything monthly.',
        ]);
        $this->assertDatabaseHas('intake_answers', [
            'intake_question_id' => $fixture['firewallQuestion']->id,
            'response' => 'Acme IT patches and firewalls everything monthly.',
        ]);
    }

    public function test_skip_for_now_on_a_gate_screen_defers_it_until_everything_else_is_resolved(): void
    {
        $fixture = $this->seedGatedQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('setServicesNone')
            ->call('continueFromServices')
            ->assertSet('currentGateSectionId', $fixture['sectionCompliance']->id)
            ->assertSee('x-on:keydown.window=', false)
            ->assertSee('$wire.chooseGateMode', false)
            ->assertSee('$wire.continueFromGate', false);

        // Skip for now leaves the gate unresolved (the draft, if any, is untouched) and moves on
        // to the next section instead — it must not fall back to "apply the policy defaults".
        $component->call('skipCurrentGate', $fixture['sectionCompliance']->id)
            ->assertSet('currentGateSectionId', $fixture['sectionSecurity']->id);
        $this->assertSame([$fixture['sectionCompliance']->id], $component->instance()->skippedSectionIds);
        $this->assertArrayNotHasKey((string) $fixture['sectionCompliance']->id, $component->instance()->sectionGates);

        // Resolving the only other section routes back to the skipped one instead of finishing.
        $component->call('chooseGateMode', $fixture['sectionSecurity']->id, 'none')
            ->assertSet('currentGateSectionId', $fixture['sectionCompliance']->id);
        $this->assertSame([$fixture['sectionCompliance']->id], $component->instance()->skippedSectionIds);

        // Finally resolving it clears the skip and finishes the wizard.
        $component->call('chooseGateMode', $fixture['sectionCompliance']->id, 'none')
            ->assertSet('screen', 'saving');
        $this->assertSame([], $component->instance()->skippedSectionIds);
    }

    public function test_services_used_in_chips_list_every_service_mapped_policy(): void
    {
        $fixture = $this->seedGatedQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'services');

        $this->assertSame(['CMP-11'], $component->instance()->servicesUsedInPolicyCodes);
    }

    /** The term, then its tooltip: our own, so it opens on tap on phones too (no browser title), and
     *  moved to <body> with fixed positioning, so no box with hidden overflow clips it. */
    private function assertTermTooltip(string $html, string $term, string $description): void
    {
        $this->assertMatchesRegularExpression(
            '/<abbr x-ref="term" tabindex="0" aria-describedby="(term-tip-[a-z0-9]+)"[^>]*x-on:click\.stop\.prevent="open \? \(open = false\) : show\(\)"[^>]*>'
                .preg_quote(e($term), '/').'<\/abbr><template x-teleport="body"><span\s+id="\1" role="tooltip"[^>]*\bfixed\b[^>]*max-w-\[min\(20rem[^>]*>'
                .preg_quote(e($description), '/').'/',
            $html,
            $term,
        );
    }

    public function test_each_compliance_role_title_explains_the_role_on_hover_or_tap(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $html = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers')
            ->html();

        foreach ([
            'HIPAA Privacy Officer' => 'The person who oversees how your practice uses and shares patient information.',
            'HIPAA Security Officer' => 'The person who protects electronic patient information (ePHI).',
            'Release of Information Officer' => 'The person who handles requests for copies of patient records',
            'Compliance Officer' => 'The person who runs your compliance program, as OIG guidance recommends.',
        ] as $role => $description) {
            $this->assertTermTooltip($html, $role, $description);
        }

        $this->assertStringNotContainsString('<abbr tabindex="0" title=', $html, 'No browser-only tooltips: they never show on phones.');
    }

    public function test_glossify_wraps_the_first_mention_of_a_term_with_its_definition(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        $component = Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]]);

        $html = $component->instance()->glossify('We also act as a health plan or a healthcare clearinghouse, since many clearinghouses do this.');

        $this->assertTermTooltip($html, 'clearinghouse', 'A company that processes and forwards claims and other data between providers and payers.');
        // Only the first mention of "clearinghouse(s)" gets wrapped.
        $this->assertSame(1, substr_count($html, '<abbr'));
        $this->assertStringEndsWith('</span></template></span>, since many clearinghouses do this.', $html);

        // Special characters in the text stay escaped once, not twice.
        $html = $component->instance()->glossify('Tom & Jerry\'s OIG list');
        $this->assertStringStartsWith('Tom &amp; Jerry&#039;s <span', $html);
    }

    private function makeEssentialOrder(User $user): Order
    {
        $package = Package::firstWhere('slug', 'essential')
            ?? Package::factory()->create(['slug' => 'essential', 'annual_price' => 999, 'is_active' => true]);

        return Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
    }

    private function makeProfessionalOrder(User $user): Order
    {
        $package = Package::firstWhere('slug', 'professional')
            ?? Package::factory()->create(['slug' => 'professional', 'annual_price' => 1299, 'is_active' => true]);

        return Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
    }

    private function makeAdvancedOrder(User $user): Order
    {
        $package = Package::firstWhere('slug', 'advanced')
            ?? Package::factory()->create(['slug' => 'advanced', 'annual_price' => 1699, 'is_active' => true]);

        return Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'payment_status' => PaymentStatus::SimulatedPaid,
            'status' => OrderStatus::Paid,
        ]);
    }

    // ── Progress header ───────────────────────────────────────────────────

    /** Cassey: show progress as a percentage, without the "x of y done" count or the bar. */
    public function test_the_header_shows_progress_as_a_percentage_without_the_item_count_or_bar(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro');

        ['percent' => $percent, 'totalItems' => $total] = $component->instance()->chapterProgress;
        $html = $component->html();

        $this->assertStringContainsString($percent.'% complete', $html);
        $this->assertStringContainsString('min left', $html);
        $this->assertMatchesRegularExpression('/Section \d+ of \d+/', $html);
        $this->assertStringNotContainsString(" of {$total} done", $html);
        $this->assertStringNotContainsString('h-full bg-[#0b9ed0] transition-all', $html);
    }

    // ── Documents screen ──────────────────────────────────────────────────

    public function test_essential_tier_requires_at_least_one_document_before_continuing(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->call('continueFromDocuments')
            ->assertHasErrors(['documentFiles'])
            ->assertSet('screen', 'documents');
    }

    public function test_professional_tier_documents_screen_is_optional(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->call('continueFromDocuments')
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_profile');
    }

    public function test_advanced_tier_documents_screen_offers_employee_manual_and_encounter_list(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeAdvancedOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->assertSee('Employee manual')
            ->assertSee('Encounter list (10 per provider)');
    }

    public function test_professional_tier_documents_screen_does_not_offer_employee_manual_or_encounter_list(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->assertDontSee('Employee manual')
            ->assertDontSee('Encounter list (10 per provider)');
    }

    /** Opens the documents screen for a fresh client on the given tier. */
    private function documentsScreen(string $tier = 'essential'): Testable
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = match ($tier) {
            'professional' => $this->makeProfessionalOrder($user),
            'advanced' => $this->makeAdvancedOrder($user),
            default => $this->makeEssentialOrder($user),
        };

        return Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro');
    }

    private function pdf(string $name, int $kilobytes = 100): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    private function upload(string $name): IntakeUpload
    {
        return IntakeUpload::where('original_filename', $name)->firstOrFail();
    }

    public function test_documents_up_to_40_mb_are_accepted_and_larger_ones_are_turned_away(): void
    {
        $docx = fn (string $name, int $kilobytes) => UploadedFile::fake()->create($name, $kilobytes, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $message = 'That file is too large. Files can be up to 40 MB.';

        $component = $this->documentsScreen('professional')
            ->assertSee('PDF or DOCX, up to 40 MB per file')
            ->set('documentFiles', [$this->pdf('Exactly 40.pdf', 40960)])
            ->assertHasNoErrors()
            ->call('closeDocumentTypeDialog')
            ->set('categoryFiles.hipaa_privacy', [$docx('Row 40.docx', 40960)])
            ->assertHasNoErrors()
            // "Add another" on a row that already has a file.
            ->set('categoryFiles.hipaa_privacy', [$this->pdf('Another 40.pdf', 40960)])
            ->assertHasNoErrors();

        $this->assertSame(3, IntakeUpload::count());

        $component->set('documentFiles', [$this->pdf('Over.pdf', 40961)])->assertSee($message);
        $component->set('categoryFiles.hipaa_privacy', [$docx('Over.docx', 40961)])->assertSee($message);

        $this->assertSame(3, IntakeUpload::count());
    }

    public function test_the_practice_logo_limit_stays_at_2_mb(): void
    {
        $component = $this->documentsScreen()->set('screen', 'b_logo');

        $component->set('logoFile', UploadedFile::fake()->image('logo.png')->size(2049))
            ->assertHasErrors(['logoFile'])
            ->assertSee('under 2 MB');
        $component->set('logoFile', UploadedFile::fake()->image('logo.png')->size(2048))->assertHasNoErrors();
    }

    public function test_only_pdf_and_docx_files_can_be_added_on_the_documents_screen(): void
    {
        $component = $this->documentsScreen()
            ->assertSee('PDF or DOCX')
            ->assertDontSee('XLSX')
            ->assertSeeHtml('accept=".pdf,.docx"')
            ->set('documentFiles', [
                UploadedFile::fake()->create('Budget.xlsx', 12, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
                UploadedFile::fake()->create('compliance manual.docx', 50, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
                UploadedFile::fake()->image('scan.png'),
            ])
            ->assertHasErrors(['documentFiles'])
            ->assertSee('Only PDF or Word (.docx) files can be uploaded. Not added: Budget.xlsx, scan.png.');

        $this->assertSame(1, IntakeUpload::count());
        $docx = $this->upload('compliance manual.docx');
        $component->assertSet('typingUploadIds', [$docx->id])
            ->assertSet("typingTags.{$docx->id}", 'compliance_ethics')
            ->assertSet('documentFiles', []);
    }

    public function test_files_dropped_on_the_upload_box_are_saved_at_once_and_open_the_type_dialog(): void
    {
        $component = $this->documentsScreen()
            ->set('documentFiles', [$this->pdf('HIPAA Security Manual.pdf'), $this->pdf('Empower Test.pdf')]);

        $security = $this->upload('HIPAA Security Manual.pdf');
        $test = $this->upload('Empower Test.pdf');

        // Saved straight away, with no type until the client confirms one.
        $this->assertNull($security->document_category);
        $this->assertNull($test->document_category);
        Storage::disk('local')->assertExists($security->storage_path);

        $component->assertSet('typingUploadIds', [$security->id, $test->id])
            ->assertSet("typingTags.{$security->id}", 'hipaa_security')
            ->assertSet("typingTags.{$test->id}", '')
            ->assertSet('suggestedTags', [$security->id])
            ->assertSee('What are these documents?')
            ->assertSee('Suggested')
            ->assertSee('Add 2 files')
            ->assertSee('Decide later');

        // Every file needs a type before "Add 2 files" works; nothing changes until then.
        $component->call('confirmDocumentTypes')
            ->assertHasErrors(['typingTags'])
            ->assertSet('typingUploadIds', [$security->id, $test->id]);
        $this->assertNull($security->fresh()->document_category);

        $component->set("typingTags.{$test->id}", 'compliance_ethics')
            ->call('confirmDocumentTypes')
            ->assertHasNoErrors()
            ->assertSet('typingUploadIds', [])
            ->assertDontSee('What are these documents?');

        $this->assertSame('hipaa_security', $security->fresh()->document_category);
        $this->assertSame('compliance_ethics', $test->fresh()->document_category);
        $this->assertSame('uploaded', $component->instance()->documentCategoryStatus('hipaa_security'));
        $this->assertSame('uploaded', $component->instance()->documentCategoryStatus('compliance_ethics'));
        $this->assertSame('needed', $component->instance()->documentCategoryStatus('hipaa_privacy'));

        // Each file now shows inside its own checklist row.
        $component->assertSeeHtmlInOrder(['data-document-row="compliance_ethics"', 'Empower Test.pdf', 'data-document-row="hipaa_privacy"'])
            ->assertSeeHtmlInOrder(['data-document-row="hipaa_security"', 'HIPAA Security Manual.pdf', 'data-document-row="training_materials"']);
    }

    public function test_decide_later_keeps_the_files_under_needs_a_type(): void
    {
        $component = $this->documentsScreen()
            ->set('documentFiles', [$this->pdf('random.pdf')])
            ->call('closeDocumentTypeDialog')
            ->assertSet('typingUploadIds', [])
            ->assertSee('Needs a type')
            ->assertSeeHtmlInOrder(['data-needs-type', 'random.pdf', 'Choose type']);

        $random = $this->upload('random.pdf');
        $this->assertNull($random->document_category);

        // "Choose type" reopens the dialog for just that file.
        $component->call('openDocumentTypeDialog', $random->id)
            ->assertSet('typingUploadIds', [$random->id])
            ->assertSee('What is this document?')
            ->set("typingTags.{$random->id}", 'training_materials')
            ->call('confirmDocumentTypes')
            ->assertDontSee('Needs a type');

        $this->assertSame('training_materials', $random->fresh()->document_category);
    }

    public function test_a_row_upload_link_files_the_upload_under_that_row_without_the_dialog(): void
    {
        $component = $this->documentsScreen()
            ->assertSeeHtml('data-row-upload="hipaa_privacy"')
            ->call('toggleDocumentMissing', 'hipaa_privacy')
            ->set('categoryFiles.hipaa_privacy', [$this->pdf('Notice of Privacy Practices.pdf'), $this->pdf('Privacy forms.pdf')])
            ->assertSet('typingUploadIds', [])
            ->assertSet('categoryFiles', []);

        $this->assertSame(2, IntakeUpload::where('document_category', 'hipaa_privacy')->count());
        // Uploading to a row marked "Don't have it" switches it back to uploaded.
        $this->assertSame('uploaded', $component->instance()->documentCategoryStatus('hipaa_privacy'));
        $this->assertNotContains('hipaa_privacy', IntakeSubmission::first()->wizard_missing_document_categories);
        // The files sit in the row's own column, in front of the type and its "Add another" link.
        $component->assertSeeHtmlInOrder(['data-document-row="hipaa_privacy"', 'HIPAA Privacy', 'Add another', 'data-row-files="hipaa_privacy"', 'Notice of Privacy Practices.pdf', 'Privacy forms.pdf', 'data-document-row="hipaa_security"']);
    }

    public function test_document_rows_without_files_all_share_the_same_single_column_layout(): void
    {
        $component = $this->documentsScreen();
        foreach (['compliance_ethics', 'hipaa_privacy', 'hipaa_security', 'training_materials'] as $key) {
            $component->call('toggleDocumentMissing', $key);
        }

        // With no files, no row reserves a second column, so a long title can't push its badge below it.
        $html = $component->html();
        preg_match_all('/<li[^>]*data-document-row="(?!other)[^"]+"/', $html, $rows);

        $this->assertNotEmpty($rows[0]);
        foreach ($rows[0] as $row) {
            $this->assertStringNotContainsString('lg:grid', $row);
        }
    }

    public function test_screens_left_with_skip_for_now_do_not_count_as_done_in_the_section_menu(): void
    {
        $component = $this->documentsScreen('professional');

        // The first two Your team screens were completed with a normal Continue...
        IntakeSubmission::first()->update(['wizard_reached_screens' => ['documents', 't_practice', 't_officers', 't_it']]);
        $component->set('screen', 't_it');

        // ...then "Skip for now" on the next three.
        $component->call('continueFromIt', true)->call('continueFromHotline', true)->call('continueFromLeadership', true);

        $this->assertSame(['t_it', 't_hotline', 't_leadership'], IntakeSubmission::first()->wizard_skipped_screens);
        $chapter = collect($component->instance()->chapters)->firstWhere('key', 'team');
        $this->assertSame(5, $chapter['total']);
        $this->assertSame(3, $chapter['skipped']);
        $this->assertSame(2, $chapter['done']); // 2/5, not 5/5

        // Coming back and finishing a skipped screen properly counts it again.
        $before = $chapter['done'];
        $component->set('screen', 't_it')->set('itMode', 'vendor')->set('itVendorName', 'Acme IT')->set('itContactPhone', '(212) 555-0144')->set('itContactEmail', 'it@acme.test')
            ->call('continueFromIt')->assertHasNoErrors();
        $this->assertSame(['t_hotline', 't_leadership'], IntakeSubmission::first()->wizard_skipped_screens);
        $this->assertSame($before + 1, collect($component->instance()->chapters)->firstWhere('key', 'team')['done']);
    }

    public function test_a_row_upload_for_a_row_this_package_does_not_have_is_ignored(): void
    {
        $this->documentsScreen()
            ->set('categoryFiles.employee_manual', [$this->pdf('Employee handbook.pdf')]);

        $this->assertSame(0, IntakeUpload::count());
    }

    public function test_change_type_moves_a_file_to_another_row(): void
    {
        $component = $this->documentsScreen()
            ->set('categoryFiles.hipaa_privacy', [$this->pdf('Policies.pdf')]);
        $policies = $this->upload('Policies.pdf');

        $component->call('openDocumentTypeDialog', $policies->id)
            ->assertSet("typingTags.{$policies->id}", 'hipaa_privacy')
            ->assertSet('suggestedTags', [])
            ->assertSee('Change document type')
            ->assertSee('Cancel')
            ->set("typingTags.{$policies->id}", 'hipaa_security')
            ->call('confirmDocumentTypes');

        $this->assertSame('hipaa_security', $policies->fresh()->document_category);
        $this->assertSame('needed', $component->instance()->documentCategoryStatus('hipaa_privacy'));
        $this->assertSame('uploaded', $component->instance()->documentCategoryStatus('hipaa_security'));
    }

    public function test_cancelling_change_type_leaves_the_file_as_it_was(): void
    {
        $component = $this->documentsScreen()
            ->set('categoryFiles.training_materials', [$this->pdf('Slides.pdf')]);
        $slides = $this->upload('Slides.pdf');

        $component->call('openDocumentTypeDialog', $slides->id)
            ->set("typingTags.{$slides->id}", 'hipaa_security')
            ->call('closeDocumentTypeDialog');

        $this->assertSame('training_materials', $slides->fresh()->document_category);
    }

    public function test_removing_a_file_deletes_it_and_frees_its_row(): void
    {
        $component = $this->documentsScreen()
            ->set('categoryFiles.compliance_ethics', [$this->pdf('Code of conduct.pdf')]);
        $code = $this->upload('Code of conduct.pdf');

        $component->call('deleteExistingDocument', $code->id);

        $this->assertDatabaseMissing('intake_uploads', ['id' => $code->id]);
        Storage::disk('local')->assertMissing($code->storage_path);
        $this->assertSame('needed', $component->instance()->documentCategoryStatus('compliance_ethics'));
    }

    public function test_the_remove_icon_asks_in_a_popup_before_removing(): void
    {
        $component = $this->documentsScreen()
            ->set('categoryFiles.compliance_ethics', [$this->pdf('Code of conduct.pdf')]);
        $code = $this->upload('Code of conduct.pdf');

        $component->assertSeeHtml('data-remove-document="'.$code->id.'"')
            ->assertSeeHtml('data-file-icon="pdf"')
            ->call('askToRemoveDocument', $code->id)
            ->assertSeeHtml('data-remove-document-dialog')
            ->assertSee('Remove this document?')
            ->call('cancelRemoveDocument')
            ->assertDontSeeHtml('data-remove-document-dialog');
        $this->assertDatabaseHas('intake_uploads', ['id' => $code->id]);

        $component->call('askToRemoveDocument', $code->id)
            ->call('confirmRemoveDocument')
            ->assertSet('removingUploadId', null)
            ->assertDontSeeHtml('data-remove-document-dialog');
        $this->assertDatabaseMissing('intake_uploads', ['id' => $code->id]);
    }

    public function test_removing_the_only_file_in_the_dialog_closes_it(): void
    {
        $component = $this->documentsScreen()->set('documentFiles', [$this->pdf('random.pdf')]);
        $random = $this->upload('random.pdf');

        $component->call('deleteExistingDocument', $random->id)
            ->assertSet('typingUploadIds', [])
            ->assertSet('typingTags', []);
    }

    public function test_a_guess_never_uses_a_row_the_package_does_not_have(): void
    {
        // "handbook" points at Employee manual, which only the Advanced package lists.
        $essential = $this->documentsScreen('essential')->set('documentFiles', [$this->pdf('Staff handbook.pdf')]);
        $essentialUpload = $this->upload('Staff handbook.pdf');
        $essential->assertSet("typingTags.{$essentialUpload->id}", '')->assertSet('suggestedTags', []);

        $advanced = $this->documentsScreen('advanced')->set('documentFiles', [$this->pdf('Staff handbook 2.pdf')]);
        $advancedUpload = $this->upload('Staff handbook 2.pdf');
        $advanced->assertSet("typingTags.{$advancedUpload->id}", 'employee_manual');
    }

    public function test_the_dialog_only_accepts_this_packages_types_or_other(): void
    {
        $component = $this->documentsScreen()->set('documentFiles', [$this->pdf('random.pdf')]);
        $random = $this->upload('random.pdf');

        $component->set("typingTags.{$random->id}", 'employee_manual')
            ->call('confirmDocumentTypes')
            ->assertHasErrors(['typingTags']);
        $this->assertNull($random->fresh()->document_category);

        $component->set("typingTags.{$random->id}", 'other')
            ->call('confirmDocumentTypes')
            ->assertHasNoErrors()
            ->assertSeeHtmlInOrder(['data-document-row="other"', 'Other documents', 'random.pdf']);
        $this->assertSame('other', $random->fresh()->document_category);
    }

    public function test_another_clients_upload_cannot_be_typed_or_removed(): void
    {
        $this->documentsScreen()->set('categoryFiles.compliance_ethics', [$this->pdf('Theirs.pdf')]);
        $theirs = $this->upload('Theirs.pdf');

        $this->documentsScreen()
            ->call('openDocumentTypeDialog', $theirs->id)
            ->assertSet('typingUploadIds', [])
            ->set('typingUploadIds', [$theirs->id])
            ->set("typingTags.{$theirs->id}", 'hipaa_security')
            ->call('confirmDocumentTypes')
            ->call('deleteExistingDocument', $theirs->id);

        $this->assertSame('compliance_ethics', $theirs->fresh()->document_category);
    }

    public function test_uploading_a_document_stores_it_against_the_draft_submission(): void
    {
        $component = $this->documentsScreen()
            ->set('documentFiles', [$this->pdf('handbook.pdf')]);
        $handbook = $this->upload('handbook.pdf');

        $component->set("typingTags.{$handbook->id}", 'compliance_ethics')
            ->call('confirmDocumentTypes')
            ->call('toggleDocumentMissing', 'hipaa_privacy')
            ->call('toggleDocumentMissing', 'hipaa_security')
            ->call('toggleDocumentMissing', 'training_materials')
            ->call('continueFromDocuments')
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_profile');

        $this->assertDatabaseHas('intake_submissions', [
            'id' => $handbook->intake_submission_id,
            'status' => IntakeSubmissionStatus::Draft->value,
        ]);
        $this->assertDatabaseHas('intake_uploads', [
            'original_filename' => 'handbook.pdf',
            'upload_type' => IntakeUploadType::ClientDocumentForReview->value,
            'document_category' => 'compliance_ethics',
        ]);
    }

    public function test_essential_tier_requires_every_document_category_to_be_uploaded_or_declined(): void
    {
        $this->documentsScreen()
            ->set('categoryFiles.compliance_ethics', [$this->pdf('handbook.pdf')])
            ->call('continueFromDocuments')
            ->assertHasErrors(['documentFiles'])
            ->assertSet('screen', 'documents');
    }

    public function test_essential_tier_requires_uploaded_files_to_be_tagged(): void
    {
        $this->documentsScreen()
            ->set('documentFiles', [$this->pdf('random.pdf')])
            ->call('closeDocumentTypeDialog')
            ->call('toggleDocumentMissing', 'compliance_ethics')
            ->call('toggleDocumentMissing', 'hipaa_privacy')
            ->call('toggleDocumentMissing', 'hipaa_security')
            ->call('toggleDocumentMissing', 'training_materials')
            ->call('continueFromDocuments')
            ->assertHasErrors(['documentFiles'])
            ->assertSee('Choose a type for the file under "Needs a type".')
            ->assertSet('screen', 'documents');
    }

    public function test_marking_all_document_categories_as_declined_still_requires_one_upload(): void
    {
        $this->documentsScreen()
            ->call('toggleDocumentMissing', 'compliance_ethics')
            ->call('toggleDocumentMissing', 'hipaa_privacy')
            ->call('toggleDocumentMissing', 'hipaa_security')
            ->call('toggleDocumentMissing', 'training_materials')
            ->call('continueFromDocuments')
            ->assertHasErrors(['documentFiles'])
            ->assertSet('screen', 'documents');
    }

    public function test_toggling_a_declined_document_category_undoes_it(): void
    {
        $component = $this->documentsScreen()->call('toggleDocumentMissing', 'hipaa_privacy');

        $this->assertSame('declined', $component->instance()->documentCategoryStatus('hipaa_privacy'));

        $component->call('toggleDocumentMissing', 'hipaa_privacy');

        $this->assertSame('needed', $component->instance()->documentCategoryStatus('hipaa_privacy'));
    }

    public function test_bulk_mark_remaining_documents_missing_appears_once_one_is_uploaded(): void
    {
        $component = $this->documentsScreen('professional')
            ->set('documentFiles', [$this->pdf('training.pdf', 50)]);
        $training = $this->upload('training.pdf');

        $component->assertSet("typingTags.{$training->id}", 'training_materials')
            ->call('confirmDocumentTypes')
            ->assertSeeText('Mark the other 3 as "don\'t have"')
            ->call('markRemainingDocumentsMissing');

        $this->assertSame('declined', $component->instance()->documentCategoryStatus('compliance_ethics'));
        $this->assertSame('declined', $component->instance()->documentCategoryStatus('hipaa_privacy'));
        $this->assertSame('declined', $component->instance()->documentCategoryStatus('hipaa_security'));
        $this->assertSame('uploaded', $component->instance()->documentCategoryStatus('training_materials'));
    }

    public function test_professional_tier_offers_a_full_skip_before_any_upload(): void
    {
        $this->documentsScreen('professional')->assertSeeText('We don\'t have any of these');
    }

    public function test_essential_tier_does_not_offer_a_full_skip_before_any_upload(): void
    {
        $this->documentsScreen()->assertDontSee('We don\'t have any of these');
    }

    public function test_skipping_the_documents_screen_bypasses_validation_and_advances(): void
    {
        $this->documentsScreen()
            ->call('continueFromDocuments', true)
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_profile');
    }

    public function test_saving_the_documents_screen_for_later_stays_put_and_flags_saved(): void
    {
        $this->documentsScreen()
            ->set('categoryFiles.compliance_ethics', [$this->pdf('handbook.pdf')])
            ->call('continueFromDocuments', true, true)
            ->assertHasNoErrors()
            ->assertSet('screen', 'documents')
            ->assertSet('justSaved', true);

        $this->assertDatabaseHas('intake_uploads', [
            'original_filename' => 'handbook.pdf',
            'document_category' => 'compliance_ethics',
        ]);
    }

    // ── Basics: 1) Profile ───────────────────────────────────────────────────

    public function test_partner_supplied_basics_cannot_be_changed_in_the_wizard(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'cch', 'name' => 'CCH Clinic', 'specialty' => 'Cardiology',
        ]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->assertSee('data-partner-locked="name"', false)
            ->set('practiceName', 'Changed By Client')
            ->set('specialty', 'Dermatology')
            ->call('continueFromProfile')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('practices', ['user_id' => $user->id, 'name' => 'CCH Clinic', 'specialty' => 'Cardiology']);
    }

    public function test_practice_name_cannot_be_special_characters_only(): void
    {
        $user = User::factory()->create();
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', '@@##$$%%')
            ->set('specialty', 'Family Medicine')
            ->call('continueFromProfile')
            ->assertHasErrors(['practiceName'])
            ->set('practiceName', "Smith & Sons Clinic, St. Mary's")
            ->call('continueFromProfile')
            ->assertHasNoErrors(['practiceName']);
    }

    public function test_a_partner_practice_address_cannot_be_changed_in_the_wizard(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'talkehr', 'address' => '2648 ROUTE 27, NORTH BRUNSWICK, NJ, 089021021',
        ]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_address')
            ->assertSeeHtml('data-partner-address')
            ->set('sameAsBillingAddress', false)
            ->set('practiceAddress', '1 Changed St')
            ->call('continueFromAddress')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('practices', ['user_id' => $user->id, 'address' => '2648 ROUTE 27, NORTH BRUNSWICK, NJ, 089021021']);
    }

    public function test_a_partner_practice_with_only_a_billing_address_is_locked_to_it_too(): void
    {
        $user = User::factory()->create();
        // talkEHR / CareCloud clients never see a billing step: the billing address is the one the API sent.
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'talkehr', 'address' => null,
            'billing_address' => ['address1' => '7 Clyde Road', 'city' => 'Somerset', 'state' => 'NJ', 'zip' => '088730004'],
        ]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_address')
            ->assertSeeHtml('data-partner-address')
            ->assertDontSee('Same as my billing address')
            ->assertDontSee('Street address')
            ->set('sameAsBillingAddress', false)
            ->set('practiceAddress', '7 Clyde Road, Somerset, NJ, 088730004 QA-EDIT')
            ->call('continueFromAddress')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('practices', ['user_id' => $user->id, 'address' => '7 Clyde Road, Somerset, NJ, 088730004']);
    }

    public function test_a_partner_practice_shows_the_api_billing_address_and_no_same_as_billing_option(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'cch', 'address' => '1 Main St, Newark, NJ, 07101',
            'billing_address' => ['address1' => '9 Billing Ave', 'city' => 'Trenton', 'state' => 'NJ', 'zip' => '08608'],
        ]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_address')
            ->assertSeeHtml('data-partner-billing-address')
            ->assertSee('9 Billing Ave, Trenton, NJ, 08608')
            ->assertSee('1 Main St, Newark, NJ, 07101')
            ->assertDontSee('Same as my billing address');
    }

    public function test_a_partner_practices_legal_name_and_first_location_cannot_be_changed_in_the_wizard(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'talkehr', 'name' => 'talkEHR Clinic',
            'legal_practice_name' => null, 'address' => '7 Clyde Road, Somerset, NJ, 088730004',
        ]);
        $order = $this->makeEssentialOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->assertSeeHtml('data-partner-locked="legal_practice_name"')
            ->assertSeeHtml('data-partner-locked="location_1"')
            ->assertDontSee('+ Add another location')
            ->call('addLocation')
            ->assertCount('practiceLocations', 1)
            ->set('legalPracticeName', 'talkEHR Clinic QA-EDIT')
            ->set('dbaName', 'QA-DBA')
            ->set('practiceLocations', ['7 Clyde Road, Somerset, NJ, 088730004 QA-EDIT', 'Second site'])
            ->set('mainPhone', '(732) 873-5133')
            ->set('mainEmail', 'office@practice.com')
            ->call('removeLocation', 0)
            ->assertSet('practiceLocations.0', '7 Clyde Road, Somerset, NJ, 088730004 QA-EDIT')
            ->call('continueFromPractice');

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id, 'legal_practice_name' => 'talkEHR Clinic',
        ]);
        $this->assertSame(['7 Clyde Road, Somerset, NJ, 088730004'], $user->practice->fresh()->practice_locations);
        $this->assertNull($user->practice->fresh()->dba_name);
    }

    public function test_the_save_indicator_has_saving_unsaved_and_failed_states(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->assertSeeHtml('data-save-state="saving"')
            ->assertSeeHtml('data-save-state="unsaved"')
            ->assertSeeHtml('data-save-state="error"')
            ->assertSeeHtml('Couldn&rsquo;t save');
    }

    public function test_empty_required_fields_all_use_the_same_message_format_inline(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'name' => '', 'source_system' => null]);
        $order = $this->makeEssentialOrder($user);

        $wizard = fn (string $screen) => Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', $screen);

        // Whitespace-only counts as empty.
        $wizard('b_profile')->set('practiceName', '   ')->set('specialty', '')->call('continueFromProfile')
            ->assertHasErrors(['practiceName' => 'required', 'specialty' => 'required'])
            ->assertSee('Practice name is required.')
            ->assertSee('Specialty is required.');

        $wizard('t_practice')->set('legalPracticeName', ' ')->set('mainPhone', '')->set('mainEmail', '')->set('practiceLocations', [''])
            ->call('continueFromPractice')
            ->assertSee('Legal practice name is required.')
            ->assertSee('Main phone is required.')
            ->assertSee('Main email is required.')
            ->assertDontSee('This field is required')
            ->assertDontSee('Required');

        $wizard('t_officers')->set('complianceOfficerName', '')->call('continueFromOfficers')
            ->assertSee('Compliance Officer name is required.');
    }

    public function test_a_signed_out_visitor_saving_the_profile_is_sent_home_instead_of_hitting_a_database_error(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        $component = Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', 'QA Test Practice');

        auth()->logout();

        $component->call('continueFromProfile')->assertRedirect(route('home'));
        $this->assertSame('Your session has expired. Please sign in again to continue.', session('toast'));
        $this->assertDatabaseMissing('practices', ['name' => 'QA Test Practice']);
    }

    public function test_a_logo_that_is_not_a_png_or_jpg_is_turned_away_instead_of_breaking_the_preview(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_logo')
            ->set('logoFile', UploadedFile::fake()->create('notes.txt', 1, 'text/plain'))
            ->assertHasErrors(['logoFile'])
            ->assertSet('logoFile', null)
            ->assertSee('The logo must be a PNG or JPG image.')
            ->set('logoFile', UploadedFile::fake()->image('logo.png', 40, 40))
            ->assertHasNoErrors();
    }

    public function test_dba_and_other_entities_are_length_checked_instead_of_failing_in_the_database(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->set('legalPracticeName', 'Clinic LLC')
            ->set('dbaName', str_repeat('a', 256))
            ->set('otherEntities', str_repeat('b', 256))
            ->set('mainPhone', '(555) 555-5555')
            ->set('mainEmail', 'office@clinic.test')
            ->set('practiceLocations', ['1 Main St'])
            ->call('continueFromPractice')
            ->assertHasErrors(['dbaName', 'otherEntities']);
    }

    public function test_partner_supplied_practice_details_cannot_be_changed_in_the_wizard(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create([
            'user_id' => $user->id, 'source_system' => 'talkehr', 'name' => 'Breeze Clinic', 'legal_practice_name' => null,
            'dba_name' => 'My Breeze Clinic', 'phone' => '3453453561', 'main_email' => 'office@clinic.test',
        ]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->assertSet('mainPhone', '(345) 345-3561')
            // The inputs themselves are rendered read-only.
            ->assertSeeHtml('wire:model="dbaName" type="text" maxlength="255" readonly')
            ->set('legalPracticeName', 'Clinic LLC')
            ->set('dbaName', 'Changed')
            ->set('mainPhone', '(555) 555-5555')
            ->set('mainEmail', 'changed@clinic.test')
            ->set('practiceLocations', ['1 Main St'])
            ->call('continueFromPractice')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'legal_practice_name' => 'Breeze Clinic', // locked to the partner's name, not "Clinic LLC"
            'dba_name' => 'My Breeze Clinic',
            'main_phone' => '(345) 345-3561',
            'main_email' => 'office@clinic.test',
        ]);
    }

    public function test_a_field_with_a_blank_or_zero_value_is_never_locked(): void
    {
        $practice = Practice::factory()->create([
            'source_system' => 'cch', 'dba_name' => '', 'fax' => null, 'billable_providers_count' => 0, 'name' => 'CCH Clinic',
        ]);

        $this->assertFalse($practice->isPartnerLocked('dba_name'));
        $this->assertFalse($practice->isPartnerLocked('fax'));
        $this->assertFalse($practice->isPartnerLocked('billable_providers_count'));
        $this->assertTrue($practice->isPartnerLocked('name'));
    }

    public function test_blank_partner_details_can_be_filled_in_and_are_read_only_once_filled(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'dba_name' => null]);
        $order = $this->makeEssentialOrder($user);

        $fill = fn (string $dba, string $phone, string $email) => Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->set('legalPracticeName', 'Clinic LLC')
            ->set('dbaName', $dba)
            ->set('mainPhone', $phone)
            ->set('mainEmail', $email)
            ->set('practiceLocations', ['1 Main St'])
            ->call('continueFromPractice')
            ->assertHasNoErrors();

        // Phone and email are blank at first: the client fills them in. The DBA is the partner's: never typed here.
        $fill('Typed By Client', '(555) 555-5555', 'typed@clinic.test');
        $this->assertDatabaseHas('practices', ['user_id' => $user->id, 'dba_name' => null, 'main_phone' => '(555) 555-5555', 'main_email' => 'typed@clinic.test']);

        // Filled now: a later change is ignored.
        $fill('Second Try', '(777) 777-7777', 'second@clinic.test');
        $this->assertDatabaseHas('practices', ['user_id' => $user->id, 'dba_name' => null, 'main_phone' => '(555) 555-5555', 'main_email' => 'typed@clinic.test']);
    }

    public function test_profile_screen_requires_practice_name_and_specialty(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', '')
            ->set('specialty', '')
            ->call('continueFromProfile')
            ->assertHasErrors(['practiceName', 'specialty']);
    }

    public function test_completing_the_profile_screen_locks_the_practice_name(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', 'Sunrise Family Medicine')
            ->set('specialty', 'General Practice')
            ->call('continueFromProfile')
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_providers');

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'name' => 'Sunrise Family Medicine',
            'is_profile_locked' => true,
        ]);
    }

    public function test_practice_name_stays_locked_after_first_submission(): void
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id, 'name' => 'Sunrise Family Medicine']);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', 'A Different Name')
            ->set('specialty', 'General Practice')
            ->call('continueFromProfile')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'name' => 'Sunrise Family Medicine',
        ]);
    }

    public function test_skipping_the_profile_screen_advances_without_locking_an_empty_name(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'name' => '']);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', '')
            ->call('continueFromProfile', true)
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_providers');

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'name' => '',
            'is_profile_locked' => false,
        ]);
    }

    // ── Basics: 2) Providers ─────────────────────────────────────────────────

    public function test_providers_screen_shows_the_count_already_confirmed_at_checkout(): void
    {
        // Set directly, the way ⚡portal.blade.php's pay()/payFreeTrial() now does at Step 1
        // checkout — this screen is read-only confirmation, not an editable input any more.
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 3]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_providers')
            ->assertSet('billableProviders', 3)
            ->assertSee('3')
            ->call('continueFromProviders')
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_address');

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'billable_providers_count' => 3,
        ]);
    }

    // ── Basics: 3) Address ───────────────────────────────────────────────────

    public function test_address_screen_requires_a_street_address_unless_same_as_billing(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_address')
            ->set('sameAsBillingAddress', false)
            ->set('practiceAddress', '')
            ->call('continueFromAddress')
            ->assertHasErrors(['practiceAddress']);
    }

    public function test_saving_the_address_screen_for_later_persists_without_advancing(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_address')
            ->set('sameAsBillingAddress', false)
            ->set('practiceAddress', '7 Clyde Road, Somerset, NJ, 08873')
            ->call('continueFromAddress', true, true)
            ->assertHasNoErrors()
            ->assertSet('screen', 'b_address')
            ->assertSet('justSaved', true);

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'address' => '7 Clyde Road, Somerset, NJ, 08873',
        ]);
    }

    // ── Basics: 4) Logo (always optional) ────────────────────────────────────

    public function test_logo_screen_is_always_optional(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_logo')
            ->call('continueFromLogo')
            ->assertHasNoErrors()
            ->assertSet('screen', 'saving')
            ->call('finishWizard')
            ->assertSet('screen', 'done')
            ->call('continueToConfirm')
            ->assertDispatched('intake-wizard-complete');
    }

    public function test_essential_tier_finishes_the_wizard_after_all_basics_screens(): void
    {
        $user = User::factory()->create();
        // Billable providers is confirmed at Step 1 checkout now, not on this wizard screen —
        // set directly here the way ⚡portal.blade.php's pay() does.
        Practice::factory()->create(['user_id' => $user->id, 'billable_providers_count' => 2]);
        $order = $this->makeEssentialOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', 'Sunrise Family Medicine')
            ->set('specialty', 'General Practice')
            ->call('continueFromProfile')
            ->assertSet('screen', 'b_providers')
            ->call('continueFromProviders')
            ->assertSet('screen', 'b_address')
            ->call('continueFromAddress')
            ->assertSet('screen', 'b_logo')
            ->call('continueFromLogo');

        $component->assertHasNoErrors();
        $component->assertSet('screen', 'saving');
        $component->call('finishWizard')->assertSet('screen', 'done');
        $component->call('continueToConfirm')->assertDispatched('intake-wizard-complete');

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'name' => 'Sunrise Family Medicine',
            'is_profile_locked' => true,
            'billable_providers_count' => 2,
        ]);
        $this->assertDatabaseHas('intake_submissions', [
            'order_id' => $order->id,
            'wizard_screen' => 'done',
        ]);
    }

    // ── Team screen (Professional/Advanced only) ─────────────────────────

    public function test_professional_tier_continues_to_team_screen_after_all_basics_screens(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'b_profile')
            ->set('practiceName', 'Sunrise Family Medicine')
            ->set('specialty', 'General Practice')
            ->call('continueFromProfile')
            ->call('continueFromProviders')
            ->call('continueFromAddress')
            ->call('continueFromLogo')
            ->assertHasNoErrors()
            ->assertSet('screen', 't_practice');
    }

    /** Regression: mount() only pre-fills legalPracticeName from whatever the practice's name
     *  already was at page load — a name typed on b_profile earlier in the same uninterrupted
     *  session never reached it, since nothing remounts the component between the two screens. */
    public function test_legal_practice_name_prefills_from_a_name_typed_earlier_in_the_same_session(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'name' => '', 'legal_practice_name' => null]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->call('continueFromDocuments', true)
            ->set('practiceName', 'Sunrise Family Medicine')
            ->set('specialty', 'Family Medicine')
            ->call('continueFromProfile')
            ->call('continueFromProviders')
            ->call('continueFromAddress', true)
            ->call('continueFromLogo')
            ->assertSet('screen', 't_practice')
            ->assertSet('legalPracticeName', 'Sunrise Family Medicine');
    }

    public function test_team_practice_screen_requires_legal_name_contact_and_a_location(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            // legalPracticeName pre-fills from the practice name captured on the basics screen, and
            // mainEmail from the account's email — clear both to exercise their "required" rules.
            ->set('legalPracticeName', '')
            ->set('mainEmail', '')
            ->set('practiceLocations', [''])
            ->call('continueFromPractice')
            ->assertHasErrors(['legalPracticeName', 'mainPhone', 'mainEmail', 'practiceLocations']);
    }

    public function test_phone_numbers_are_put_into_the_us_format(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->assertSeeHtml('placeholder="(555) 555-5555"')
            ->assertSeeHtml('formatUsPhone($el.value)')
            ->set('mainPhone', '732.555.0148')
            ->assertSet('mainPhone', '(732) 555-0148')
            ->set('complianceOfficerPhone', '+1 732 555 0199')
            ->assertSet('complianceOfficerPhone', '(732) 555-0199')
            ->assertHasNoErrors();
    }

    public function test_a_phone_that_is_not_a_us_number_is_flagged_on_blur_and_on_continue(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->set('mainPhone', '555-0100')
            ->assertHasErrors(['mainPhone' => 'regex'])
            ->assertSee('Enter the phone number as (XXX) XXX-XXXX.')
            ->set('mainEmail', 'office@practice.com')
            ->set('practiceLocations', ['1 Main St'])
            ->call('continueFromPractice')
            ->assertHasErrors(['mainPhone' => 'regex'])
            ->assertSet('screen', 't_practice');
    }

    public function test_an_email_without_a_proper_domain_is_flagged_on_blur_and_on_continue(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->set('mainEmail', 'office@practice')
            ->assertHasErrors(['mainEmail' => 'email'])
            ->assertSee('Please enter a valid email address.')
            ->set('mainEmail', ' office@practice.com ')
            ->assertSet('mainEmail', 'office@practice.com')
            ->assertHasNoErrors(['mainEmail'])
            ->set('mainEmail', 'office@practice')
            ->set('mainPhone', '(732) 555-0148')
            ->set('practiceLocations', ['1 Main St'])
            ->call('continueFromPractice')
            ->assertHasErrors(['mainEmail' => 'email'])
            ->assertSet('screen', 't_practice');
    }

    public function test_officer_and_it_phones_and_emails_must_be_valid(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers');

        foreach (['complianceOfficer', 'hipaaPrivacyOfficer', 'hipaaSecurityOfficer', 'releaseOfInfoOfficer'] as $prefix) {
            $component->set("{$prefix}Name", 'Jane Provider')
                ->set("{$prefix}Phone", '(732) 555-0148')
                ->set("{$prefix}Email", 'jane@practice.com');
        }

        $component->set('hipaaSecurityOfficerPhone', '12345')
            ->set('releaseOfInfoOfficerEmail', 'jane@')
            ->call('continueFromOfficers')
            ->assertHasErrors(['hipaaSecurityOfficerPhone' => 'regex', 'releaseOfInfoOfficerEmail' => 'email'])
            ->assertSet('screen', 't_officers')
            ->set('hipaaSecurityOfficerPhone', '7325550148')
            ->set('releaseOfInfoOfficerEmail', 'roi@practice.com')
            ->call('continueFromOfficers')
            ->assertHasNoErrors()
            ->assertSet('screen', 't_it');

        $this->assertSame('(732) 555-0148', $user->practice->fresh()->hipaa_security_officer_phone);

        $component->set('itMode', 'vendor')
            ->set('itVendorName', 'Acme IT')
            ->set('itContactPhone', '555 0100')
            ->set('itContactEmail', 'help@acme')
            ->call('continueFromIt')
            ->assertHasErrors(['itContactPhone' => 'regex', 'itContactEmail' => 'email'])
            ->assertSet('screen', 't_it');
    }

    public function test_main_phone_and_email_start_from_the_partner_sign_in(): void
    {
        $user = User::factory()->create(['email' => 'jane@riverside.example']);
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'cch', 'phone' => '7325550148', 'main_phone' => null, 'main_email' => null]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('mainPhone', '(732) 555-0148')
            ->assertSet('mainEmail', 'jane@riverside.example');
    }

    public function test_the_dba_starts_from_the_partner_sign_in(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr', 'dba_name' => 'Riverside Clinic']);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($user)->id]])
            ->assertSet('dbaName', 'Riverside Clinic');
    }

    public function test_saved_main_details_win_over_the_partner_sign_in_and_direct_sign_ups_start_with_their_email(): void
    {
        $partner = User::factory()->create();
        Practice::factory()->create(['user_id' => $partner->id, 'source_system' => 'talkehr', 'phone' => '7325550148', 'main_phone' => '908-555-0101', 'main_email' => 'office@practice.com']);

        Livewire::actingAs($partner)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($partner)->id]])
            ->assertSet('mainPhone', '(908) 555-0101')
            ->assertSet('mainEmail', 'office@practice.com');

        // A direct sign-up: the email entered at Step 1 is the account's email. No phone is asked
        // for at sign-up, so that one still starts empty.
        $direct = User::factory()->create(['email' => 'casey@practice.example']);
        Practice::factory()->create(['user_id' => $direct->id, 'source_system' => null, 'phone' => '7325550148', 'main_phone' => null, 'main_email' => null]);

        Livewire::actingAs($direct)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($direct)->id]])
            ->assertSet('mainPhone', '')
            ->assertSet('mainEmail', 'casey@practice.example');
    }

    /** QA: a talkEHR / CareCloud practice's main email is the partner's, read-only like the phone and the name. */
    public function test_a_partner_practices_main_email_is_read_only_and_cannot_be_changed(): void
    {
        foreach (['talkehr' => 'talkEHR'] as $source => $name) {
            $user = User::factory()->create(['email' => "admin-{$source}@riverside.example"]);
            $practice = Practice::factory()->create(['user_id' => $user->id, 'source_system' => $source, 'main_email' => null, 'main_phone' => '(732) 555-0148']);
            $order = $this->makeProfessionalOrder($user);

            $page = Livewire::actingAs($user)
                ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
                ->set('screen', 't_practice')
                ->assertSet('mainEmail', "admin-{$source}@riverside.example")
                ->assertSeeHtml('data-partner-locked="main_email"')
                ->assertSee("From your {$name} account. To change it, update it there.")
                ->assertDontSeeHtml('data-use-account-email');
            $this->assertMatchesRegularExpression('/wire:model\.live\.blur="mainEmail"[^>]*readonly/s', $page->html());

            // A tampered request is overwritten with the partner's email before anything is saved.
            $page->set('mainEmail', 'QA-EDIT@elsewhere.example')->call('continueFromPractice', false, true);
            $this->assertSame("admin-{$source}@riverside.example", $practice->fresh()->main_email);
        }

        // CareCloud sends no practice email: a blank one is the client's to fill in; once filled it is the partner's.
        $cch = User::factory()->create(['email' => 'jane@cch.example']);
        $cchPractice = Practice::factory()->create(['user_id' => $cch->id, 'source_system' => 'cch', 'main_email' => null]);
        $cchPage = Livewire::actingAs($cch)->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($cch)->id]])->set('screen', 't_practice');
        $this->assertStringNotContainsString('data-partner-locked="main_email"', $cchPage->html());
        $cchPractice->update(['main_email' => 'office@cch.example']);
        $this->assertStringContainsString('data-partner-locked="main_email"', Livewire::actingAs($cch->fresh())->test('portal.practice-intake-wizard', ['orderIds' => [$cch->orders()->first()->id]])->set('screen', 't_practice')->html());

        // A direct sign-up can still type its own.
        $direct = User::factory()->create(['email' => 'casey@practice.example']);
        Practice::factory()->create(['user_id' => $direct->id, 'source_system' => null, 'main_email' => null]);
        $html = Livewire::actingAs($direct)->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($direct)->id]])->set('screen', 't_practice')->html();
        $this->assertDoesNotMatchRegularExpression('/wire:model\.live\.blur="mainEmail"[^>]*readonly/s', $html);
        $this->assertStringNotContainsString('data-partner-locked="main_email"', $html);
    }

    public function test_main_email_has_a_quick_add_for_the_sign_up_email(): void
    {
        $user = User::factory()->create(['email' => 'casey@practice.example']);
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => null, 'main_email' => 'front-desk@practice.example']);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($user)->id]])
            ->set('screen', 't_practice')
            ->assertSet('mainEmail', 'front-desk@practice.example')
            ->assertSeeHtml('data-use-account-email')
            ->assertSee('Use casey@practice.example')
            ->call('useAccountEmailAsMainEmail')
            ->assertSet('mainEmail', 'casey@practice.example')
            ->assertDontSeeHtml('data-use-account-email');
    }

    public function test_the_hotline_step_no_longer_asks_for_posters_and_leaves_a_saved_count_alone(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id, 'hotline_poster_count' => 5]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_hotline')
            ->set('usesEhcpHotline', false)
            ->assertDontSee('Hotline posters needed')
            ->assertDontSee('2 per location recommended')
            ->assertDontSee('posters per location')
            ->set('hotlineContact', '(732) 555-0100')
            ->call('continueFromHotline')
            ->assertHasNoErrors()
            ->assertSet('screen', 't_leadership');

        $practice->refresh();
        $this->assertSame(5, $practice->hotline_poster_count);
        $this->assertFalse($practice->uses_ehcp_hotline);
        $this->assertSame('(732) 555-0100', $practice->compliance_hotline_number);
    }

    public function test_finishing_the_hotline_step_does_not_invent_a_poster_count(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id, 'hotline_poster_count' => null]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_hotline')
            ->set('usesEhcpHotline', true)
            ->call('continueFromHotline')
            ->assertHasNoErrors()
            ->assertSet('screen', 't_leadership');

        $this->assertNull($practice->fresh()->hotline_poster_count);
    }

    public function test_the_hotline_answer_must_be_a_dialable_us_number_an_email_or_both(): void
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);
        $wizard = fn () => Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_hotline')->set('usesEhcpHotline', false);

        foreach (['0544546564' => 'valid US phone number', '123-456-7890' => 'valid US phone number', 'call us' => 'digits only', '555 0100' => '10-digit', 'ethics@' => 'valid email', '(732) 555-0100 / nope@' => 'valid email'] as $bad => $why) {
            $wizard()->set('hotlineContact', $bad)->call('continueFromHotline')->assertHasErrors(['hotlineContact'])->assertSee($why)->assertSet('screen', 't_hotline');
        }

        $wizard()->set('hotlineContact', '732.555.0100 and ethics@practice.com')->call('continueFromHotline')->assertHasNoErrors()->assertSet('screen', 't_leadership');
        $this->assertSame('(732) 555-0100 / ethics@practice.com', $practice->fresh()->compliance_hotline_number);

        // Words inside an email address are not separators.
        $wizard()->set('hotlineContact', 'info@or-and.com')->call('continueFromHotline')->assertHasNoErrors();
        $this->assertSame('info@or-and.com', $practice->fresh()->compliance_hotline_number);
    }

    public function test_an_upgraded_intake_has_every_section_open_in_the_menu_while_a_normal_one_does_not(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);
        // Opening the wizard creates the submission.
        Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]]);
        IntakeSubmission::first()->update(['wizard_screen' => 'b_logo', 'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo']]);

        // Normal: only screens already reached open (here Your team has not been reached).
        Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('jumpToScreen', 't_hotline')->assertSet('screen', 'b_logo');

        // After an upgrade that added these sections: open, without being counted as done.
        IntakeSubmission::first()->update(['wizard_unlocked' => true]);
        Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('jumpToScreen', 't_hotline')->assertSet('screen', 't_hotline')
            ->assertSeeHtml("wire:click=\"jumpToScreen('team')\"")
            ->assertSeeHtml("wire:click=\"jumpToScreen('services')\"");
        $this->assertNotContains('t_hotline', IntakeSubmission::first()->wizard_reached_screens ?? []);
    }

    public function test_team_hotline_screen_requires_hotline_contact_unless_using_the_shared_hotline(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_hotline')
            ->set('usesEhcpHotline', false)
            ->call('continueFromHotline')
            ->assertHasErrors(['hotlineContact']);
    }

    public function test_team_screens_save_practice_fields_and_advance_to_the_first_question(): void
    {
        $this->seedWorkflowQuestions();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $this->advanceToQuestions($user, $order)
            ->assertHasNoErrors()
            ->assertSet('screen', 'question');

        $this->assertDatabaseHas('practices', [
            'user_id' => $user->id,
            'legal_practice_name' => 'Sunrise Family Medicine LLC',
            'compliance_officer_name' => 'Jane Provider',
            'it_mode' => 'vendor',
            'it_vendor_name' => 'Acme IT',
            'uses_ehcp_hotline' => true,
            'board_mode' => 'owners',
        ]);
    }

    public function test_officer_quick_add_pills_offer_the_account_holder_and_other_named_officers(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers')
            ->set('hipaaPrivacyOfficerName', 'Alex Privacy');

        $this->assertSame(
            [
                ['source' => 'you', 'label' => 'You (Jane Provider)'],
                ['source' => 'hipaaPrivacyOfficer', 'label' => 'Alex Privacy'],
            ],
            $component->instance()->quickAddOptionsForOfficer('hipaaSecurityOfficer')
        );

        // The Privacy Officer's own row never suggests itself.
        $privacyOptions = collect($component->instance()->quickAddOptionsForOfficer('hipaaPrivacyOfficer'));
        $this->assertFalse($privacyOptions->contains('label', 'Alex Privacy'));
    }

    public function test_officer_quick_add_pill_copies_name_phone_and_email(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider', 'email' => 'jane@example.com']);
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers')
            ->set('complianceOfficerName', 'Jane Provider')
            ->set('complianceOfficerPhone', '(555) 555-0100')
            ->set('complianceOfficerEmail', 'jane@example.com')
            ->call('copyOfficerContact', 'hipaaPrivacyOfficer', 'complianceOfficer')
            ->assertSet('hipaaPrivacyOfficerName', 'Jane Provider')
            ->assertSet('hipaaPrivacyOfficerPhone', '(555) 555-0100')
            ->assertSet('hipaaPrivacyOfficerEmail', 'jane@example.com');
    }

    public function test_quick_add_you_fills_the_main_phone_by_default(): void
    {
        $user = User::factory()->create(['name' => 'Casey Wessel', 'email' => 'casey@practice.example']);
        Practice::factory()->create(['user_id' => $user->id, 'main_phone' => '(248) 555-0142']);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers')
            ->call('copyOfficerContact', 'hipaaPrivacyOfficer', 'you')
            ->assertSet('hipaaPrivacyOfficerName', 'Casey Wessel')
            ->assertSet('hipaaPrivacyOfficerPhone', '(248) 555-0142')
            ->assertSet('hipaaPrivacyOfficerEmail', 'casey@practice.example')
            // Still editable afterwards.
            ->set('hipaaPrivacyOfficerPhone', '(248) 555-0199')
            ->assertSet('hipaaPrivacyOfficerPhone', '(248) 555-0199');
    }

    public function test_quick_add_you_reuses_a_phone_typed_for_you_in_another_role(): void
    {
        $user = User::factory()->create(['name' => 'Casey Wessel', 'email' => 'casey@practice.example']);
        Practice::factory()->create(['user_id' => $user->id, 'main_phone' => '(248) 555-0142']);
        $order = $this->makeProfessionalOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers')
            ->set('hipaaPrivacyOfficerName', 'Casey Wessel')
            ->set('hipaaPrivacyOfficerPhone', '2485550177')
            ->call('copyOfficerContact', 'hipaaSecurityOfficer', 'you')
            ->assertSet('hipaaSecurityOfficerPhone', '(248) 555-0177')
            // And on to the IT step, without typing it again.
            ->call('copyItContact', 'you')
            ->assertSet('itContactName', 'Casey Wessel')
            ->assertSet('itContactPhone', '(248) 555-0177');
    }

    public function test_apply_to_all_copies_one_role_to_every_compliance_role(): void
    {
        $user = User::factory()->create(['name' => 'Casey Wessel', 'email' => 'casey@practice.example']);
        Practice::factory()->create(['user_id' => $user->id, 'main_phone' => '(248) 555-0142']);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers')
            ->assertDontSeeHtml('data-apply-to-all="hipaaPrivacyOfficer"')
            ->set('hipaaPrivacyOfficerName', 'Alex Privacy')
            ->set('hipaaPrivacyOfficerEmail', 'alex@practice.example')
            ->assertSeeHtml('data-apply-to-all="hipaaPrivacyOfficer"')
            ->call('applyOfficerToAll', 'hipaaPrivacyOfficer');

        foreach (['hipaaPrivacyOfficer', 'hipaaSecurityOfficer', 'releaseOfInfoOfficer', 'complianceOfficer'] as $prefix) {
            $component->assertSet($prefix.'Name', 'Alex Privacy')
                ->assertSet($prefix.'Phone', '(248) 555-0142')
                ->assertSet($prefix.'Email', 'alex@practice.example');
        }
    }

    public function test_it_quick_add_pill_copies_name_phone_and_email(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider', 'email' => 'jane@example.com']);
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_it')
            ->set('itMode', 'inhouse')
            ->assertSee('reveal-in border border-[#eef2f6] rounded-xl bg-[#f8fbfd] p-4')
            ->assertSee('wire:key="it-details-inhouse"', false)
            ->set('complianceOfficerName', 'Alex Compliance')
            ->set('complianceOfficerPhone', '(555) 555-0199')
            ->set('complianceOfficerEmail', 'alex@example.com');

        $this->assertSame(
            [
                ['source' => 'you', 'label' => 'You (Jane Provider)'],
                ['source' => 'complianceOfficer', 'label' => 'Alex Compliance'],
            ],
            $component->instance()->quickAddOptionsForIt()
        );

        $component->call('copyItContact', 'complianceOfficer')
            ->assertSet('itContactName', 'Alex Compliance')
            ->assertSet('itContactPhone', '(555) 555-0199')
            ->assertSet('itContactEmail', 'alex@example.com')
            ->set('itMode', 'vendor')
            ->assertSee('reveal-in rounded-xl border border-[#dbe4ee] bg-[#f8fbfd] p-4')
            ->assertSee('wire:key="it-details-vendor"', false)
            ->assertSee('Company name');
    }

    public function test_leadership_quick_add_dedupes_a_shared_name_and_joins_its_roles(): void
    {
        $user = User::factory()->create(['name' => 'Muhammad Maaz']);
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_leadership')
            ->set('complianceOfficerName', 'Muhammad Maaz')
            ->set('hipaaPrivacyOfficerName', 'Muhammad Maaz')
            ->set('hipaaSecurityOfficerName', 'Muhammad Maaz')
            ->set('releaseOfInfoOfficerName', 'Muhammad Maaz');

        // One pill for the shared name, not one per role/account-holder match.
        $roster = $component->get('knownTeamRoster');
        $this->assertCount(1, $roster);
        $this->assertSame('Muhammad Maaz', $roster[0]['name']);
        $this->assertSame(
            'HIPAA Privacy Officer, HIPAA Security Officer, Release of Information Officer, Compliance Officer',
            $roster[0]['roles']
        );

        $component->call('quickAddMember', 'committee', 'Muhammad Maaz', $roster[0]['roles']);

        $this->assertSame('Muhammad Maaz', $component->get('complianceCommitteeMembers')[0]['name']);
        $this->assertSame(
            'HIPAA Privacy Officer, HIPAA Security Officer, Release of Information Officer, Compliance Officer',
            $component->get('complianceCommitteeMembers')[0]['title']
        );
    }

    public function test_leadership_quick_add_lists_distinct_names_with_their_own_single_role(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $roster = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_leadership')
            ->set('complianceOfficerName', 'Jane Provider')
            ->set('hipaaPrivacyOfficerName', 'Alex Privacy')
            ->set('hipaaSecurityOfficerName', 'Sam Security')
            ->get('knownTeamRoster');

        $byName = collect($roster)->keyBy('name');
        $this->assertSame('Compliance Officer', $byName['Jane Provider']['roles']);
        $this->assertSame('HIPAA Privacy Officer', $byName['Alex Privacy']['roles']);
        $this->assertSame('HIPAA Security Officer', $byName['Sam Security']['roles']);
    }

    // ── Questions ─────────────────────────────────────────────────────────

    private function advanceToQuestions(User $user, Order $order): Testable
    {
        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_practice')
            ->set('legalPracticeName', 'Sunrise Family Medicine LLC')
            ->set('mainPhone', '(555) 555-0100')
            ->set('mainEmail', 'jane@example.com')
            ->set('practiceLocations', ['123 Main St'])
            ->call('continueFromPractice')
            ->set('complianceOfficerName', 'Jane Provider')
            ->set('complianceOfficerPhone', '(555) 555-0100')
            ->set('complianceOfficerEmail', 'jane@example.com')
            ->set('hipaaPrivacyOfficerName', 'Jane Provider')
            ->set('hipaaPrivacyOfficerPhone', '(555) 555-0100')
            ->set('hipaaPrivacyOfficerEmail', 'jane@example.com')
            ->set('hipaaSecurityOfficerName', 'Jane Provider')
            ->set('hipaaSecurityOfficerPhone', '(555) 555-0100')
            ->set('hipaaSecurityOfficerEmail', 'jane@example.com')
            ->set('releaseOfInfoOfficerName', 'Jane Provider')
            ->set('releaseOfInfoOfficerPhone', '(555) 555-0100')
            ->set('releaseOfInfoOfficerEmail', 'jane@example.com')
            ->call('continueFromOfficers')
            ->set('itMode', 'vendor')
            ->set('itVendorName', 'Acme IT')
            ->set('itContactPhone', '(555) 555-0200')
            ->set('itContactEmail', 'it@example.com')
            ->call('continueFromIt')
            ->set('usesEhcpHotline', true)
            ->call('continueFromHotline')
            ->set('committeeNone', true)
            ->set('boardMode', 'owners')
            ->set('complianceGoverningBoardMembers.0.name', 'Jane Provider')
            ->call('continueFromLeadership')
            ->call('setServicesNone')
            ->call('continueFromServices');

        return $this->pickEveryGateTopic($component);
    }

    /** Walks every section's gate screen choosing "Yes" and picking every one of its topics —
     *  the test-suite's stand-in for "answer the whole questionnaire", matching the pre-gate
     *  behavior most of this file's tests were written against. */
    private function pickEveryGateTopic(Testable $component): Testable
    {
        foreach (IntakeSection::orderBy('sort_order')->get() as $section) {
            $questionIds = $section->questions()->orderBy('sort_order')->pluck('id')->all();

            if ($questionIds === []) {
                continue;
            }

            $component->call('chooseGateMode', $section->id, 'some');

            foreach ($questionIds as $questionId) {
                $component->call('toggleGateTopic', $section->id, $questionId);
            }

            $component->call('continueFromGate', $section->id);
        }

        return $component;
    }

    public function test_documented_process_answer_requires_response_text(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $this->advanceToQuestions($user, $order)
            ->set('currentHasDocumentedProcess', true)
            ->set('currentResponse', '')
            ->call('saveCurrentAnswer')
            ->assertHasErrors(['currentResponse']);
    }

    public function test_choosing_no_documented_process_auto_advances_to_the_next_question(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = $this->advanceToQuestions($user, $order);
        $firstQuestionId = $component->get('currentQuestionId');

        $component->call('chooseNoDocumentedProcess')
            ->assertHasNoErrors();

        $this->assertNotSame($firstQuestionId, $component->get('currentQuestionId'));
        $this->assertDatabaseHas('intake_answers', [
            'intake_question_id' => $firstQuestionId,
            'has_documented_process' => false,
            'response' => null,
        ]);
    }

    public function test_answering_with_a_documented_process_saves_the_response_and_advances(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = $this->advanceToQuestions($user, $order);
        $firstQuestionId = $component->get('currentQuestionId');

        $component->set('currentHasDocumentedProcess', true)
            ->set('currentResponse', 'Our board reviews the program quarterly.')
            ->call('saveCurrentAnswer')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('intake_answers', [
            'intake_question_id' => $firstQuestionId,
            'response' => 'Our board reviews the program quarterly.',
            'has_documented_process' => true,
        ]);
        $this->assertNotSame($firstQuestionId, $component->get('currentQuestionId'));
    }

    public function test_skipping_a_question_defers_it_to_the_end_of_the_queue(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = $this->advanceToQuestions($user, $order);
        $firstQuestionId = $component->get('currentQuestionId');

        $component->call('skipCurrentQuestion');
        $secondQuestionId = $component->get('currentQuestionId');
        $this->assertNotSame($firstQuestionId, $secondQuestionId);

        // Answering the next (unskipped) question in order must not bring the skipped one back
        // yet — it's deferred to the end of the queue, not immediately after.
        $component->set('currentHasDocumentedProcess', true)->set('currentResponse', 'Answer two')->call('saveCurrentAnswer');
        $thirdQuestionId = $component->get('currentQuestionId');
        $this->assertNotSame($firstQuestionId, $thirdQuestionId);
        $this->assertNotSame($secondQuestionId, $thirdQuestionId);

        // Only once every other question has been answered does the skipped one come back around.
        $component->set('currentHasDocumentedProcess', true)->set('currentResponse', 'Answer three')->call('saveCurrentAnswer');
        $this->assertSame($firstQuestionId, $component->get('currentQuestionId'));
    }

    public function test_completing_every_question_shows_the_done_screen_without_advancing_yet(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = $this->advanceToQuestions($user, $order);

        $component->set('currentHasDocumentedProcess', true)->set('currentResponse', 'Answer one')->call('saveCurrentAnswer');
        $component->set('currentHasDocumentedProcess', true)->set('currentResponse', 'Answer two')->call('saveCurrentAnswer');
        $component->set('currentHasDocumentedProcess', true)->set('currentResponse', 'Answer three')->call('saveCurrentAnswer');

        // The last answer lands on the "saving" transition screen first — a purely cosmetic,
        // client-timed delay (its own timer calls finishWizard() after the checklist animation),
        // not persisted to wizard_screen since it's not meant to be resumable.
        $component->assertSet('screen', 'saving');
        $this->assertDatabaseCount('intake_answers', 3);

        // Nothing was skipped, so finishWizard() goes straight to Step 3 instead of pausing on
        // the wizard's own "done" screen — matching the reference prototype.
        $component->call('finishWizard')->assertDispatched('intake-wizard-complete');
        $this->assertDatabaseHas('intake_submissions', ['order_id' => $order->id, 'wizard_screen' => 'done']);
    }

    public function test_finishing_with_a_skipped_question_shows_the_done_screen_without_advancing(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = $this->advanceToQuestions($user, $order);
        $firstQuestionId = $component->get('currentQuestionId');

        // A question left skipped at the very end of the queue (e.g. via "Finish questionnaire")
        // means the client didn't answer everything — the done screen should still require a
        // manual "Continue" so they notice and can go back.
        IntakeSubmission::where('order_id', $order->id)->update(['wizard_skipped_question_ids' => [$firstQuestionId]]);

        $component->call('finishWizard')
            ->assertSet('screen', 'done')
            ->assertNotDispatched('intake-wizard-complete');

        $component->call('continueToConfirm')->assertDispatched('intake-wizard-complete');
    }

    public function test_booking_a_specialist_call_persists_it_and_notifies_every_admin(): void
    {
        Mail::fake();

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('openCallDialog')
            ->assertSet('callDialogOpen', true);

        $component->set('callPhone', '+15551234567')
            ->set('callFirstName', 'Dana')
            ->set('callLastName', 'Reyes')
            ->set('callDate', SpecialistCallSettings::firstDate()->toDateString())
            ->set('callSlot', 'morning')
            ->set('callTopic', 'A question in the intake')
            ->set('callNotes', 'Not sure about the HIPAA security section.')
            ->call('bookSpecialistCall')
            ->assertHasNoErrors()
            ->assertSet('callBooked', true);

        $this->assertDatabaseHas('specialist_call_requests', [
            'user_id' => $user->id,
            'order_id' => $order->id,
            'first_name' => 'Dana',
            'last_name' => 'Reyes',
            'call_slot' => 'morning',
            'second_call_date' => null,
            'phone' => '+15551234567',
            'topic' => 'A question in the intake',
            'notes' => 'Not sure about the HIPAA security section.',
        ]);

        Mail::assertQueued(NewSpecialistCallRequestMail::class, fn ($mail) => $mail->hasTo($admin->email));
        $this->assertSame(1, $admin->fresh()->unreadNotifications()->count());
    }

    public function test_booking_a_specialist_call_requires_a_valid_phone_number(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('openCallDialog')
            ->set('callPhone', 'not-a-phone')
            ->call('bookSpecialistCall')
            ->assertHasErrors(['callPhone']);

        $this->assertDatabaseCount('specialist_call_requests', 0);
    }

    public function test_first_visit_shows_the_intro_screen_before_documents(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('screen', 'intro')
            ->assertSet('returnToScreen', null);

        $component->call('continueFromIntro')->assertSet('screen', 'documents');

        $this->assertDatabaseHas('intake_submissions', [
            'order_id' => $order->id,
        ]);
        $submission = IntakeSubmission::where('order_id', $order->id)->first();
        $this->assertContains('documents', $submission->wizard_reached_screens);
    }

    public function test_intro_screen_checklist_is_tier_aware(): void
    {
        $essentialUser = User::factory()->create();
        Practice::factory()->create(['user_id' => $essentialUser->id]);
        Livewire::actingAs($essentialUser)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeEssentialOrder($essentialUser)->id]])
            ->assertSet('screen', 'intro')
            ->assertSeeText('about 5 minutes')
            ->assertSeeText('Your current policies and training materials')
            ->assertDontSee('Contact details for 4 compliance roles');

        $proUser = User::factory()->create();
        Practice::factory()->create(['user_id' => $proUser->id]);
        Livewire::actingAs($proUser)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeProfessionalOrder($proUser)->id]])
            ->assertSet('screen', 'intro')
            ->assertSeeText('about 15')
            ->assertSeeText('Any current policies, manuals or training materials')
            ->assertSeeText('Contact details for 4 compliance roles')
            ->assertSeeText('Compliance Committee and owners or board')
            ->assertDontSee('Employee manual and encounter list');

        $advUser = User::factory()->create();
        Practice::factory()->create(['user_id' => $advUser->id]);
        Livewire::actingAs($advUser)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$this->makeAdvancedOrder($advUser)->id]])
            ->assertSet('screen', 'intro')
            ->assertSeeText('about 20')
            ->assertSeeText('Employee manual and encounter list');
    }

    public function test_the_first_intro_screen_has_a_back_to_checkout_button_that_fires_the_event(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('screen', 'intro')
            ->assertSee('Back to checkout')
            ->assertSeeHtml('data-back-to-checkout')
            ->assertSeeHtml('go-to-payment-step');
    }

    public function test_the_static_what_you_need_recap_has_no_back_to_checkout_button(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'documents')
            ->call('viewWhatYouNeed')
            ->assertSet('screen', 'intro')
            ->assertDontSee('Back to checkout');
    }

    public function test_a_later_visit_skips_the_intro_screen(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'wizard_screen' => 'b_profile',
            'wizard_reached_screens' => ['documents', 'b_profile'],
        ]);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('screen', 'b_profile');
    }

    public function test_what_you_need_reopens_the_intro_as_a_static_recap_and_returns(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'wizard_screen' => 'b_profile',
            'wizard_reached_screens' => ['documents', 'b_profile'],
        ]);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('screen', 'b_profile')
            ->call('viewWhatYouNeed')
            ->assertSet('screen', 'intro')
            ->assertSet('returnToScreen', 'b_profile')
            ->assertSeeText('Your intake is ready')
            ->assertSeeInOrder(['Back', 'to the questions'])
            ->call('backToQuestions')
            ->assertSet('screen', 'b_profile')
            ->assertSet('returnToScreen', null);
    }

    public function test_back_on_the_documents_screen_opens_the_checklist_with_a_full_bar(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeEssentialOrder($user);

        IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'wizard_screen' => 'documents',
            'wizard_reached_screens' => ['documents'],
        ]);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('screen', 'documents')
            ->assertSeeHtml('wire:click="viewWhatYouNeed"')
            ->assertDontSeeHtml('go-to-payment-step')
            ->call('viewWhatYouNeed')
            ->assertSet('screen', 'intro')
            ->assertSet('returnToScreen', 'documents')
            ->assertSeeHtml('style="width: 100%"')
            ->call('backToQuestions')
            ->assertSet('screen', 'documents');
    }

    public function test_resuming_a_draft_submission_reloads_the_saved_screen_and_answers(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $submission = IntakeSubmission::factory()->create([
            'order_id' => $order->id,
            'status' => IntakeSubmissionStatus::Draft,
            'wizard_screen' => 'question',
            'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo', 'team', 'section:'.IntakeSection::first()->id],
        ]);
        $question = IntakeQuestion::orderBy('sort_order')->first();
        $submission->intakeAnswers()->create([
            'intake_question_id' => $question->id,
            'response' => 'Already answered on a previous visit.',
            'has_documented_process' => true,
            'answered_at' => now(),
        ]);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->assertSet('screen', 'question');
    }

    public function test_stepping_through_the_wizard_does_not_query_the_settings_table(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro');

        $settingsQueries = 0;
        DB::listen(function ($query) use (&$settingsQueries) {
            if (str_contains($query->sql, 'from `settings`') || str_contains($query->sql, 'from "settings"')) {
                $settingsQueries++;
            }
        });

        $component->call('continueFromDocuments', true)->call('continueFromProfile', true);

        $this->assertSame(0, $settingsQueries, 'The call-booking dialog settings must only be read while the dialog is open.');

        $component->call('openCallDialog');
        $this->assertGreaterThan(0, $settingsQueries);
    }

    public function test_the_specialty_dropdown_starts_on_the_placeholder_and_must_be_chosen(): void
    {
        $user = User::factory()->create();
        $order = $this->makeEssentialOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->call('continueFromDocuments', true)
            ->assertSet('screen', 'b_profile')
            ->assertSet('specialty', '')
            ->assertSee('Select your specialty');

        $component->set('practiceName', 'Riverside Family Medicine')
            ->set('billableProviders', 2)
            ->call('continueFromProfile')
            ->assertHasErrors(['specialty']);
    }

    public function test_a_specialty_from_the_partner_that_is_not_in_our_list_stays_selected(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'specialty' => 'Exercise Physiology']);
        $order = $this->makeEssentialOrder($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->call('continueFromDocuments', true)
            ->assertSet('specialty', 'Exercise Physiology')
            ->assertSeeHtml('<option value="Exercise Physiology" selected>Exercise Physiology</option>');
    }

    /** A finished Essential intake: every screen reached, position 'done'. */
    private function finishedIntake(User $user, string $screen = 'done'): IntakeSubmission
    {
        Practice::factory()->create(['user_id' => $user->id, 'name' => 'Clinic LLC', 'source_system' => null]);

        return IntakeSubmission::factory()->create([
            'order_id' => $this->makeEssentialOrder($user)->id,
            'wizard_screen' => $screen,
            'wizard_reached_screens' => ['documents', 'b_profile', 'b_providers', 'b_address', 'b_logo', 't_practice', 't_officers', 't_it', 't_hotline', 't_leadership', 'services'],
        ]);
    }

    private function fillPracticeScreen(Testable $wizard): Testable
    {
        return $wizard
            ->set('legalPracticeName', 'Clinic LLC')
            ->set('dbaName', 'Clinic Care')
            ->set('mainPhone', '(555) 555-5555')
            ->set('mainEmail', 'office@clinic.test')
            ->set('practiceLocations', ['1 Main St']);
    }

    public function test_editing_one_screen_of_a_finished_intake_keeps_it_finished_and_returns_to_step_3(): void
    {
        $user = User::factory()->create();
        $submission = $this->finishedIntake($user);

        $wizard = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$submission->order_id], 'editScreen' => 't_practice'])
            ->assertSet('screen', 't_practice')
            ->assertSet('returnToReview', true);

        // Opening the screen did not move the saved position.
        $this->assertSame('done', $submission->fresh()->wizard_screen);

        // A screen that does not validate stays open, and the intake is still finished.
        $wizard->set('legalPracticeName', ' ')->call('continueFromPractice')
            ->assertNotDispatched('intake-wizard-complete');
        $this->assertSame('done', $submission->fresh()->wizard_screen);

        $this->fillPracticeScreen($wizard)->call('continueFromPractice')
            ->assertHasNoErrors()
            ->assertDispatched('intake-wizard-complete');

        $this->assertSame('done', $submission->fresh()->wizard_screen);
        $this->assertSame('Clinic Care', $user->practice->fresh()->dba_name);
    }

    public function test_going_back_during_an_edit_of_a_finished_intake_keeps_it_finished(): void
    {
        $user = User::factory()->create();
        $submission = $this->finishedIntake($user);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$submission->order_id], 'editScreen' => 't_officers'])
            ->call('backToPractice')
            ->assertSet('screen', 't_practice');

        $this->assertSame('done', $submission->fresh()->wizard_screen);
    }

    public function test_an_edit_link_on_an_unfinished_intake_still_moves_through_the_wizard(): void
    {
        $user = User::factory()->create();
        $submission = $this->finishedIntake($user, 't_it');

        $wizard = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$submission->order_id], 'editScreen' => 't_practice'])
            ->assertSet('returnToReview', false);

        $this->fillPracticeScreen($wizard)->call('continueFromPractice')
            ->assertHasNoErrors()
            ->assertNotDispatched('intake-wizard-complete')
            ->assertSet('screen', 't_officers');

        $this->assertSame('t_officers', $submission->fresh()->wizard_screen);
    }

    public function test_the_edit_flag_cannot_be_set_from_the_browser(): void
    {
        $user = User::factory()->create();
        $submission = $this->finishedIntake($user, 't_it');

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$submission->order_id]])
            ->set('returnToReview', true);
    }

    // ── QA validation fixes (Dec 18) ─────────────────────────────────────

    private function qaOfficersScreen(): array
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 't_officers');

        foreach (['complianceOfficer', 'hipaaPrivacyOfficer', 'hipaaSecurityOfficer', 'releaseOfInfoOfficer'] as $prefix) {
            $component->set("{$prefix}Name", 'Jane Provider')
                ->set("{$prefix}Phone", '(732) 555-0148')
                ->set("{$prefix}Email", 'jane@practice.com');
        }

        return [$component, $user];
    }

    public function test_officer_names_reject_digits_symbols_and_blank_values(): void
    {
        foreach (['J4ne 99', '@@@', '   ', '12345'] as $bad) {
            [$component] = $this->qaOfficersScreen();
            $component->set('complianceOfficerName', $bad)
                ->call('continueFromOfficers')
                ->assertHasErrors(['complianceOfficerName'])
                ->assertSet('screen', 't_officers');
        }

        [$component, $user] = $this->qaOfficersScreen();
        $component->set('complianceOfficerName', "Mary-Anne O'Neil Jr.")
            ->call('continueFromOfficers')
            ->assertHasNoErrors()
            ->assertSet('screen', 't_it');
    }

    public function test_a_name_is_checked_when_the_client_leaves_the_field(): void
    {
        [$component] = $this->qaOfficersScreen();
        $component->set('hipaaPrivacyOfficerName', 'Bob 123')
            ->assertHasErrors(['hipaaPrivacyOfficerName'])
            ->set('hipaaPrivacyOfficerName', 'Bob Smith')
            ->assertHasNoErrors(['hipaaPrivacyOfficerName']);
    }

    public function test_officer_phone_with_an_impossible_area_code_is_rejected_and_the_error_clears_once_fixed(): void
    {
        [$component] = $this->qaOfficersScreen();
        $component->set('complianceOfficerPhone', '(054) 555-0148')
            ->assertHasErrors(['complianceOfficerPhone'])
            ->call('continueFromOfficers')
            ->assertHasErrors(['complianceOfficerPhone'])
            ->assertSet('screen', 't_officers')
            ->set('complianceOfficerPhone', '(732) 555-0148')
            ->assertHasNoErrors(['complianceOfficerPhone'])
            ->call('continueFromOfficers')
            ->assertHasNoErrors()
            ->assertSet('screen', 't_it');
    }

    public function test_it_contact_name_and_vendor_name_are_validated(): void
    {
        [$component] = $this->qaOfficersScreen();
        $component->call('continueFromOfficers')
            ->set('itMode', 'vendor')
            ->set('itVendorName', '!!!')
            ->set('itContactName', 'Sam 9')
            ->set('itContactPhone', '(732) 555-0148')
            ->set('itContactEmail', 'it@vendor.com')
            ->call('continueFromIt')
            ->assertHasErrors(['itVendorName', 'itContactName'])
            ->set('itVendorName', 'Acme IT & Co. 24')
            ->set('itContactName', 'Sam Lee')
            ->call('continueFromIt')
            ->assertHasNoErrors();
    }

    public function test_committee_and_board_names_and_titles_are_validated(): void
    {
        [$component] = $this->qaOfficersScreen();
        $component->set('screen', 't_leadership')
            ->set('boardMode', 'owners')
            ->set('complianceCommitteeMembers', [['name' => 'Al 7', 'title' => '###']])
            ->set('complianceGoverningBoardMembers', [['name' => 'Dr. Jo Park', 'title' => 'Chair']])
            ->call('continueFromLeadership')
            ->assertHasErrors(['complianceCommitteeMembers.0.name', 'complianceCommitteeMembers.0.title'])
            ->set('complianceCommitteeMembers', [['name' => 'Al Reed', 'title' => 'Office manager']])
            ->call('continueFromLeadership')
            ->assertHasNoErrors();
    }

    public function test_none_of_these_apply_and_services_never_coexist(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->set('screen', 'services')
            ->call('toggleAllServices');

        $this->assertNotSame([], $component->instance()->currentSubmission->wizard_selected_services);

        $component->call('setServicesNone');
        $this->assertSame([], $component->instance()->currentSubmission->wizard_selected_services);

        $component->call('toggleService', 'lab');
        $this->assertSame(['lab'], $component->instance()->currentSubmission->wizard_selected_services);

        // Taking the one service off again leaves nothing chosen, not "none of these apply".
        $component->call('toggleService', 'lab');
        $this->assertNull($component->instance()->currentSubmission->wizard_selected_services);
        $component->call('continueFromServices')->assertHasErrors(['services']);

        $component->call('setServicesNone')->call('setServicesNone');
        $this->assertNull($component->instance()->currentSubmission->wizard_selected_services);
    }

    public function test_a_one_character_process_description_is_rejected(): void
    {
        $fixture = $this->seedGatedQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('setServicesNone')
            ->call('continueFromServices')
            ->call('chooseGateMode', $fixture['sectionSecurity']->id, 'some')
            ->call('toggleGateTopic', $fixture['sectionSecurity']->id, $fixture['passwordsQuestion']->id)
            ->call('continueFromGate', $fixture['sectionSecurity']->id)
            ->set('currentResponse', 'a')
            ->call('chooseDocumentedProcess')
            ->call('saveCurrentAnswer')
            ->assertHasErrors(['currentResponse']);

        $this->assertDatabaseMissing('intake_answers', ['intake_question_id' => $fixture['passwordsQuestion']->id, 'response' => 'a']);

        $component->set('currentResponse', 'We rotate passwords every 90 days.')
            ->call('saveCurrentAnswer')
            ->assertHasNoErrors();
    }

    /** QA: Billing & audits went from 75% to 72% when a 4th topic was ticked. */
    public function test_ticking_topics_never_moves_the_progress_back(): void
    {
        $this->seedWorkflowQuestions();
        $section = IntakeSection::firstOrFail();

        foreach (range(3, 10) as $n) {
            IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => $n, 'title' => "Topic {$n}"]);
        }

        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = Livewire::actingAs($user)
            ->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]])
            ->call('continueFromIntro')
            ->call('chooseGateMode', $section->id, 'some');

        $key = 'intake_progress_floor.'.$component->instance()->currentSubmission->id;
        $topics = $section->questions()->pluck('id');

        // Whatever point the client had reached, and both ticking and unticking.
        foreach ([15 / 21, 17 / 23, 0.5, 0.62, 0.87] as $reached) {
            session([$key => $reached]);
            $seen = [];

            foreach ([...$topics, ...$topics] as $topic) {
                $component->call('toggleGateTopic', $section->id, $topic);
                preg_match('/(\d+)% complete/', $component->html(), $m);
                $seen[] = (int) $m[1];
            }

            $this->assertSame((int) floor($reached * 100), $seen[0]);
            $this->assertSame(collect($seen)->sort()->values()->all(), $seen, 'Progress went back: '.implode(', ', $seen));
        }
    }

    public function test_a_process_description_that_is_too_short_is_flagged_on_leaving_the_field(): void
    {
        $this->seedWorkflowQuestions();
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $order = $this->makeProfessionalOrder($user);

        $component = $this->advanceToQuestions($user, $order)
            ->call('chooseDocumentedProcess')
            ->assertSeeHtml('wire:model.live.blur="currentResponse"')
            ->set('currentResponse', 'a')
            ->assertHasErrors(['currentResponse'])
            ->assertSee('at least 10 characters')
            ->set('currentResponse', 'The office manager reviews every contract yearly.')
            ->assertHasNoErrors()
            // A missing answer is reported on Continue, like every other field.
            ->set('currentResponse', '')
            ->assertHasNoErrors();

        // The message belongs to this question only.
        $component->set('currentResponse', 'a')
            ->assertHasErrors(['currentResponse'])
            ->call('skipCurrentQuestion')
            ->assertHasNoErrors();
    }
}
