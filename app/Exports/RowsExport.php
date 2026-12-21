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
        // Text a person typed is never run as a formula by the spreadsheet program: a value
        // starting with = + - or @ gets a leading apostrophe, which Excel shows as plain text.
        return $this->rows->map(fn ($row) => collect($row)->map(
            fn ($cell) => is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) === 1 && ! is_numeric($cell) ? "'".$cell : $cell
        )->all());
    }

    public function headings(): array
    {
        return $this->headings;
    }
}
