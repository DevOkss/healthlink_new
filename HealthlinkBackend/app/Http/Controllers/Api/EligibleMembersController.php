<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Household;
use App\Services\EligibleMembers;
use App\Services\ScopeService;
use Illuminate\Http\Request;

// The Deworming / Vitamin A eligible-member lists. They are generated from the
// household survey: once the PHN receives a household, its members are judged
// against the D/V age window AT THAT RECEIPT DATE (year and semester select
// which receipts are shown). Nothing is submitted separately, so this is a
// read-only derivation, scoped to the caller's unit with the shipped
// fail-closed doctrine (an unassigned unit-scoped role matches nothing).
class EligibleMembersController extends Controller {
    public function index(Request $request) {
        $request->validate([
            'type' => 'required|in:deworming,vitamin_a',
            'period' => 'nullable|integer|in:1,2',
        ]);

        $year = $request->calendar_year ? (int) $request->calendar_year : null;
        $period = $request->filled('period') ? (int) $request->period : null;
        // Year + period form an "as of" view: include households already
        // received by the end of that period and judge ages at that date.
        $dates = EligibleMembers::receivedHouseholds($year, $period);
        if (empty($dates)) return $this->empty();
        $reference = EligibleMembers::referenceDate($year, $period);

        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $barangayId = $request->barangay_id ? (int) $request->barangay_id : null;
        $barangayIds = ScopeService::userBarangayIds($user);
        $clusterIds = ScopeService::userClusterIds($user);

        // A BHW with no explicit purok is narrowed to their assigned purok(s),
        // the same rule GET /api/wra applies.
        $puroks = $request->purok ? [$request->purok] : [];
        if ($slug === 'bhw' && !$puroks) $puroks = ScopeService::userPuroks($user);

        // Narrow the receipt map to the households in the caller's scope before
        // touching members. An unassigned unit-scoped role keeps nothing.
        $scopedHouseholdIds = Household::whereIn('id', array_keys($dates))
            ->when($barangayId, fn($w) => $w->where('barangay_id', $barangayId))
            ->when(in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => empty($barangayIds) ? $w->whereRaw('1 = 0') : $w->whereIn('barangay_id', $barangayIds))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => empty($clusterIds) ? $w->whereRaw('1 = 0') : $w->whereIn('cluster_id', $clusterIds))
            ->when($puroks, fn($w) => $w->whereIn('purok', $puroks))
            ->pluck('id')->all();
        $dates = array_intersect_key($dates, array_flip($scopedHouseholdIds));
        if (empty($dates)) return $this->empty();

        $members = EligibleMembers::members($request->type, $dates, $request->search, $reference)
            ->sortBy(fn($m) => (string) $m->birth_date)
            ->values();

        $perPage = max(1, min(500, $request->integer('per_page', 50)));
        $page = max(1, $request->integer('page', 1));
        $slice = $members->slice(($page - 1) * $perPage, $perPage)->values();
        $slice->each(function ($m) use ($reference) {
            $m->age_years = $m->ageYears($reference);
            $m->age_months = $m->ageMonths($reference);
        });

        $total = $members->count();
        return response()->json([
            'data' => $slice->all(),
            'meta' => [
                'official_only' => true,
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'summary' => ['official_only' => true, 'total' => $total],
        ]);
    }

    private function empty() {
        return response()->json([
            'data' => [],
            'meta' => ['official_only' => true, 'total' => 0, 'message' => 'No PHN-received households yet'],
            'summary' => ['official_only' => true, 'total' => 0],
        ]);
    }
}
