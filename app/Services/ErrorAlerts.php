<?php

namespace App\Services;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Emails the team when the application reports an error, so a failure is seen without reading the
 * log. Off until LOG_ALERT_EMAIL is set (comma-separated addresses). At most one email every
 * 15 minutes; the log always has the full detail.
 */
class ErrorAlerts
{
    public static function send(Throwable $e): void
    {
        try {
            $to = array_values(array_filter(array_map('trim', explode(',', (string) config('logging.alert_email')))));

            if ($to === [] || app()->runningUnitTests()) {
                return;
            }

            RateLimiter::attempt('error-alert-email', 1, function () use ($e, $to) {
                $where = Str::after($e->getFile(), base_path().DIRECTORY_SEPARATOR).':'.$e->getLine();
                $request = app()->runningInConsole() ? 'console: '.implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 2)) : request()->method().' /'.ltrim(request()->path(), '/');

                Mail::raw(
                    'An error was reported on '.config('app.name').' ('.config('app.env').").\n\n"
                    .'What: '.$e::class."\n"
                    .'Message: '.Str::limit($e->getMessage(), 300)."\n"
                    ."Where: {$where}\n"
                    ."During: {$request}\n"
                    .'When: '.now()->toDateTimeString()."\n\n"
                    .'The full detail is in the application log. Further errors in the next 15 minutes are logged but not emailed.',
                    fn ($message) => $message->to($to)->subject('['.config('app.name').'] Error: '.class_basename($e)),
                );
            }, 900);
        } catch (Throwable) {
            // An alert that cannot be sent must never hide or replace the original error.
        }
    }
}
