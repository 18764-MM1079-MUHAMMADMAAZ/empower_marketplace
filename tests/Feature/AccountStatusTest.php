<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Jobs\SyncLmsAccess;
use App\Mail\WelcomeCredentialsMail;
use App\Models\Practice;
use App\Models\User;
use App\Services\AccountStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Suspending or inactivating an account, and the first / last / phone fields on users. */
class AccountStatusTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin]);
    }

    private function member(): User
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);

        return $user->fresh();
    }

    public function test_changing_status_records_the_reason_and_logs_it(): void
    {
        Bus::fake();
        $user = $this->member();
        $admin = $this->admin();

        app(AccountStatusService::class)->change($user->account, AccountStatus::Suspended, 'Payment failed', null, $admin);

        $account = $user->account()->first();
        $this->assertSame(AccountStatus::Suspended, $account->status);
        $this->assertSame('Payment failed', $account->status_reason);
        $this->assertSame($admin->id, $account->status_changed_by);
        $this->assertDatabaseHas('activity_logs', ['event_type' => 'account.suspended', 'user_id' => $admin->id]);
    }

    public function test_the_reason_must_be_valid_and_other_needs_a_note(): void
    {
        $user = $this->member();

        try {
            app(AccountStatusService::class)->change($user->account, AccountStatus::Suspended, 'Because', null, $this->admin());
            $this->fail('Expected a validation error');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }

        $this->expectException(ValidationException::class);
        app(AccountStatusService::class)->change($user->account, AccountStatus::Inactive, 'Other', ' ', $this->admin());
    }

    public function test_a_suspended_account_cannot_sign_in_but_reactivating_restores_it(): void
    {
        $user = $this->member();
        $service = app(AccountStatusService::class);

        $service->change($user->account, AccountStatus::Suspended, 'Payment failed', null, $this->admin());
        $this->assertStringContainsString('suspended', $user->fresh()->signInBlockMessage());

        $service->change($user->fresh()->account, AccountStatus::Active, 'Payment received', null, $this->admin());
        $this->assertNull($user->fresh()->signInBlockMessage());
    }

    public function test_a_signed_in_user_is_signed_out_when_their_account_is_suspended(): void
    {
        $user = $this->member();
        $this->actingAs($user)->get('/')->assertOk();

        $user->account->update(['status' => AccountStatus::Suspended]);

        $this->actingAs($user->fresh())->get('/')->assertRedirect(route('home'));
        $this->assertGuest();
    }

    public function test_admins_are_never_blocked(): void
    {
        $admin = $this->admin();
        Practice::factory()->create(['user_id' => $admin->id])->account->update(['status' => AccountStatus::Suspended]);

        $this->assertNull($admin->fresh()->signInBlockMessage());
    }

    public function test_changing_status_resyncs_lms_for_users_who_have_it(): void
    {
        Bus::fake();
        $user = $this->member();
        $user->forceFill(['moodle_user_id' => 99])->save();

        app(AccountStatusService::class)->change($user->account, AccountStatus::Suspended, 'Payment failed', null, $this->admin());

        Bus::assertDispatched(SyncLmsAccess::class);
    }

    public function test_name_and_first_last_stay_in_step(): void
    {
        $user = User::factory()->create(['name' => 'Jane Q Public']);
        $this->assertSame('Jane', $user->first_name);
        $this->assertSame('Q Public', $user->last_name);

        $user->update(['first_name' => 'Janet', 'last_name' => 'Doe', 'phone' => '555-0100']);
        $this->assertSame('Janet Doe', $user->fresh()->name);
        $this->assertSame('555-0100', $user->fresh()->phone);
    }

    public function test_welcome_and_sent_back_emails_are_logged_against_the_account(): void
    {
        $user = $this->member();

        Mail::to($user->email)->send(new WelcomeCredentialsMail($user, 'x'));

        $this->assertDatabaseHas('intake_emails', [
            'user_id' => $user->id,
            'account_id' => $user->account->id,
            'kind' => 'Invitation',
        ]);
    }
}
