<?php
namespace App\Services;
use App\Models\Family;
use Illuminate\Http\Request;

// Shared official-report dataset (§11, §17): PHN-received families only,
// filterable by year / cluster / barangay / purok.
class ReportBuilder {
    public static function families(Request $request, int $limit = 5000) {
        $year = $request->integer('calendar_year', (int) date('Y'));
        $officialIds = OfficialScope::familyIds(
            $year,
            $request->barangay_id ? (int) $request->barangay_id : null,
            $request->cluster_id ? (int) $request->cluster_id : null,
            $request->purok,
        );
        return [
            'year' => $year,
            'rows' => Family::with(['barangay.cluster', 'cluster', 'households.members'])
                ->whereIn('id', $officialIds)->orderBy('family_name')->limit($limit)->get(),
        ];
    }

    public static function rowMapper($families) {
        return $families->map(fn($f) => [
            'Family' => $f->family_name, 'Purok' => $f->purok, 'Year' => $f->calendar_year,
            'Water' => $f->water_sanitation, 'Barangay' => $f->barangay?->name,
            'Cluster' => $f->cluster?->name ?? $f->barangay?->cluster?->name,
            'Households' => $f->households->count(), 'Members' => $f->households->sum(fn($h) => $h->members->count()),
        ]);
    }
}
