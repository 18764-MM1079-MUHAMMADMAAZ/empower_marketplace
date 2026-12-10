<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** Every reminder of one category, one row per person who got it (the record if a practice disputes its charges). */
class IntakeReminderLogExport implements FromCollection, WithHeadings
{
    /** @param Collection<int, array<int, mixed>> $rows */
    public function __construct(private Collection $rows) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return ['Date', 'Category', 'Practice ID', 'Account', 'Account status', 'Domain', 'Sent to', 'Role', 'Email address', 'Subject'];
    }
}
