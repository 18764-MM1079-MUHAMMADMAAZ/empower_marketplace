<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

/** A plain table: the given headings and rows. */
class RowsExport implements FromCollection, WithHeadings
{
    /**
     * @param  list<string>  $headings
     * @param  Collection<int, array<int, mixed>>  $rows
     */
    public function __construct(private array $headings, private Collection $rows) {}

    public function collection(): Collection
    {
        return $this->rows;
    }

    public function headings(): array
    {
        return $this->headings;
    }
}
