<?php

namespace App\Services;

use App\Enums\ReminderCategory;
use App\Models\Account;
use App\Models\User;

/**
 * The intake reminder email draft: its placeholders, the checks an admin's draft must pass, and how a
 * draft is filled in for one practice and one person. The same code builds the preview on the
 * Intake Reminders page and the email that goes out.
 */
class IntakeReminderEmail
{
    /** Placeholder => hint. "Current screen" only makes sense for Incomplete intakes. */
    public const TOKENS = [
        'Recipient name' => 'First name of the admin or office manager',
        'Practice name' => '',
        'Practice ID' => '',
        'Days open' => 'Days since the invitation, or since it was sent back',
        'Current screen' => 'Incomplete only: the screen the practice stopped at',
        'Intake link' => 'The button that opens the intake',
    ];

    /** Sample values for the preview when no practice is due. */
    private const SAMPLE = ['Recipient name' => 'Jordan', 'Practice name' => 'Sample Family Practice', 'Practice ID' => '3030000', 'Days open' => '21', 'Current screen' => 'Team'];

    public function __construct(private AccountIntake $intake, private IntakeReminders $reminders) {}

    /** @return list<string> the placeholders a category may use */
    public function allowed(ReminderCategory $category): array
    {
        return array_values(array_filter(array_keys(self::TOKENS), fn ($t) => $t !== 'Current screen' || $category === ReminderCategory::Incomplete));
    }

    /** @return list<string> the placeholder names used in a text, in order */
    public function tokensIn(string $text): array
    {
        preg_match_all('/\{([^{}]+)\}/', $text, $m);

        return $m[1];
    }

    /**
     * Problems with a draft, as field => message. Empty when it can be saved.
     *
     * @return array<string, string>
     */
    public function problems(ReminderCategory $category, string $subject, string $body): array
    {
        $errors = [];
        $allowed = $this->allowed($category);
        $message = function (array $bad) use ($category) {
            $list = collect($bad)->map(fn ($t) => '{'.$t.'}')->implode(', ');

            return $list.(count($bad) === 1 ? ' is' : ' are').' not a placeholder'.($category === ReminderCategory::SentBack && in_array('Current screen', $bad, true) ? ' for this category' : '').'. Pick one from the list below.';
        };

        if (trim($subject) === '') {
            $errors['subject'] = 'Enter a subject.';
        } elseif ($bad = array_values(array_unique(array_diff($this->tokensIn($subject), $allowed)))) {
            $errors['subject'] = $message($bad);
        }

        if (trim($body) === '') {
            $errors['body'] = 'Enter the message.';
        } elseif ($bad = array_values(array_unique(array_diff($this->tokensIn($body), $allowed)))) {
            $errors['body'] = $message($bad);
        } elseif (! in_array('Intake link', $this->tokensIn($body), true)) {
            $errors['body'] = 'Add {Intake link}, so the practice can open the intake from the email.';
        }

        return $errors;
    }

    /** The values for one practice and person (sample values when there is no practice). */
    public function values(?Account $account, ?User $user): array
    {
        if (! $account) {
            return self::SAMPLE;
        }

        $state = $this->reminders->state($account);
        $submission = $this->intake->submission($account);

        return [
            'Recipient name' => $user ? (trim(explode(' ', trim((string) ($user->first_name ?: $user->name)))[0]) ?: 'there') : self::SAMPLE['Recipient name'],
            'Practice name' => $account->displayName(),
            'Practice ID' => $account->pid,
            'Days open' => (string) $state->ageDays,
            'Current screen' => $submission ? AccountIntake::STEPS[$this->intake->step($submission)] : AccountIntake::STEPS[0],
        ];
    }

    /** Plain text with every known placeholder but {Intake link} filled in. */
    public function fill(string $text, array $values): string
    {
        return preg_replace_callback('/\{([^{}]+)\}/', fn ($m) => $values[$m[1]] ?? $m[0], $text);
    }

    /**
     * The message as paragraphs: [['p', text], ['button', label]]. A paragraph that is only {Intake link}
     * becomes the button.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function paragraphs(string $body, array $values): array
    {
        $parts = [];

        foreach (preg_split('/\n{2,}/', trim($body)) as $paragraph) {
            if (trim($paragraph) === '{Intake link}') {
                $parts[] = ['button', 'Continue the practice intake'];
            } else {
                $parts[] = ['p', $this->fill(str_replace('{Intake link}', route('portal'), $paragraph), $values)];
            }
        }

        return $parts;
    }
}
