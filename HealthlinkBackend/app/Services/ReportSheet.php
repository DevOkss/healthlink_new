<?php
namespace App\Services;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\BeforeWriting;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup as PhpPageSetup;
// This Excel build re-exports the concerns but not the style classes, and
// WithStyles declares against the PhpSpreadsheet worksheet — so the style and
// worksheet types come straight from PhpSpreadsheet.
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// Turns a built report into a single printable sheet: a title block naming the
// filters and the fact that these are official records, a header row, then the
// data. Shared by the Excel export and the background job.
class ReportSheet implements FromArray, ShouldAutoSize, WithStyles, WithTitle, WithEvents {
    private array $rows;
    private array $columns;

    public function __construct(
        string $reportName,
        array $columns,
        array $rows,
        array $meta,
    ) {
        $this->title = substr(preg_replace('/[^A-Za-z0-9]/', '', $reportName), 0, 28) ?: 'Report';
        $this->columns = $columns;
        // FromArray maps row by row, so EVERY element must be an array — a bare
        // string here is a TypeError, not a blank line.
        // The scope fields are printed one per line above the table rather
        // than repeated as columns on every row.
        $this->rows = array_merge(
            [[$reportName]],
            [['Calendar Year: ' . ($meta['calendar_year'] ?? '—')]],
            [['Barangay: ' . ($meta['barangay'] ?? 'All')]],
            [['Purok: ' . ($meta['purok'] ?? 'All')]],
            [['Name of BHW: ' . ($meta['bhw'] ?? 'All')]],
            [['Name of Midwife: ' . ($meta['midwife'] ?? '—')]],
            [['Official records received by PHN   |   Generated: ' . ($meta['generated_at'] ?? '')]],
            [['']],
            [array_values(array_map(fn($c) => $c[1], $columns))],
            array_values($rows),
        );
    }

    public function array(): array { return $this->rows; }

    // Printed output matches the PDF: landscape, all columns scaled onto one
    // page width, header row repeated on every page, no gridlines.
    //
    // This Excel build has no WithPageSetup concern, so it is done through an
    // event. It must be BeforeWriting and not Sheet: the Sheet event fires
    // while the sheet is being built, and config('excel.worksheet.page_setup')
    // is applied afterwards, silently overwriting anything set there.
    public function registerEvents(): array {
        return [
            BeforeWriting::class => function (BeforeWriting $event) {
                foreach ($event->getWriter()->getDelegate()->getAllSheets() as $sheet) {
                    $setup = $sheet->getPageSetup();
                    $setup->setOrientation('landscape');
                    // A3 is the stock sheet nearest the 13 x 8.5 folio the PDF
                    // uses; Excel has no folio paper constant.
                    $setup->setPaperSize(PhpPageSetup::PAPERSIZE_A3);
                    $setup->setFitToWidth(1);
                    $setup->setFitToHeight(0);
                    $setup->setRowsToRepeatAtTopByStartAndEnd(9, 9);
                    $sheet->setShowGridlines(false);
                }
            },
        ];
    }

    public function title(): string { return $this->title; }

    public function styles(Worksheet $sheet): array {
        $headerRow = 9;
        // Every constructed row is already accounted for, header included.
        $lastCol = Coordinate::stringFromColumnIndex(count($this->columns));
        $lastRow = count($this->rows);
        $body = "A{$headerRow}:{$lastCol}{$lastRow}";
        return [
            1 => ['font' => ['bold' => true, 'size' => 14]],
            $headerRow => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
                'alignment' => ['wrapText' => true, 'vertical' => 'center'],
            ],
            // A named range, not the 'allBorders' shorthand — this build
            // parses any unrecognised key as a cell coordinate and throws.
            $body => ['borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D6DEE8'],
                ],
            ]],
        ];
    }
}