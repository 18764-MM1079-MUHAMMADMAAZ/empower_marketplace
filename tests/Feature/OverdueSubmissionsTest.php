<?php

namespace Tests\Feature;

use App\Enums\IntakeSubmissionStatus;
use App\Enums\UserRole;
use App\Models\IntakeSubmission;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** A submission still waiting after the "3–5 business days" promised to the client is flagged. */
class OverdueSubmissionsTest extends TestCase
{
    use RefreshDatabase;

    private function submission(IntakeSubmissionStatus $status, ?Carbon $submittedAt, string $practice = 'Riverside Family Medicine'): IntakeSubmission
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'name' => $practice]);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => (Package::first() ?? Package::factory()->create())->id]);

        return IntakeSubmission::factory()->create(['order_id' => $order->id, 'status' => $status, 'submitted_at' => $submittedAt, 'wizard_screen' => 'done']);
    }

    public function test_only_a_waiting_submission_past_five_weekdays_is_overdue(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00'); // a Wednesday

        $late = $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDays(10));
        $onTime = $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDays(2));
        $approved = $this->submission(IntakeSubmissionStatus::Approved, now()->subDays(30));
        $rejected = $this->submission(IntakeSubmissionStatus::Rejected, now()->subDays(30));
        $draft = $this->submission(IntakeSubmissionStatus::Draft, null);

        $this->assertTrue($late->isOverdue());
        $this->assertFalse($onTime->isOverdue());
        $this->assertFalse($approved->isOverdue());
        $this->assertFalse($rejected->isOverdue());
        $this->assertFalse($draft->isOverdue());
        $this->assertSame([$late->id], IntakeSubmission::overdue()->pluck('id')->all());

        // Weekends don't count: submitted Wednesday, due the following Wednesday.
        $this->assertSame('2026-12-23', $this->submission(IntakeSubmissionStatus::Submitted, now())->reviewDueAt()->toDateString());
    }

    public function test_the_nightly_check_tells_the_admins_once_per_overdue_submission(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $late = $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDays(12), 'Late Clinic');
        $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDay(), 'Fresh Clinic');

        $this->artisan('submissions:flag-overdue')->assertSuccessful();

        $notice = $admin->notifications()->first();
        $this->assertNotNull($notice);
        $this->assertSame('Submissions overdue for review', $notice->data['title']);
        $this->assertStringContainsString('Late Clinic', $notice->data['message']);
        $this->assertStringNotContainsString('Fresh Clinic', $notice->data['message']);
        $this->assertNotNull($late->fresh()->overdue_notified_at);

        // The next night it isn't repeated.
        $this->artisan('submissions:flag-overdue')->assertSuccessful();
        $this->assertSame(1, $admin->notifications()->count());
    }

    public function test_the_admin_list_marks_overdue_submissions_and_can_filter_to_them(): void
    {
        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDays(12), 'Late Clinic');
        $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDay(), 'Fresh Clinic');

        $html = Livewire::actingAs($admin)->test('admin.submission-list')->assertSee('Late Clinic')->assertSee('Fresh Clinic')->html();
        $this->assertSame(1, substr_count($html, 'data-overdue'));

        Livewire::actingAs($admin)->test('admin.submission-list')
            ->set('status', 'overdue')
            ->assertSee('Late Clinic')
            ->assertDontSee('Fresh Clinic');
    }

    public function test_the_clients_review_screen_says_when_it_is_taking_longer_than_promised(): void
    {
        $late = $this->submission(IntakeSubmissionStatus::UnderReview, now()->subDays(12));
        $user = $late->order->user;

        Livewire::actingAs($user)->test('portal')->set('step', 4)
            ->assertSeeHtml('data-review-overdue')
            ->assertSee('This is taking longer than the usual')
            ->assertDontSee('We expect to finish by');

        $late->update(['submitted_at' => now()->subDay()]);

        Livewire::actingAs($user)->test('portal')->set('step', 4)
            ->assertDontSeeHtml('data-review-overdue')
            ->assertSee('We expect to finish by');
    }
}
