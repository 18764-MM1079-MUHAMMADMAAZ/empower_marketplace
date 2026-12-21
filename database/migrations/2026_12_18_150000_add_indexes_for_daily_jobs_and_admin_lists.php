<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** [table, columns, index name]: columns the daily jobs, partner sign-in and admin lists filter or sort by. */
    private const INDEXES = [
        ['orders', ['status'], 'orders_status_index'],
        ['orders', ['cancels_at'], 'orders_cancels_at_index'],
        ['orders', ['created_at'], 'orders_created_at_index'],
        ['orders', ['external_practice_id'], 'orders_external_practice_id_index'],
        ['activity_logs', ['created_at'], 'activity_logs_created_at_index'],
        ['practices', ['source_system', 'external_practice_id'], 'practices_source_external_index'],
        ['intake_submissions', ['status', 'submitted_at'], 'intake_submissions_status_submitted_index'],
        ['payment_logs', ['transaction_id'], 'payment_logs_transaction_id_index'],
    ];

    /** Plain (non-unique) indexes only, each added only if it is not there yet, so this is safe to run on any copy of the data. */
    public function up(): void
    {
        foreach (self::INDEXES as [$table, $columns, $name]) {
            if (Schema::hasTable($table) && Schema::hasColumns($table, $columns) && ! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, , $name]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
