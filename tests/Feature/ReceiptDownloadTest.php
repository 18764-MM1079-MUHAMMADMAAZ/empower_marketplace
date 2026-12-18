<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Package;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReceiptDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_view_receipt(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance']);
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);

        $response = $this->withoutVite()->actingAs($user)->get(route('orders.receipt', $order));

        $response->assertOk();
        $response->assertSee('Receipt');
        $response->assertDontSeeHtml('uppercase">Order Form</h1>');
        $response->assertSee('Payment Date: ');
        $response->assertSee('Created By: '.$user->name);
        $response->assertDontSee('Created By: Admin');
        $response->assertSee('Essential Compliance');
        $response->assertSee('PAID');
    }

    public function test_a_partner_receipt_is_pending_until_finance_processes_it_and_shows_the_real_total(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id, 'source_system' => 'talkehr']);
        $package = Package::factory()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id, 'package_id' => $package->id, 'payment_status' => 'externally_billed',
            'original_price' => 1500, 'amount_paid' => 0, 'discount_amount' => 0, 'finance_processed_at' => null,
        ]);

        $this->withoutVite()->actingAs($user)->get(route('orders.receipt', $order))
            ->assertOk()
            ->assertSee('PENDING')
            ->assertDontSee('SIMULATED')
            ->assertSee('(will be charged with talkEHR invoice)')
            ->assertSee('$1,500.00')
            // Nothing is paid yet: the amount is due, and the date is the order's, not a payment date.
            ->assertSee('Amount Due')
            ->assertDontSee('Total Paid')
            ->assertDontSee('Payment Date')
            ->assertSee('Order Date: '.$order->created_at->format('F j, Y'))
            // A pending receipt never claims to confirm payment, and its terms don't talk about signing an order form.
            ->assertSeeHtml('data-receipt-footer="pending"')
            ->assertDontSee('serves as confirmation of payment')
            ->assertDontSee('Order Form')
            ->assertSee('By placing this order');

        $order->update(['finance_processed_at' => now()]);

        $this->withoutVite()->actingAs($user)->get(route('orders.receipt', $order))
            ->assertOk()
            ->assertSee('PAID', false)
            ->assertSee('with talkEHR invoice')
            ->assertSee('Total Paid')
            ->assertSee('Payment Date: '.now()->format('F j, Y'))
            ->assertDontSee('Amount Due')
            ->assertSeeHtml('data-receipt-footer="paid"')
            ->assertSee('serves as confirmation of payment');
    }

    public function test_receipt_falls_back_to_account_name_when_practice_has_no_name_yet(): void
    {
        $user = User::factory()->create(['name' => 'Jane Provider']);
        Practice::factory()->create(['user_id' => $user->id, 'name' => '']);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id, 'package_id' => $package->id]);

        $response = $this->withoutVite()->actingAs($user)->get(route('orders.receipt', $order));

        $response->assertOk();
        $response->assertSee('Jane Provider');
        $response->assertDontSee('Practice not yet named');
    }

    public function test_other_users_cannot_download_someone_elses_receipt(): void
    {
        $owner = User::factory()->create();
        Practice::factory()->create(['user_id' => $owner->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->create(['user_id' => $owner->id, 'package_id' => $package->id]);

        $other = User::factory()->create();

        $this->withoutVite()->actingAs($other)->get(route('orders.receipt', $order))->assertForbidden();
    }

    public function test_unpaid_order_receipt_is_not_available(): void
    {
        $user = User::factory()->create();
        Practice::factory()->create(['user_id' => $user->id]);
        $package = Package::factory()->create();
        $order = Order::factory()->pendingPayment()->create(['user_id' => $user->id, 'package_id' => $package->id]);

        $this->withoutVite()->actingAs($user)->get(route('orders.receipt', $order))->assertNotFound();
    }
}
