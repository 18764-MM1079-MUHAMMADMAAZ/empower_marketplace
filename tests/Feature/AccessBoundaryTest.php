<?php

namespace Tests\Feature;

use App\Enums\AiExtractionStatus;
use App\Enums\DocumentStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\IntakeUploadType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Jobs\GenerateComplianceDocument;
use App\Jobs\ProcessIntakeUpload;
use App\Mail\Concerns\RetriesWhenQueued;
use App\Mail\WelcomeCredentialsMail;
use App\Models\DiscountCode;
use App\Models\GeneratedDocument;
use App\Models\IntakeSubmission;
use App\Models\IntakeUpload;
use App\Models\Order;
use App\Models\OshaLocation;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use App\Services\AccountUsers;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

/** What a browser sends back to a component is never trusted to say whose records it may touch. */
class AccessBoundaryTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Order, 2: IntakeSubmission, 3: Practice} */
    private function client(IntakeSubmissionStatus $status = IntakeSubmissionStatus::Approved): array
    {
        $user = User::factory()->create();
        $practice = Practice::factory()->locked()->create(['user_id' => $user->id]);
        $package = Package::firstWhere('slug', 'professional') ?? Package::factory()->create(['slug' => 'professional', 'is_active' => true]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status]);

        return [$user, $order, $submission, $practice];
    }

    public function test_a_client_cannot_reopen_another_practices_intake_by_changing_the_order_ids(): void
    {
        [, $otherOrder, $otherSubmission] = $this->client(IntakeSubmissionStatus::Rejected);
        [$user] = $this->client();

        Livewire::actingAs($user)->test('portal')
            ->set('orderIds', [$otherOrder->id])
            ->call('reuploadForOrder', $otherOrder->id);

        $this->assertSame(IntakeSubmissionStatus::Rejected, $otherSubmission->fresh()->status);
    }

    public function test_a_guest_cannot_reopen_an_intake(): void
    {
        [, $order, $submission] = $this->client(IntakeSubmissionStatus::Rejected);

        Livewire::test('portal')
            ->set('orderIds', [$order->id])
            ->call('reuploadForOrder', $order->id);

        $this->assertSame(IntakeSubmissionStatus::Rejected, $submission->fresh()->status);
    }

    public function test_only_a_rejected_intake_is_reopened_by_re_upload(): void
    {
        [$user, $order, $submission] = $this->client(IntakeSubmissionStatus::Approved);

        Livewire::actingAs($user)->test('portal')->call('reuploadForOrder', $order->id);

        $this->assertSame(IntakeSubmissionStatus::Approved, $submission->fresh()->status);
    }

    public function test_the_dashboard_does_not_load_another_practices_order(): void
    {
        [, $otherOrder] = $this->client();
        [$user] = $this->client();

        $portal = Livewire::actingAs($user)->test('portal')->set('dashboardOrderId', $otherOrder->id);

        $this->assertNull($portal->instance()->currentOrder);
        $this->assertCount(0, $portal->instance()->generatedDocuments);
    }

    public function test_the_intake_wizard_does_not_open_another_practices_intake(): void
    {
        [, $otherOrder, $otherSubmission] = $this->client();
        $upload = IntakeUpload::factory()->create(['intake_submission_id' => $otherSubmission->id, 'upload_type' => IntakeUploadType::ClientDocumentForReview]);
        [$user, $ownOrder] = $this->client();

        Livewire::actingAs($user)->test('portal.practice-intake-wizard', ['orderIds' => [$ownOrder->id]])
            ->set('orderIds', [$otherOrder->id])
            ->assertForbidden();

        $this->assertNotNull(IntakeUpload::find($upload->id));
    }

    public function test_the_osha_location_dialog_only_writes_to_the_users_own_practice(): void
    {
        [, , , $otherPractice] = $this->client();
        [$user, , , $ownPractice] = $this->client();

        Livewire::actingAs($user)->test('portal.osha-location-modal', ['practiceId' => $otherPractice->id])
            ->assertForbidden();

        Livewire::actingAs($user)->test('portal.osha-location-modal', ['practiceId' => $ownPractice->id])
            ->set('name', 'Main office')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(0, OshaLocation::where('practice_id', $otherPractice->id)->count());
        $this->assertSame(1, OshaLocation::where('practice_id', $ownPractice->id)->count());
    }

    public function test_the_reset_form_does_not_confirm_a_password_guess_without_a_valid_link(): void
    {
        $user = User::factory()->create(['email' => 'client@example.com', 'password' => 'Correct-Horse-99!x']);

        Livewire::test('auth.reset-password-form', ['token' => 'not-a-real-token', 'email' => 'client@example.com'])
            ->set('password', 'Correct-Horse-99!x')->set('password_confirmation', 'Correct-Horse-99!x')
            ->call('resetPassword')
            ->assertDontSee('must be different from your current password')
            ->assertHasErrors('email');

        // With a real link the client is still told to pick a different password.
        Livewire::test('auth.reset-password-form', ['token' => Password::broker()->createToken($user), 'email' => 'client@example.com'])
            ->set('password', 'Correct-Horse-99!x')->set('password_confirmation', 'Correct-Horse-99!x')
            ->call('resetPassword')
            ->assertSee('must be different from your current password');
    }

    public function test_the_reset_form_limits_attempts(): void
    {
        User::factory()->create(['email' => 'client@example.com']);

        $form = Livewire::test('auth.reset-password-form', ['token' => 'not-a-real-token', 'email' => 'client@example.com'])
            ->set('password', 'Another-Guess-12!x')->set('password_confirmation', 'Another-Guess-12!x');

        foreach (range(1, 5) as $attempt) {
            $form->call('resetPassword')->assertDontSee('Too many attempts');
        }

        $form->call('resetPassword')->assertSee('Too many attempts');
    }

    public function test_an_admin_page_left_open_stops_working_once_its_user_is_no_longer_an_admin(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $target = User::factory()->create();

        $page = Livewire::actingAs($admin)->test('admin.users-directory')->set('openId', $target->id);
        $admin->update(['role' => UserRole::Client]);
        $this->actingAs($admin->fresh());

        $page->call('drawerActive', false)->assertForbidden();

        $this->assertTrue((bool) $target->fresh()->is_active);
    }

    public function test_a_client_cannot_start_any_admin_component(): void
    {
        $client = User::factory()->create();

        foreach (glob(resource_path('views/components/admin/*.blade.php')) as $file) {
            $name = 'admin.'.ltrim(basename($file, '.blade.php'), '⚡');

            Livewire::actingAs($client)->test($name)->assertForbidden();
        }
    }

    public function test_seeding_never_changes_an_existing_admins_password(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('role', UserRole::Admin)->firstOrFail();
        $admin->forceFill(['password' => Hash::make('Chosen-By-Admin-42!x')])->save();

        $this->seed(DatabaseSeeder::class);

        $this->assertTrue(Hash::check('Chosen-By-Admin-42!x', $admin->fresh()->password));
        $this->assertSame(6, User::where('role', UserRole::Admin)->count());
    }

    public function test_a_user_whose_login_is_turned_off_is_signed_out_on_their_next_request_of_any_kind(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $this->actingAs($user)->get(route('account'))->assertRedirect(route('home'));
        $this->assertGuest();

        // A page that was already open talks to Livewire, not to a page route.
        $this->actingAs($user)->post(app('livewire')->getUpdateUri(), [])->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_turning_a_login_off_ends_that_users_sessions(): void
    {
        config(['session.driver' => 'database']);
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $user = User::factory()->create();
        $other = User::factory()->create();

        foreach ([$user, $user, $other] as $i => $owner) {
            DB::table('sessions')->insert(['id' => "session-{$i}", 'user_id' => $owner->id, 'payload' => '', 'last_activity' => time()]);
        }

        app(AccountUsers::class)->setActive($user, false, $admin);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }

    public function test_a_discount_code_cannot_be_applied_by_changing_its_id(): void
    {
        $code = DiscountCode::factory()->create(['source' => 'talkehr', 'percentage' => 100]);

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test('portal')->set('appliedDiscountCodeId', $code->id);
    }

    public function test_discount_codes_cannot_be_guessed_without_limit(): void
    {
        $portal = Livewire::test('portal');

        foreach (range(1, 10) as $attempt) {
            $portal->set('discountCodeInput', "GUESS{$attempt}")->call('applyDiscountCode');
            $this->assertStringNotContainsString('Too many attempts', $portal->errors()->first('discountCodeInput'));
        }

        $portal->set('discountCodeInput', 'GUESS11')->call('applyDiscountCode');
        $this->assertStringContainsString('Too many attempts', $portal->errors()->first('discountCodeInput'));
    }

    public function test_work_left_unfinished_by_a_dead_job_is_marked_failed_and_failed_jobs_are_reported_once(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        [, $order, $submission] = $this->client();

        $stuckDocument = GeneratedDocument::factory()->create(['order_id' => $order->id, 'status' => DocumentStatus::Generating]);
        $stuckUpload = IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'ai_extraction_status' => AiExtractionStatus::Processing]);
        $running = IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'ai_extraction_status' => AiExtractionStatus::Processing]);
        GeneratedDocument::whereKey($stuckDocument->id)->update(['updated_at' => now()->subHour()]);
        IntakeUpload::whereKey($stuckUpload->id)->update(['updated_at' => now()->subHour()]);

        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Mail\\WelcomeCredentialsMail']), 'exception' => 'Connection refused', 'failed_at' => now(),
        ]);

        $this->artisan('queue:watch-health')->assertSuccessful();

        $this->assertSame(DocumentStatus::Failed, $stuckDocument->fresh()->status);
        $this->assertSame(AiExtractionStatus::Failed, $stuckUpload->fresh()->ai_extraction_status);
        $this->assertSame(AiExtractionStatus::Processing, $running->fresh()->ai_extraction_status);
        $this->assertSame(2, $admin->notifications()->count());

        // The same failed job is not reported twice.
        $this->artisan('queue:watch-health');
        $this->assertSame(2, $admin->fresh()->notifications()->count());
    }

    public function test_a_job_the_worker_gives_up_on_records_its_own_failure(): void
    {
        [, $order, $submission] = $this->client();
        $upload = IntakeUpload::factory()->create(['intake_submission_id' => $submission->id, 'ai_extraction_status' => AiExtractionStatus::Processing]);
        $document = GeneratedDocument::factory()->create(['order_id' => $order->id, 'status' => DocumentStatus::Generating, 'osha_location_id' => null, 'intake_upload_id' => null]);

        (new ProcessIntakeUpload($upload))->failed(new \RuntimeException('timed out'));
        (new GenerateComplianceDocument($order, $document->document_type))->failed(new \RuntimeException('timed out'));

        $this->assertSame(AiExtractionStatus::Failed, $upload->fresh()->ai_extraction_status);
        $this->assertSame(DocumentStatus::Failed, $document->fresh()->status);
    }

    public function test_queued_emails_are_retried_and_the_welcome_email_is_encrypted_in_the_queue(): void
    {
        $mail = new WelcomeCredentialsMail(User::factory()->create(), 'Temp-Password-1!');

        $this->assertInstanceOf(ShouldBeEncrypted::class, $mail);
        $this->assertSame(3, $mail->tries);
        $this->assertSame([60, 300], $mail->backoff());

        foreach (glob(app_path('Mail/*.php')) as $file) {
            $class = 'App\\Mail\\'.basename($file, '.php');

            if (is_subclass_of($class, ShouldQueue::class)) {
                $this->assertContains(RetriesWhenQueued::class, class_uses_recursive($class), "{$class} is queued but not retried.");
            }
        }
    }
}
