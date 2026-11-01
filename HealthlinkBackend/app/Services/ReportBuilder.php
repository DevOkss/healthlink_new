<?php
namespace App\Services;
use App\Models\Household;
use Illuminate\Http\Request;

// Shared official-report dataset (§11, §17): PHN-received households only,
// filterable by year / cluster / barangay / purok.
class ReportBuilder {
    public static function households(Request $request, int $limit = 5000) {
        $year = $request->integer('calendar_year', (int) date('Y'));
        $officialIds = OfficialScope::householdIds($year);
        return [
            'year' => $year,
            'rows' => Household::with(['barangay.cluster', 'cluster', 'families.members'])
                ->whereIn('id', $officialIds)
                ->when($request->barangay_id, fn($q) => $q->where('barangay_id', (int) $request->barangay_id))
                ->when($request->cluster_id, fn($q) => $q->where('cluster_id', (int) $request->cluster_id))
                ->when($request->purok, fn($q) => $q->where('purok', $request->purok))
                ->orderBy('household_no')->limit($limit)->get(),
        ];
    }

    public static function rowMapper($households) {
        return $households->map(fn($h) => [
            'Household' => $h->household_name ?: $h->household_no,
            'Household No.' => $h->household_no,
            'Purok' => $h->purok,
            'Year' => $h->calendar_year,
            'Water' => $h->water_sanitation,
            'Barangay' => $h->barangay?->name,
            'Cluster' => $h->cluster?->name ?? $h->barangay?->cluster?->name,
            'Families' => $h->families->count(),
            'Family Members' => $h->families->sum(fn($f) => $f->members->count()),
        ]);
    }
}
