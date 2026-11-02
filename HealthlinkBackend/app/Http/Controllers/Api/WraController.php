<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\OfficialScope;
use App\Services\ScopeService;
use Illuminate\Http\Request;

class WraController extends Controller {
    // Women of Reproductive Age (10–49), generated from PHN-received
    // households. A woman no longer needs a received Family Planning survey to
    // appear: the household receipt is the gate, and the row carries the
    // member's latest FP record when one exists (received or still working).
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $year = $request->calendar_year ? (int) $request->calendar_year : null;

        $officialHouseholdIds = OfficialScope::householdIds($year);
        if (empty($officialHouseholdIds)) {
            return response()->json([
                'data' => [],
                'meta' => ['official_only' => true, 'message' => 'No PHN-received households yet'],
                'summary' => ['official_only' => true, 'total' => 0, 'age_10_14' => 0, 'age_15_19' => 0, 'age_20_49' => 0],
            ]);
        }

        $filterBarangayIds = ScopeService::intList($request->barangay_ids ?? $request->barangay_id);
        $fpStatus = in_array($request->status, ['User', 'Non-user'], true) ? $request->status : null;
        $barangayIds = ScopeService::userBarangayIds($user);
        $clusterIds = ScopeService::userClusterIds($user);
        $clusterId = $request->cluster_id ? (int) $request->cluster_id : null;

        // A BHW with no explicit purok is narrowed to their assigned purok(s).
        $puroks = $request->purok ? [$request->purok] : [];
        if ($slug === 'bhw' && !$puroks) $puroks = ScopeService::userPuroks($user);

        $upper = now()->subYears(10)->toDateString();
        $lower = now()->subYears(50)->toDateString();

        $q = Member::with([
                'family.household.barangay',
                'familyPlanningRecords' => fn($w) => $w
                    ->when($year, fn($x) => $x->where('calendar_year', $year))
                    ->orderByDesc('calendar_year')->orderByDesc('id'),
            ])
            ->whereHas('family.household', fn($w) => $w->whereIn('id', $officialHouseholdIds)
                ->when($year, fn($x) => $x->where('calendar_year', $year)))
            ->where('sex', 'Female')
            ->whereNotNull('birth_date')
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower)
            ->when($fpStatus, fn($w) => $w->whereHas('familyPlanningRecords', fn($x) => $x
                ->when($year, fn($y) => $y->where('calendar_year', $year))
                ->where('status', $fpStatus)))
            ->when($filterBarangayIds, fn($w) => $w->whereHas('family.household',
                fn($x) => $x->whereIn('barangay_id', $filterBarangayIds)))
            // Assignment clauses are unconditional, so an explicit filter
            // intersects with them instead of skipping them.
            ->when(in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => empty($barangayIds)
                    ? $w->whereRaw('1 = 0')
                    : $w->whereHas('family.household', fn($x) => $x->whereIn('barangay_id', $barangayIds)))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => empty($clusterIds)
                    ? $w->whereRaw('1 = 0')
                    : $w->whereHas('family.household', fn($x) => $x->whereIn('cluster_id', $clusterIds)))
            ->when($clusterId, fn($w) => $w->whereHas('family.household',
                fn($x) => $x->where('cluster_id', $clusterId)))
            ->when($puroks, fn($w) => $w->whereHas('family.household',
                fn($x) => $x->whereIn('purok', $puroks)))
            ->when($request->search, fn($w) => $w->where(fn($x) => $x
                ->where('first_name', 'like', "%{$request->search}%")
                ->orWhere('last_name', 'like', "%{$request->search}%")))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id');

        $all = (clone $q)->get();
        $page = $q->paginate($request->integer('per_page', 15));
        $page->getCollection()->transform(fn($m) => $this->row($m));

        $ages = $all->map(fn($m) => $m->ageYears());
        return response()->json(array_merge($page->toArray(), ['summary' => [
            'official_only' => true,
            'total' => $ages->count(),
            'age_10_14' => $ages->filter(fn($a) => $a >= 10 && $a <= 14)->count(),
            'age_15_19' => $ages->filter(fn($a) => $a >= 15 && $a <= 19)->count(),
            'age_20_49' => $ages->filter(fn($a) => $a >= 20 && $a <= 49)->count(),
        ]]));
    }

    private function row(Member $m): array {
        $household = $m->family?->household;
        $fp = $m->familyPlanningRecords->first();
        return [
            'id' => $m->id,
            'first_name' => $m->first_name,
            'middle_name' => $m->middle_name,
            'last_name' => $m->last_name,
            'sex' => $m->sex,
            'birth_date' => $m->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
            'age_years' => $m->ageYears(),
            'barangay' => $household?->barangay?->name,
            'purok' => $household?->purok,
            'family_planning' => $fp ? [
                'id' => $fp->id,
                'status' => $fp->status,
                'is_pregnant' => (bool) $fp->is_pregnant,
                'method_used' => $fp->method_used,
                'calendar_year' => $fp->calendar_year,
            ] : null,
        ];
    }
}
