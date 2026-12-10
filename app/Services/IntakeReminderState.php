<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Where one account stands with its intake reminders (see IntakeReminders::state). */
readonly class IntakeReminderState
{
    public function __construct(
        /** The category it is chased under ('draft' or 'reo'), or null when it gets no reminders. */
        public ?string $category,
        /** Reminders can go out at all: it has a category, the account is active and someone can be emailed. */
        public bool $canRemind,
        /** The category is on and the schedule has not ended. */
        public bool $scheduled,
        /** A reminder is due today. */
        public bool $due,
        /** Days until the next reminder (0 when due), or null when none is scheduled. */
        public ?int $nextInDays,
        public ?CarbonInterface $startedAt,
        public int $ageDays,
        public int $everyDays,
        public ?CarbonInterface $lastEmailAt,
        public ?int $daysSinceLastEmail,
        /** The intake emails sent to the account's contacts, newest first. */
        public ?Collection $emails = null,
    ) {}
}
