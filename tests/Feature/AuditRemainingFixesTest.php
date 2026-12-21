<?php

namespace Tests\Feature;

use App\Casts\EncryptedWhenStored;
use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\ActivityLog;
use App\Models\DiscountCode;
use App\Models\GeneratedDocument;
use App\Models\IntakeAnswer;
use App\Models\IntakeQuestion;
use App\Models\IntakeSection;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\MoodleClient;
use App\Services\PdfHtml;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** The fixes made on 2026-12-21 for the findings the December 2026 audit had left open. */
class AuditRemainingFixesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Order, 2: IntakeSubmission} */
    private function client(IntakeSubmissionStatus $status, string $wizardScreen = 'done'): array
    {
        $user = User::factory()->create();
        Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::firstWhere('slug', 'professional') ?? Package::factory()->create(['slug' => 'professional', 'is_active' => true]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status, 'wizard_screen' => $wizardScreen]);

        return [$user, $order, $submission];
    }

    // ── H-17 ────────────────────────────────────────────────────────────────

    public function test_the_step_cannot_be_set_from_the_browser_to_one_the_client_has_not_reached(): void
    {
        [$user] = $this->client(IntakeSubmissionStatus::Draft, 'services');

        Livewire::actingAs($user)->test('portal')->set('step', 5)->assertForbidden();
        Livewire::actingAs($user)->test('portal')->set('step', 4)->assertForbidden();
        Livewire::actingAs($user)->test('portal')->set('step', 99)->assertForbidden();

        // A step the client has reached is still fine.
        Livewire::actingAs($user)->test('portal')->set('step', 1)->assertSet('step', 1);
    }

    public function test_the_certifier_on_record_cannot_be_changed_once_the_intake_is_submitted(): void
    {
        [$user, , $submission] = $this->client(IntakeSubmissionStatus::Submitted);
        $submission->update(['certified_by_name' => 'Jon Abbey', 'certified_by_title' => 'Owner']);

        Livewire::actingAs($user)->test('portal')
            ->set('certifiedByName', 'Someone Else')
            ->set('certifiedByTitle', 'Janitor');

        $submission->refresh();
        $this->assertSame('Jon Abbey', $submission->certified_by_name);
        $this->assertSame('Owner', $submission->certified_by_title);
    }

    public function test_an_approved_intake_refuses_every_wizard_request(): void
    {
        [$user, $order, $submission] = $this->client(IntakeSubmissionStatus::Draft, 'services');

        $wizard = Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$order->id]]);

        $submission->update(['status' => IntakeSubmissionStatus::Approved]);

        $wizard->set('practiceName', 'Changed After Approval')->assertForbidden();
    }

    public function test_an_answer_changed_after_certification_is_written_to_the_activity_log(): void
    {
        [$user, $order, $submission] = $this->client(IntakeSubmissionStatus::Draft);
        $section = IntakeSection::firstOrCreate(['key' => 'audit_test'], ['label' => 'Audit test', 'sort_order' => 99]);
        $question = IntakeQuestion::create(['intake_section_id' => $section->id, 'sort_order' => 1, 'title' => 'How do you handle complaints?']);

        // Before certification: nothing is logged.
        $answer = IntakeAnswer::create(['intake_submission_id' => $submission->id, 'intake_question_id' => $question->id, 'response' => 'First', 'has_documented_process' => true]);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => IntakeAnswer::CHANGED_AFTER_CERTIFICATION]);

        $submission->update(['status' => IntakeSubmissionStatus::UnderReview]);
        $this->actingAs($user);

        // Saved without a change: still nothing.
        $answer->fresh()->update(['response' => 'First']);
        $this->assertDatabaseMissing('activity_logs', ['event_type' => IntakeAnswer::CHANGED_AFTER_CERTIFICATION]);

        $answer->fresh()->update(['response' => 'Second']);

        $log = ActivityLog::where('event_type', IntakeAnswer::CHANGED_AFTER_CERTIFICATION)->sole();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($order->id, $log->order_id);
        $this->assertSame($question->id, $log->metadata['intake_question_id']);
        $this->assertStringNotContainsString('Second', json_encode($log->getAttributes()));
    }

    // ── M-28 ────────────────────────────────────────────────────────────────

    public function test_the_last_use_of_a_discount_code_can_only_be_taken_once(): void
    {
        $code = DiscountCode::factory()->create(['max_uses' => 1, 'used_count' => 0]);
        $sameCodeInAnotherRequest = DiscountCode::findOrFail($code->id);

        $this->assertTrue($code->claimUse());
        $this->assertFalse($sameCodeInAnotherRequest->claimUse());
        $this->assertSame(1, $code->fresh()->used_count);

        $unlimited = DiscountCode::factory()->create(['max_uses' => null, 'used_count' => 7]);
        $this->assertTrue($unlimited->claimUse());
        $this->assertSame(8, $unlimited->fresh()->used_count);
    }

    public function test_a_generated_document_row_is_created_once(): void
    {
        [, $order] = $this->client(IntakeSubmissionStatus::Submitted);
        $type = DocumentType::cases()[0];
        $keys = ['order_id' => $order->id, 'document_type' => $type, 'osha_location_id' => null, 'intake_upload_id' => null];

        $first = GeneratedDocument::firstOrCreateOnce($keys, ['status' => DocumentStatus::Pending]);
        $second = GeneratedDocument::firstOrCreateOnce($keys, ['status' => DocumentStatus::Pending]);

        $this->assertTrue($first->is($second));
        $this->assertSame(1, GeneratedDocument::where('order_id', $order->id)->count());
    }

    // ── M-31 ────────────────────────────────────────────────────────────────

    public function test_the_card_token_and_tax_id_are_encrypted_in_the_database_and_old_plain_values_still_read(): void
    {
        [$user, $order] = $this->client(IntakeSubmissionStatus::Draft);

        $order->update(['clover_card_token' => '4111114281501111']);
        $user->practice->update(['tax_id' => '12-3456789']);

        $storedToken = DB::table('orders')->where('id', $order->id)->value('clover_card_token');
        $storedTaxId = DB::table('practices')->where('user_id', $user->id)->value('tax_id');

        $this->assertNotSame('4111114281501111', $storedToken);
        $this->assertNotSame('12-3456789', $storedTaxId);
        $this->assertLessThanOrEqual(255, strlen($storedToken));
        $this->assertLessThanOrEqual(255, strlen($storedTaxId));
        $this->assertSame('4111114281501111', $order->fresh()->clover_card_token);
        $this->assertSame('12-3456789', $user->practice->fresh()->tax_id);

        // Saving the same value again is not a change (encrypting twice gives different text).
        $fresh = $order->fresh();
        $fresh->clover_card_token = '4111114281501111';
        $this->assertFalse($fresh->isDirty('clover_card_token'));

        // A row written before the columns were encrypted.
        DB::table('orders')->where('id', $order->id)->update(['clover_card_token' => '4000001234567899']);
        DB::table('practices')->where('user_id', $user->id)->update(['tax_id' => '98-7654321']);

        $this->assertSame('4000001234567899', $order->fresh()->clover_card_token);
        $this->assertSame('98-7654321', $user->practice->fresh()->tax_id);

        $this->artisan('security:encrypt-stored-values', ['--dry-run' => true])
            ->expectsOutputToContain('orders.clover_card_token: 1 would be encrypted')
            ->assertSuccessful();
        $this->assertSame('4000001234567899', DB::table('orders')->where('id', $order->id)->value('clover_card_token'));

        $this->artisan('security:encrypt-stored-values')
            ->expectsOutputToContain('orders.clover_card_token: 1 encrypted')
            ->expectsOutputToContain('practices.tax_id: 1 encrypted')
            ->assertSuccessful();

        $this->assertTrue(EncryptedWhenStored::isEncrypted(DB::table('orders')->where('id', $order->id)->value('clover_card_token')));
        $this->assertSame('4000001234567899', $order->fresh()->clover_card_token);
        $this->assertSame('98-7654321', $user->practice->fresh()->tax_id);

        // Running it again changes nothing.
        $this->artisan('security:encrypt-stored-values')->expectsOutputToContain('orders.clover_card_token: 0 encrypted')->assertSuccessful();
    }

    // ── M-07 ────────────────────────────────────────────────────────────────

    public function test_scripts_need_a_nonce_when_debug_is_off(): void
    {
        config(['app.debug' => false, 'app.csp_script_nonce' => true]);

        $response = $this->get(route('login'))->assertOk();
        preg_match('/script-src ([^;]+)/', (string) $response->headers->get('Content-Security-Policy'), $m);

        $this->assertStringNotContainsString("'unsafe-inline'", $m[1]);
        $this->assertMatchesRegularExpression("/'nonce-([A-Za-z0-9+\/=_-]{20,})'/", $m[1]);

        preg_match("/'nonce-([^']+)'/", $m[1], $nonce);
        $this->assertStringContainsString('nonce="'.$nonce[1].'"', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/\son(click|error|load|keydown)="/', $response->getContent());

        // A new value for every response.
        preg_match("/'nonce-([^']+)'/", (string) $this->get(route('login'))->headers->get('Content-Security-Policy'), $second);
        $this->assertNotSame($nonce[1], $second[1]);
    }

    public function test_the_script_nonce_can_be_switched_off(): void
    {
        config(['app.debug' => false, 'app.csp_script_nonce' => false]);

        $this->assertStringContainsString("script-src 'self' 'unsafe-inline'", (string) $this->get(route('login'))->headers->get('Content-Security-Policy'));
    }

    // ── S3-01 ───────────────────────────────────────────────────────────────

    public function test_pdf_html_never_points_at_another_server(): void
    {
        $clean = PdfHtml::withoutRemoteResources(
            '<p>Kept</p><img src="http://169.254.169.254/latest/meta-data"><img src=//evil.test/x.png>'
            .'<img src="php://filter/resource=/etc/passwd"><link rel="stylesheet" href="https://evil.test/a.css">'
            .'<p style="background:url(https://evil.test/b.png)">Styled</p><img src="/var/www/public/images/logo.png" height="24">'
            .'<img src="E:\\site\\public\\images\\logo.png">'
        );

        $this->assertStringNotContainsString('169.254.169.254', $clean);
        $this->assertStringNotContainsString('evil.test', $clean);
        $this->assertStringNotContainsString('php://', $clean);
        $this->assertStringContainsString('<p>Kept</p>', $clean);
        $this->assertStringContainsString('Styled', $clean);
        $this->assertStringContainsString('src="/var/www/public/images/logo.png"', $clean);
        $this->assertStringContainsString('src="E:\\site\\public\\images\\logo.png"', $clean);
    }

    // ── M-21 ────────────────────────────────────────────────────────────────

    public function test_lms_setup_inside_a_page_stops_when_its_time_is_used_up(): void
    {
        Http::fake(['*' => Http::response(['ok' => true])]);
        config(['services.moodle.base_url' => 'https://lms.test', 'services.moodle.token' => 'token']);

        $client = app(MoodleClient::class);

        $this->assertSame(['ok' => true], $client->within(20)->call('core_webservice_get_site_info'));

        try {
            $client->within(0)->call('core_webservice_get_site_info');
            $this->fail('A call was started after the time allowed had passed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('time allowed', $e->getMessage());
        }

        // The budget belongs to the copy: the shared client is not limited.
        $this->assertSame(['ok' => true], $client->call('core_webservice_get_site_info'));
        Http::assertSentCount(2);
    }
}
