<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The activity log is the evidence trail, so the database refuses to change it: rows can't be deleted and
 * can't be edited. The one allowed change is the foreign keys' own: when a user or order is deleted, its
 * user_id / order_id on the log turns to NULL (the entry and its text stay, see the former-name notes).
 */
return new class extends Migration
{
    private const UNCHANGED = ['id', 'subject_type', 'subject_id', 'event_type', 'description', 'metadata', 'ip_address', 'user_agent', 'created_at', 'updated_at'];

    public function up(): void
    {
        $driver = DB::getDriverName();

        // On MySQL, creating a trigger needs the TRIGGER privilege (and, with binary logging on,
        // log_bin_trust_function_creators). A database user without them must not stop the whole
        // deployment: the model still refuses edits and deletes, and this is logged so the
        // triggers can be added later with "php artisan migrate:refresh --path=" on this file.
        try {
            $this->createTriggers($driver);
        } catch (Throwable $e) {
            if ($driver === 'sqlite') {
                throw $e;
            }

            Log::critical('Activity log triggers could not be created; the log is protected by the application only.', ['error' => $e->getMessage()]);
        }
    }

    private function createTriggers(string $driver): void
    {
        $this->dropTriggers($driver);

        if ($driver === 'sqlite') {
            $same = implode(' AND ', array_map(fn ($c) => "OLD.{$c} IS NEW.{$c}", self::UNCHANGED));

            DB::unprepared("CREATE TRIGGER activity_logs_no_update BEFORE UPDATE ON activity_logs
                WHEN NOT ({$same} AND (NEW.user_id IS OLD.user_id OR NEW.user_id IS NULL) AND (NEW.order_id IS OLD.order_id OR NEW.order_id IS NULL))
                BEGIN SELECT RAISE(ABORT, 'The activity log is append-only: entries cannot be edited.'); END");
            DB::unprepared("CREATE TRIGGER activity_logs_no_delete BEFORE DELETE ON activity_logs
                BEGIN SELECT RAISE(ABORT, 'The activity log is append-only: entries cannot be deleted.'); END");

            return;
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $same = implode(' AND ', array_map(fn ($c) => "OLD.{$c} <=> NEW.{$c}", self::UNCHANGED));

            DB::unprepared("CREATE TRIGGER activity_logs_no_update BEFORE UPDATE ON activity_logs FOR EACH ROW
                BEGIN
                    IF NOT ({$same} AND (NEW.user_id <=> OLD.user_id OR NEW.user_id IS NULL) AND (NEW.order_id <=> OLD.order_id OR NEW.order_id IS NULL)) THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The activity log is append-only: entries cannot be edited.';
                    END IF;
                END");
            DB::unprepared("CREATE TRIGGER activity_logs_no_delete BEFORE DELETE ON activity_logs FOR EACH ROW
                BEGIN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The activity log is append-only: entries cannot be deleted.';
                END");
        }
    }

    public function down(): void
    {
        $this->dropTriggers(DB::getDriverName());
    }

    private function dropTriggers(string $driver): void
    {
        if (in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            DB::unprepared('DROP TRIGGER IF EXISTS activity_logs_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS activity_logs_no_delete');
        }
    }
};
