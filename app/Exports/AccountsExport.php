<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** The accounts on the Accounts page (with its filters applied), one row each. */
class AccountsExport implements FromCollection, WithHeadings
{
    public const HEADINGS = [
        'Practice ID', 'Practice (legal name)', 'DBA', 'Practice type', 'Specialty', 'Domain', 'Plan', 'Plan subscription type',
        'Payment type', 'Next billed date', 'Billed via', 'Billable providers', 'Users', 'Admins', 'Client users', 'Admin name',
        'Admin email', 'Practice intake', 'Approved on', 'Next annual policy review', 'Reminder due', 'Last email', 'Last email date',
        'Reminders sent', 'Reminder schedule', 'Compliance team', 'Hotline', 'Group NPI', 'Tax ID (EIN)', 'External plan',
        'Main phone', 'Main email', 'Primary address', 'Other locations', 'Account status', 'Created',
    ];

    /** @param Collection<int, array<int, mixed>> $rows */
    public function __construct(private Collection $rows) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return self::HEADINGS;
    }
}
