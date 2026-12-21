<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Mail\PackageChangeRequestMail;
use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\Package;
use App\Models\PlanChangeRequest;
use App\Models\Practice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PackageChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private function setUpPage(): array
    {
        $owner = User::factory()->create();
        $account = Practice::factory()->create(['user_id' => $owner->id])->account;
        $essential = Package::factory()->create(['slug' => 'essential', 'name' => 'Essential Compliance', 'annual_price' => 490, 'is_active' => true]);
        $pro = Package::factory()->create(['slug' => 'professional', 'name' => 'Professional Compliance', 'annual_price' => 990, 'is_active' => true]);
        Order::factory()->create(['package_id' => $essential->id, 'user_id' => $owner->id, 'payment_status' => PaymentStatus::Paid, 'status' => OrderStatus::Paid]);
        $admin = User::factory()->create(['role' => UserRole::Admin]);

        return [Livewire::actingAs($admin)->test('admin.account-detail', ['account' => $account]), $account, $essential, $pro, $admin];
    }

    public function test_a_request_is_recorded_logged_and_shown_without_changing_the_plan(): void
    {
        Notification::fake();
        [$page, $account, $essential, $pro] = $this->setUpPage();

        $page->call('openPackage')->set('pkgTo', (string) $pro->id)->set('pkgWhen', 'next')->set('reason', 'Practice request')->call('requestPackage')->assertHasNoErrors()
            ->assertSee('Package change requested')->assertSee('Nothing has been charged or changed yet');

        $request = PlanChangeRequest::firstOrFail();
        $this->assertSame([$account->id, $essential->id, $pro->id, 'next', 'pending'], [$request->account_id, $request->from_package_id, $request->to_package_id, $request->effective, $request->status]);
        $this->assertTrue(ActivityLog::where('event_type', 'account.plan_change_requested')->exists());
        $this->assertSame($essential->id, $account->orders()->first()->package_id);
    }

    public function test_it_validates_package_reason_note_and_one_at_a_time(): void
    {
        Notification::fake();
        [$page, , $essential, $pro] = $this->setUpPage();

        $page->call('openPackage')->call('requestPackage')->assertHasErrors('pkg');
        $page->set('pkgTo', (string) $essential->id)->set('reason', 'Cost')->call('requestPackage')->assertHasErrors('pkg');
        $page->set('pkgTo', (string) $pro->id)->set('reason', 'Other')->call('requestPackage')->assertHasErrors('note');
        $page->set('notes', 'They called')->call('requestPackage')->assertHasNoErrors();

        $page->call('openPackage')->set('pkgTo', (string) $pro->id)->set('reason', 'Cost')->call('requestPackage')->assertHasErrors('pkg');
        $this->assertSame(1, PlanChangeRequest::count());
    }

    public function test_a_request_can_be_marked_done_or_cancelled(): void
    {
        Notification::fake();
        [$page, , , $pro] = $this->setUpPage();

        $page->call('openPackage')->set('pkgTo', (string) $pro->id)->set('reason', 'Cost')->call('requestPackage');
        $page->call('resolveRequest', 'done');
        $this->assertSame('done', PlanChangeRequest::first()->status);
        $this->assertTrue(ActivityLog::where('event_type', 'account.plan_change_done')->exists());

        $page->call('openPackage')->set('pkgTo', (string) $pro->id)->set('reason', 'Cost')->call('requestPackage')->call('resolveRequest', 'cancelled');
        $this->assertSame(['done', 'cancelled'], PlanChangeRequest::orderBy('id')->pluck('status')->all());
    }

    public function test_every_admin_who_wants_the_email_gets_it(): void
    {
        Mail::fake();
        Notification::fake();
        $off = User::factory()->create(['role' => UserRole::Admin, 'notification_preferences' => ['admin_plan_change_requests' => false]]);
        [$page, , , $pro, $admin] = $this->setUpPage();

        $page->call('openPackage')->set('pkgTo', (string) $pro->id)->set('reason', 'Cost')->call('requestPackage')->assertHasNoErrors();

        Mail::assertQueued(PackageChangeRequestMail::class, fn ($m) => $m->hasTo($admin->email));
        Mail::assertNotQueued(PackageChangeRequestMail::class, fn ($m) => $m->hasTo($off->email));

        $html = (new PackageChangeRequestMail(PlanChangeRequest::firstOrFail()))->render();
        $this->assertStringContainsString('Professional Compliance', $html);
        $this->assertStringContainsString('Nothing has been charged or changed', $html);
    }

    public function test_waiting_requests_show_a_badge_a_filter_and_a_dashboard_tile(): void
    {
        Notification::fake();
        Mail::fake();
        [$page, $account, , $pro, $admin] = $this->setUpPage();
        $other = Practice::factory()->create(['name' => 'Quiet Clinic'])->account;
        $page->call('openPackage')->set('pkgTo', (string) $pro->id)->set('reason', 'Cost')->call('requestPackage');

        $list = Livewire::actingAs($admin)->test('admin.accounts-list')->assertSee('Essential Compliance → Professional Compliance, requested', false)->assertSee($other->displayName());
        $list->set('pkgReq', true)->assertSee($account->displayName())->assertDontSee($other->displayName());

        Livewire::actingAs($admin)->test('admin.accounts-dashboard')->assertSee('Package changes waiting');

        $page->call('resolveRequest', 'done');
        Livewire::actingAs($admin)->test('admin.accounts-list')->assertDontSee('Essential Compliance → Professional Compliance, requested', false);
    }
}
