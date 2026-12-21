<?php

namespace Tests\Feature;

use App\Enums\AccountIntakeStatus;
use App\Enums\IntakeSubmissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\ClientSubmissionStatusMail;
use App\Models\Account;
use App\Models\ActivityLog;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\PaymentLog;
use App\Models\Practice;
use App\Models\User;
use App\Services\AccountIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class AccountDetailIntakeTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAccount(IntakeSubmissionStatus $status): array
    {
        $owner = User::factory()->create(['is_practice_admin' => true]);
        $account = Practice::factory()->create(['user_id' => $owner->id])->account;
        $package = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance']);
        $order = Order::factory()->create(['package_id' => $package->id, 'user_id' => $owner->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);
        $submission = IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status, 'submitted_at' => now()]);

        return [$account, $submission, $order];
    }

    private function page(Account $account)
    {
        return Livewire::actingAs(User::factory()->create(['role' => UserRole::Admin]))->test('admin.account-detail', ['account' => $account]);
    }

    public function test_approving_marks_it_approved_and_emails_the_practice(): void
    {
        Mail::fake();
        [$account, $submission] = $this->setUpAccount(IntakeSubmissionStatus::Submitted);

        $this->page($account)->call('approveIntake')->assertSee('Approved');

        $this->assertSame(IntakeSubmissionStatus::Approved, $submission->fresh()->status);
        $this->assertTrue(ActivityLog::where('event_type', 'submission.approved')->exists());
        Mail::assertQueued(ClientSubmissionStatusMail::class);
    }

    public function test_sending_back_needs_notes_and_then_shows_as_sent_back(): void
    {
        Mail::fake();
        [$account, $submission] = $this->setUpAccount(IntakeSubmissionStatus::Submitted);

        $page = $this->page($account)->call('openIntake', 'sendback')->call('saveIntake')->assertHasErrors('note');
        $page->set('notes', 'Please add the NPI')->call('saveIntake')->assertHasNoErrors();

        $this->assertSame(IntakeSubmissionStatus::Rejected, $submission->fresh()->status);
        $this->assertSame('Please add the NPI', $submission->fresh()->reviewer_notes);
        $this->assertSame(AccountIntakeStatus::SentBack, app(AccountIntake::class)->status($account->fresh()));
    }

    public function test_rejecting_closes_the_intake_and_it_can_be_reopened(): void
    {
        [$account] = $this->setUpAccount(IntakeSubmissionStatus::Submitted);

        $page = $this->page($account)->call('openIntake', 'reject')->set('notes', 'Fake NPI and address')->call('saveIntake');
        $this->assertNotNull($account->fresh()->intake_closed_at);
        $this->assertSame(AccountIntakeStatus::Rejected, app(AccountIntake::class)->status($account->fresh()));

        $page->call('reopenIntake');
        $this->assertNull($account->fresh()->intake_closed_at);
        $this->assertSame(AccountIntakeStatus::ReviewPending, app(AccountIntake::class)->status($account->fresh()));
    }

    public function test_an_approved_intake_can_be_sent_back_to_a_draft(): void
    {
        Mail::fake();
        [$account, $submission] = $this->setUpAccount(IntakeSubmissionStatus::Approved);

        $this->page($account)->call('resubmitIntake');

        $this->assertSame(IntakeSubmissionStatus::Draft, $submission->fresh()->status);
    }

    public function test_intake_actions_do_nothing_in_the_wrong_state(): void
    {
        [$account, $submission] = $this->setUpAccount(IntakeSubmissionStatus::Draft);

        $this->page($account)->call('approveIntake')->call('resubmitIntake');

        $this->assertSame(IntakeSubmissionStatus::Draft, $submission->fresh()->status);
    }

    public function test_payment_history_and_orders_modals_list_real_rows_and_export(): void
    {
        [$account, , $order] = $this->setUpAccount(IntakeSubmissionStatus::Draft);
        PaymentLog::factory()->create(['order_id' => $order->id, 'user_id' => $order->user_id, 'package_id' => $order->package_id, 'amount' => 49, 'success' => true, 'transaction_id' => 'TX-1001']);

        $this->page($account)->call('openPayments')->assertSee('Payment history')->assertSee('TX-1001')->assertSee('$49.00')->call('exportPayments')->assertFileDownloaded()
            ->call('openOrders')->assertSee('Orders,')->assertSee('#'.$order->id)->call('exportOrders')->assertFileDownloaded();
    }
}
