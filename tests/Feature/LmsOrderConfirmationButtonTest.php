<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesLms;
use Tests\TestCase;

/** Gap 13 (3b) in lms-enrollment-plan.md: "Go to LMS" on the order confirmation, spec §7. */
class LmsOrderConfirmationButtonTest extends TestCase
{
    use FakesLms, RefreshDatabase;

    private function paidStep1(string $slug, array $order = [], array $practice = [], bool $lmsSetUp = false): Testable
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, ...$practice]);

        if ($lmsSetUp) {
            $this->membershipFor($user)->update(['joined_at' => now()]);
        }
        $package = Package::factory()->create(['slug' => $slug, 'annual_price' => 1299, 'is_active' => true]);
        Order::factory()->create([
            'user_id' => $user->id,
            'package_id' => $package->id,
            'status' => OrderStatus::Paid,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
            ...$order,
        ]);

        return Livewire::actingAs($user)->test('portal')->assertSet('step', 1);
    }

    public function test_an_lms_package_shows_the_navy_go_to_lms_button_after_paying(): void
    {
        $this->paidStep1('professional', lmsSetUp: true)
            ->assertSeeHtml('data-order-lms="open"')
            ->assertSeeHtml('data-order-lms-button')
            ->assertSeeHtml('href="'.route('lms.launch').'"')
            ->assertSee('Your courses are ready.');
    }

    public function test_before_picking_a_role_the_button_explains_the_courses_come_straight_after(): void
    {
        $this->paidStep1('advanced')
            ->assertSeeHtml('data-order-lms-button')
            ->assertSee('Pick your role and your courses are added straight away.');
    }

    public function test_essential_shows_the_greyed_button_with_the_upgrade_message(): void
    {
        $this->paidStep1('essential')
            ->assertSeeHtml('data-order-lms="locked"')
            ->assertSeeHtml('data-order-lms-button-locked')
            ->assertDontSeeHtml('data-order-lms-button ')
            ->assertSee('Upgrade to Professional, Advanced or Complete to unlock training.');
    }

    public function test_the_greyed_go_to_lms_buttons_for_essential_go_nowhere(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->hasLmsAccess());

        $header = Livewire::actingAs($user)->test('header-lms-button')->assertSeeHtml('data-lms-button-locked')->html();
        $this->assertStringNotContainsString('#pricing', $header);
        $this->assertDoesNotMatchRegularExpression('/<a[^>]*data-lms-button-locked/', $header);
        $this->assertStringContainsString('aria-disabled="true"', $header);

        $order = $this->paidStep1('essential')->html();
        $this->assertStringNotContainsString('#pricing', $order);
        $this->assertDoesNotMatchRegularExpression('/<a[^>]*data-order-lms-button-locked/', $order);
    }

    public function test_a_talkehr_subscription_confirmation_has_no_go_to_lms_button(): void
    {
        $this->paidStep1('complete', ['payment_status' => PaymentStatus::ExternallyBilled, 'amount_paid' => 0], ['source_system' => 'talkehr'])
            ->assertSee('Your subscription is connected')
            ->assertDontSeeHtml('data-order-lms');
    }
}
