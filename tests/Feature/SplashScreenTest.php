<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\SplashScreen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SplashScreenTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = 'data-splash-screen';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_a_first_time_visitor_sees_it_and_it_does_not_come_back(): void
    {
        foreach (['home', 'login', 'register', 'portal'] as $route) {
            $this->get(route($route))->assertOk()->assertSee(self::MARK, false)->assertSee('Skip and continue');
        }

        $this->post(route('splash.seen'))->assertNoContent()->assertPlainCookie(SplashScreen::COOKIE, '1');

        $this->withUnencryptedCookie(SplashScreen::COOKIE, '1')->get(route('home'))->assertOk()->assertDontSee(self::MARK, false);
    }

    public function test_a_client_who_saw_it_does_not_see_it_on_another_device(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('account'))->assertOk()->assertSee(self::MARK, false);

        $this->post(route('splash.seen'))->assertNoContent();
        $this->assertNotNull($user->fresh()->splash_seen_at);

        // No cookie on this one.
        $this->actingAs($user->fresh())->get(route('account'))->assertOk()->assertDontSee(self::MARK, false);
    }

    public function test_a_visitor_who_saw_it_and_then_signs_in_is_remembered_on_the_account(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->withUnencryptedCookie(SplashScreen::COOKIE, '1')->get(route('account'))->assertOk()->assertDontSee(self::MARK, false);

        $this->assertNotNull($user->fresh()->splash_seen_at);
    }

    public function test_admins_and_pages_in_the_middle_of_a_task_do_not_show_it(): void
    {
        $this->get(route('password.request'))->assertOk()->assertDontSee(self::MARK, false);
        $this->get(route('password.reset', 'token'))->assertOk()->assertDontSee(self::MARK, false);

        $admin = User::factory()->create(['role' => UserRole::Admin]);
        $this->actingAs($admin)->get(route('home'))->assertOk()->assertDontSee(self::MARK, false);
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee(self::MARK, false);
    }

    public function test_the_video_and_its_cover_are_in_place(): void
    {
        $this->assertFileExists(public_path('videos/mitchell-brie-welcome.mp4'));
        $this->assertFileExists(public_path('videos/mitchell-brie-welcome.jpg'));
    }
}
