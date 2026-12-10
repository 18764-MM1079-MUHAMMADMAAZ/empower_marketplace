<?php

namespace App\Services;

/**
 * A reminder schedule: send every `every` days during the first `window` days, then every `after`
 * days (0 stops). Counted in whole days from when the intake was invited or sent back.
 */
readonly class IntakeReminderSchedule
{
    public function __construct(public int $window, public int $every, public int $after) {}

    /** Days between reminders for an intake that is `$age` days old; 0 means the schedule has ended. */
    public function everyAt(int $age): int
    {
        return $age < $this->window ? $this->every : $this->after;
    }

    /**
     * The days (counted from the start) the reminders fall on, up to `$upto`. Used for the preview line,
     * for example 7, 14, 21 … 56, then 63, 93, 123.
     *
     * @return array<int, int>
     */
    public function days(int $upto): array
    {
        $days = [];
        $day = 0;

        for ($i = 0; $i < 400; $i++) {
            $every = $day < $this->window ? $this->every : $this->after;

            if ($every <= 0) {
                break;
            }

            $day += $every;

            if ($day > $upto) {
                break;
            }

            $days[] = $day;
        }

        return $days;
    }
}
