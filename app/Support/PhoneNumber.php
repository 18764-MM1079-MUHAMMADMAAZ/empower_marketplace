<?php

namespace App\Support;

/**
 * US phone numbers in the one format the intake uses everywhere: (XXX) XXX-XXXX.
 * resources/js/app.js has the same formatting for the inputs (window.formatUsPhone).
 */
final class PhoneNumber
{
    public const PATTERN = '/^\(\d{3}\) \d{3}-\d{4}$/';

    public const MESSAGE = 'Enter the phone number as (XXX) XXX-XXXX.';

    /**
     * "(732) 555-0148" from anything holding exactly 10 digits, or 11 starting with the US
     * country code 1 ("732.555.0148", "+1 732 555 0148", "7325550148"). Null when it can't be
     * read as a US number, so the caller can keep what was typed and let validation explain.
     */
    public static function format(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) !== 10) {
            return null;
        }

        return sprintf('(%s) %s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6));
    }

    /**
     * What's wrong with a typed US number, or null when it's dialable: only digits and the usual
     * separators, 10 digits (or 11 with the country code 1), and an area code and exchange that don't
     * start with 0 or 1 or end in 11 (so "0544546564" and "123-456-7890" are refused).
     */
    public static function problem(string $value): ?string
    {
        if (! preg_match('/^[\d\s().+-]+$/', $value)) {
            return 'Use digits only. Spaces, dashes and brackets are fine.';
        }

        $formatted = self::format($value);

        if ($formatted === null) {
            return 'Enter a 10-digit US phone number.';
        }

        $digits = preg_replace('/\D/', '', $formatted);

        if (! preg_match('/^[2-9]\d\d[2-9]\d\d\d{4}$/', $digits) || substr($digits, 1, 2) === '11' || substr($digits, 4, 2) === '11') {
            return "Enter a valid US phone number. The area code and the next 3 digits can't start with 0 or 1.";
        }

        return null;
    }

    /**
     * The intake's hotline answer: a US phone number, an email, or both (separated by "/", ",", ";" or
     * "and"/"or"). Returns the parts, phone numbers formatted, or the first problem found.
     *
     * @return array{parts: array<int, string>, error: ?string}
     */
    public static function parseHotlineContact(string $value): array
    {
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*[\/,;|]\s*|\s+(?:and|or)\s+/i', $value))));

        if ($parts === []) {
            return ['parts' => [], 'error' => 'Enter a hotline number, an email address, or both.'];
        }

        foreach ($parts as $i => $part) {
            if (str_contains($part, '@')) {
                if (! filter_var($part, FILTER_VALIDATE_EMAIL)) {
                    return ['parts' => [], 'error' => "\"{$part}\" isn't a valid email address."];
                }

                continue;
            }

            if (($problem = self::problem($part)) !== null) {
                return ['parts' => [], 'error' => $problem];
            }

            $parts[$i] = self::format($part);
        }

        return ['parts' => $parts, 'error' => null];
    }

    /** The formatted number when possible, otherwise the value unchanged (trimmed). */
    public static function tidy(?string $value): string
    {
        return self::format($value) ?? trim((string) $value);
    }

    /** @return array<int, string> */
    public static function rules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'nullable',
            'bail',
            'string',
            'regex:'.self::PATTERN,
            // The format alone lets through numbers no one can dial, like an area code of 054.
            function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && $value !== '' && ($problem = self::problem($value)) !== null) {
                    $fail($problem);
                }
            },
        ];
    }
}
