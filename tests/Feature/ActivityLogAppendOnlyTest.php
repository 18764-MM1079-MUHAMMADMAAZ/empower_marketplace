<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ActivityLogAppendOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_cannot_edit_or_delete_a_log_entry(): void
    {
        $log = ActivityLog::record('account.plan_changed', 'Plan changed now.');

        try {
            $log->update(['description' => 'Nothing happened.']);
            $this->fail('An entry was edited.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            $log->delete();
            $this->fail('An entry was deleted.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->assertSame('Plan changed now.', $log->fresh()->description);
    }

    public function test_the_database_refuses_edits_and_deletes_even_around_the_model(): void
    {
        $log = ActivityLog::record('account.plan_changed', 'Plan changed now.');

        foreach ([
            fn () => DB::table('activity_logs')->where('id', $log->id)->update(['description' => 'Rewritten']),
            fn () => DB::table('activity_logs')->where('id', $log->id)->update(['event_type' => 'something.else']),
            fn () => DB::table('activity_logs')->where('id', $log->id)->delete(),
            fn () => DB::table('activity_logs')->delete(),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The database allowed a change to the log.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->assertSame(1, ActivityLog::count());
        $this->assertSame('Plan changed now.', ActivityLog::first()->description);
    }

    public function test_deleting_a_user_or_order_keeps_their_entries_and_only_clears_the_link(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create(['user_id' => $user->id]);
        $log = ActivityLog::record('account.plan_changed', 'Plan changed now.', user: $user, order: $order);

        $order->delete();
        $this->assertNull($log->fresh()->order_id);
        $this->assertSame($user->id, $log->fresh()->user_id);

        $user->delete();

        $log = $log->fresh();
        $this->assertNull($log->user_id);
        $this->assertSame('Plan changed now.', $log->description);
    }
}
