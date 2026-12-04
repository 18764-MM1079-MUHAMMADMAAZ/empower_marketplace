<?php

namespace App\Support;

/** How My Account shows addresses, phone numbers and the Tax ID. Display only: nothing stored changes. */
final class DisplayFormat
{
    /** "+1 (732) 555-0148" for a US number; anything else (an email, an odd number) is shown as typed. */
    public static function phone(?string $value): ?string
    {
        $formatted = PhoneNumber::format($value);

        return $formatted !== null ? '+1 '.$formatted : (filled(trim((string) $value)) ? trim($value) : null);
    }

    /** "12-3456789" from nine digits; anything else as typed. */
    public static function ein(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return strlen($digits) === 9 ? substr($digits, 0, 2).'-'.substr($digits, 2) : (filled(trim((string) $value)) ? trim($value) : null);
    }

    /** Parts joined by ", ": empty parts, doubled commas and a trailing comma are dropped. */
    public static function address(?string $value): ?string
    {
        $parts = array_filter(array_map('trim', preg_split('/[,\n;]+/', (string) $value)), 'strlen');

        return $parts === [] ? null : implode(', ', $parts);
    }
}
