<?php
namespace App\Services;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

// One exported workbook can carry one sheet per barangay. Each sheet keeps the
// single-barangay report shape (title, filters, header row, data), so selected
// barangays never share a merged table.
class ReportWorkbook implements WithMultipleSheets {
    public function __construct(private array $sheets) {}

    public function sheets(): array { return $this->sheets; }
}
