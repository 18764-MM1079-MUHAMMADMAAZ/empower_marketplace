<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exports\RowsExport;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\ChargeResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Smaller fixes from the December 2026 audit that have no other home. */
class AuditFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_activity_log_entry_still_names_its_actor_after_the_user_is_deleted(): void
    {
        $user = User::factory()->create(['name' => 'Dana Reviewer', 'email' => 'dana@example.com']);
        $log = ActivityLog::record('test.event', 'Did something.', user: $user);

        $this->assertSame('Dana Reviewer', $log->actor_name);
        $this->assertSame('dana@example.com', $log->actor_email);
        $this->assertSame('Dana Reviewer', $log->actorLabel());

        $user->delete();
        $log = ActivityLog::findOrFail($log->id);

        $this->assertNull($log->user_id);
        $this->assertSame('Dana Reviewer (deleted user)', $log->actorLabel());
    }

    public function test_an_entry_with_no_user_is_shown_as_system(): void
    {
        $this->assertSame('System', ActivityLog::record('test.event', 'Ran on a schedule.')->actorLabel());
    }

    public function test_a_proxy_timeout_from_the_processor_is_an_unknown_outcome_not_a_decline(): void
    {
        $this->assertTrue(ChargeResult::unknownForStatus(504)->outcomeUnknown);
        $this->assertTrue(ChargeResult::unknownForStatus(502)->outcomeUnknown);
        $this->assertFalse(ChargeResult::unknownForStatus(504)->success);
        $this->assertNull(ChargeResult::unknownForStatus(503));
        $this->assertNull(ChargeResult::unknownForStatus(500));
        $this->assertNull(ChargeResult::unknownForStatus(402));
    }

    public function test_exported_text_that_looks_like_a_formula_is_written_as_plain_text(): void
    {
        $rows = (new RowsExport(['Name', 'Amount'], collect([['=HYPERLINK("http://x")', -12.5], ['@cmd', '-3'], ['Plain', '+1 (555) 010-0000']])))->collection();

        $this->assertSame("'=HYPERLINK(\"http://x\")", $rows[0][0]);
        $this->assertSame(-12.5, $rows[0][1]);
        $this->assertSame("'@cmd", $rows[1][0]);
        $this->assertSame('-3', $rows[1][1]);
        $this->assertSame('Plain', $rows[2][0]);
        $this->assertSame("'+1 (555) 010-0000", $rows[2][1]);
    }

    public function test_a_missing_record_shows_the_branded_not_found_page(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

        $this->get('/admin/accounts/999999')
            ->assertNotFound()
            ->assertSee('We couldn’t find that page', false)
            ->assertSee('Back to the home page');
    }

    /**
     * A compile-time warning in a file loaded on every request (for example "use Throwable;" in a
     * file with no namespace) is printed ahead of the response and breaks every Livewire reply.
     */
    public function test_the_files_loaded_on_every_request_compile_without_warnings(): void
    {
        $files = [base_path('bootstrap/app.php'), base_path('bootstrap/providers.php'), ...glob(base_path('config/*.php')), ...glob(base_path('routes/*.php'))];

        foreach ($files as $file) {
            $output = (string) shell_exec(escapeshellarg(PHP_BINARY).' -d display_errors=1 -d error_reporting=-1 -l '.escapeshellarg($file).' 2>&1');

            $this->assertSame('No syntax errors detected in '.$file, trim($output), "PHP reported a problem compiling {$file}");
        }
    }
}
