<?php

namespace App\Mail\Concerns;

/**
 * A queued email is tried three times, a minute and then five minutes apart, whatever --tries the
 * worker was started with: one refused connection to the mail server must not lose a receipt or a
 * welcome email for good.
 */
trait RetriesWhenQueued
{
    public int $tries = 3;

    /** The record the email was about was deleted before the email went out: drop the email, do not fail. */
    public bool $deleteWhenMissingModels = true;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }
}
