<?php

namespace App\Console\Commands;

use App\Enums\AiExtractionStatus;
use App\Enums\DocumentStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\GeneratedDocument;
use App\Models\IntakeUpload;
use App\Models\User;
use App\Notifications\ClientNotification;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

#[Signature('queue:watch-health')]
#[Description('Marks documents and uploads whose background job died as failed, and tells the admins about new failed jobs')]
class WatchQueueHealth extends Command
{
    /** Longer than any job is allowed to run (the worker stops a job at 190 seconds). */
    private const STUCK_AFTER_MINUTES = 20;

    public function handle(): int
    {
        $cutoff = now()->subMinutes(self::STUCK_AFTER_MINUTES);
        $reason = 'The background job stopped before it finished. Please try again.';

        // A job killed outright (out of memory, server restart) never gets to record its own failure.
        $documents = GeneratedDocument::where('status', DocumentStatus::Generating)->where('updated_at', '<', $cutoff)
            ->update(['status' => DocumentStatus::Failed, 'failure_reason' => $reason]);

        $uploads = IntakeUpload::where('ai_extraction_status', AiExtractionStatus::Processing)->where('updated_at', '<', $cutoff)
            ->update(['ai_extraction_status' => AiExtractionStatus::Failed, 'ai_error_message' => $reason, 'processed_at' => now()]);

        if ($documents + $uploads > 0) {
            Log::error('Background jobs died without finishing', ['documents' => $documents, 'uploads' => $uploads]);
            $this->tellAdmins('Background work stopped', "{$documents} document(s) and {$uploads} upload(s) were left unfinished by a background job that died. They are now marked as failed and can be run again.");
        }

        // Failed jobs since the last time this ran: each is told about once.
        $since = Cache::get('queue-health:last-failed-id', 0);
        $failed = DB::table('failed_jobs')->where('id', '>', $since)->orderBy('id')->get(['id', 'payload']);

        if ($failed->isNotEmpty()) {
            $names = $failed->map(fn ($job) => class_basename((string) (json_decode($job->payload, true)['displayName'] ?? 'unknown job')))->countBy()
                ->map(fn (int $count, string $name) => "{$name} × {$count}")->implode(', ');

            Log::error('Queued jobs failed', ['count' => $failed->count(), 'jobs' => $names]);
            $this->tellAdmins('Background jobs failed', "{$failed->count()} background job(s) failed and were not completed: {$names}. Emails among them were not sent. Run \"php artisan queue:failed\" on the server for details.");
            Cache::forever('queue-health:last-failed-id', $failed->last()->id);
        }

        $this->info("Unfinished documents: {$documents}. Unfinished uploads: {$uploads}. New failed jobs: {$failed->count()}.");

        return self::SUCCESS;
    }

    private function tellAdmins(string $title, string $message): void
    {
        try {
            ActivityLog::record('queue.health_alert', $message);
            Notification::send(User::where('role', UserRole::Admin)->where('is_active', true)->get(), new ClientNotification($title, $message, route('admin.dashboard')));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
