<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateReport;
use App\Services\ReportBuilder;
use App\Services\ReportScope;
use App\Services\ReportSheet;
use App\Services\SurveyReportBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller {
    // ------------------------------------------------------------------
    // Survey reports (§17). All five are built from officially received
    // records only, and all five are clipped to the caller's scope.
    // ------------------------------------------------------------------

    // What the reports screen offers: key -> label, so the UI never hardcodes it.
    public function catalogue() {
        return response()->json(['data' => array_map(
            fn($k, $v) => ['key' => $k, 'label' => $v],
            array_keys(ReportScope::REPORTS), array_values(ReportScope::REPORTS)
        )]);
    }

    // On-screen preview. Capped hard — this is a preview, not the export.
    public function preview(Request $request, string $report) {
        $built = $this->build($request, $report);
        $limit = max(1, min(500, $request->integer('limit', 100)));
        return response()->json([
            'columns' => $built['columns'],
            'data' => array_slice($built['rows'], 0, $limit),
            'meta' => array_merge($built['meta'], [
                'total' => count($built['rows']),
                'shown' => min($limit, count($built['rows'])),
                'report' => $report,
            ]),
        ]);
    }

    public function excel(Request $request, string $report) {
        $reports = $this->buildMany($request, $report);
        $name = ReportScope::REPORTS[$report] ?? 'Report';
        $sheets = array_map(fn($built) => new ReportSheet(
            count($reports) > 1 ? "{$name} {$built['meta']['barangay']}" : $name,
            $built['columns'], $built['rows'], $built['meta'],
        ), $reports);
        $export = count($sheets) === 1 ? $sheets[0] : new \App\Services\ReportWorkbook($sheets);
        $year = $reports[0]['meta']['calendar_year'];
        return \Maatwebsite\Excel\Facades\Excel::download(
            $export, "healthlink-{$report}-{$year}.xlsx"
        );
    }

    public function pdf(Request $request, string $report) {
        $reports = $this->buildMany($request, $report);
        $year = $reports[0]['meta']['calendar_year'];
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('reports.survey', [
            'reportName' => ReportScope::REPORTS[$report] ?? 'Report',
            'reports' => $reports,
        ])->setPaper(self::PAPER, 'landscape');
        return $pdf->download("healthlink-{$report}-{$year}.pdf");
    }

    // Folio, landscape: a final page of 13 x 8.5 inches.
    //
    // DomPDF *swaps* the width and height of a custom paper box when the
    // orientation is landscape, so the box is declared in portrait folio
    // dimensions (8.5 x 13 in) and the orientation does the rotation. Passing
    // the already-landscape box here yields a portrait 8.5 x 13 page.
    public const PAPER = [0, 0, 8.5 * 72, 13 * 72];

    /** Final page box in points, after DomPDF applies the landscape swap. */
    public static function pageBox(): array {
        return [0, 0, 13 * 72, 8.5 * 72];
    }

    /** Shared build + validation for every survey-report endpoint. */
    private function build(Request $request, string $report): array {
        [$scope, $f] = $this->prepare($request, $report);
        return (new SurveyReportBuilder($scope))->build($report, $f);
    }

    // Selecting several barangays produces one report per barangay rather than
    // one merged table. A single selection (or none) keeps the old shape.
    private function buildMany(Request $request, string $report): array {
        [$scope, $f] = $this->prepare($request, $report);
        $requested = $f['barangay_ids'];
        if (count($requested) <= 1) {
            return [(new SurveyReportBuilder($scope))->build($report, $f)];
        }
        $allowed = $scope->allowedBarangayIds($f);
        $ids = is_array($allowed) ? array_values(array_intersect($requested, $allowed)) : $requested;
        if (count($ids) <= 1) {
            if (count($ids) === 1) $f['barangay_ids'] = $ids;
            return [(new SurveyReportBuilder($scope))->build($report, $f)];
        }
        return array_map(function ($id) use ($scope, $report, $f) {
            $one = $f;
            $one['barangay_ids'] = [$id];
            return (new SurveyReportBuilder($scope))->build($report, $one);
        }, $ids);
    }

    private function prepare(Request $request, string $report): array {
        if (!isset(ReportScope::REPORTS[$report])) {
            abort(404, 'Unknown report.');
        }
        $request->validate([
            'calendar_year' => 'nullable|integer|min:2000|max:2100',
            'cluster_id' => 'nullable|exists:clusters,id',
            'barangay_id' => 'nullable|exists:barangays,id',
            'barangay_ids' => 'nullable',
            'purok' => 'nullable|string|max:255',
            'bhw_user_id' => 'nullable|exists:users,id',
            'service' => 'nullable|in:deworming,vitamin_a',
            'round' => 'nullable|integer|min:1|max:2',
            'period' => 'nullable|integer|in:1,2',
            'status' => 'nullable|in:User,Non-user',
            'search' => 'nullable|string|max:255',
        ]);
        $scope = ReportScope::make($request);
        return [$scope, $scope->filters($request)];
    }

    // ------------------------------------------------------------------
    // Legacy single-table official household export (kept for compatibility).
    // ------------------------------------------------------------------
    // Legacy single-table official household export. Superseded by the survey
    // reports above; kept because the old Reports screen still links to it.
    // ------------------------------------------------------------------
    public function legacyExcel(Request $request) {
        ['year' => $year, 'rows' => $households] = ReportBuilder::households($request);
        $rows = ReportBuilder::rowMapper($households);
        $export = new class($rows) implements FromCollection {
            public function __construct(public $rows) {}
            public function collection() { return $this->rows; }
        };
        return Excel::download($export, "healthlink-official-{$year}.xlsx");
    }
    public function legacyPdf(Request $request) {
        ['year' => $year, 'rows' => $households] = ReportBuilder::households($request, 500);
        $pdf = Pdf::loadView('reports.summary', ['households' => $households, 'year' => $year, 'official' => true]);
        return $pdf->download("healthlink-official-{$year}.pdf");
    }

    // Queue a large report in the background (§17, §21). Completion arrives as a notification.
    public function queue(Request $request) {
        $data = $request->validate([
            'format' => 'required|in:excel,pdf',
            'report' => ['nullable', \Illuminate\Validation\Rule::in(array_keys(ReportScope::REPORTS))],
            'calendar_year' => 'nullable|integer|min:2000|max:2100',
            'cluster_id' => 'nullable|exists:clusters,id',
            'barangay_id' => 'nullable|exists:barangays,id',
            'purok' => 'nullable|string|max:255',
        ]);
        GenerateReport::dispatch(
            $request->user()->id,
            $data['format'],
            collect($data)->except('format')->filter()->toArray(),
            $data['report'] ?? null,
        );
        return response()->json(['message' => 'Report queued. You will be notified when it is ready for download.'], 202);
    }
    public function download(Request $request, string $filename) {
        $filename = basename($filename);
        if (!Str::startsWith($filename, "u{$request->user()->id}-")) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        if (!\Illuminate\Support\Facades\Storage::disk('local')->exists("reports/{$filename}")) {
            return response()->json(['message' => 'File not found or expired.'], 404);
        }
        return \Illuminate\Support\Facades\Storage::disk('local')->download("reports/{$filename}");
    }
}
