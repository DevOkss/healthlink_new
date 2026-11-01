<?php
namespace App\Jobs;
use App\Models\Notification;
use App\Models\User;
use App\Services\ReportBuilder;
use App\Services\ReportScope;
use App\Services\ReportSheet;
use App\Services\SurveyReportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

// Background report generation for large reports (§17, §21).
class GenerateReport implements ShouldQueue {
    use Queueable;

    public function __construct(
        public int $userId,
        public string $format,
        public array $filters,
        public ?string $report = null,
    ) {}

    public function handle(): void {
        $req = Request::create('/api/reports/queue', 'GET', $this->filters);
        $user = User::find($this->userId);
        $stamp = date('Ymd-His');
        $suffix = collect($this->filters)->except(['calendar_year', 'report'])->filter()
            ->map(fn($v, $k) => "{$k}-{$v}")->implode('_');
        $suffix = $suffix ? "-{$suffix}" : '';

        if ($this->report && isset(ReportScope::REPORTS[$this->report])) {
            // A named survey report: build through the same path as the
            // synchronous export so both produce identical output.
            $scope = new ReportScope($user);
            $built = (new SurveyReportBuilder($scope))->build($this->report, $scope->filters($req));
            $year = $built['meta']['calendar_year'];
            $count = count($built['rows']);
            $name = "u{$this->userId}-healthlink-{$this->report}-{$year}{$suffix}-{$stamp}";

            if ($this->format === 'pdf') {
                \Barryvdh\DomPDF\Facade\Pdf::loadView('reports.survey', [
                    'reportName' => ReportScope::REPORTS[$this->report],
                    'columns' => $built['columns'],
                    'rows' => $built['rows'],
                    'meta' => $built['meta'],
                ])->setPaper(\App\Http\Controllers\Api\ReportController::PAPER, 'landscape')->save(Storage::disk('local')->path("reports/{$name}.pdf"));
                $file = "{$name}.pdf";
            } else {
                $sheet = new ReportSheet(ReportScope::REPORTS[$this->report], $built['columns'], $built['rows'], $built['meta']);
                \Maatwebsite\Excel\Facades\Excel::store($sheet, "reports/{$name}.xlsx");
                $file = "{$name}.xlsx";
            }

            Notification::create([
                'user_id' => $this->userId, 'type' => 'report',
                'title' => "Report ready: {$file}",
                'body' => "Your {$this->format} " . ReportScope::REPORTS[$this->report] . " for year {$year} ({$count} official records) is ready to download.",
            ]);
            return;
        }

        // Legacy single-table household export.
        ['year' => $year, 'rows' => $households] = ReportBuilder::households($req);
        if ($this->format === 'pdf') {
            $filename = "u{$this->userId}-healthlink-{$year}{$suffix}-{$stamp}.pdf";
            \Barryvdh\DomPDF\Facade\Pdf::loadView('reports.summary', ['households' => $households, 'year' => $year])
                ->save(Storage::disk('local')->path("reports/{$filename}"));
        } else {
            $filename = "u{$this->userId}-healthlink-{$year}{$suffix}-{$stamp}.xlsx";
            $rows = ReportBuilder::rowMapper($households);
            $export = new class($rows) implements \Maatwebsite\Excel\Concerns\FromCollection {
                public function __construct(public $rows) {}
                public function collection() { return $this->rows; }
            };
            \Maatwebsite\Excel\Facades\Excel::store($export, "reports/{$filename}");
        }

        Notification::create([
            'user_id' => $this->userId, 'type' => 'report',
            'title' => "Report ready: {$filename}",
            'body' => "Your {$this->format} report for year {$year} ({$households->count()} official households) is ready to download.",
        ]);
    }
}