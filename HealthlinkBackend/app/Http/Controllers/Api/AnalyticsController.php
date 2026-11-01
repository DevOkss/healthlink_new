<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\FamilyPlanningRecord;
use App\Models\Household;
use App\Models\Member;
use Illuminate\Http\Request;

class AnalyticsController extends Controller {
    public function summary(Request $request) {
        $year = $request->integer('calendar_year', (int) date('Y'));
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        // Default scope = own unit; explicit filters must stay inside scope.
        $barangayIds = \App\Services\ScopeService::userBarangayIds($user);
        $clusterIds = \App\Services\ScopeService::userClusterIds($user);
        $barangayId = $request->barangay_id ? (int) $request->barangay_id : null;
        $clusterId = $request->cluster_id ? (int) $request->cluster_id : null;
        if (in_array($slug, ['bhw', 'bhw-head'], true) && !empty($barangayIds)) {
            $barangayId = $barangayId && in_array($barangayId, $barangayIds, true) ? $barangayId : null;
        }
        if (in_array($slug, ['rhm', 'rhm-head'], true) && !empty($clusterIds)) {
            $clusterId = $clusterId && in_array($clusterId, $clusterIds, true) ? $clusterId : null;
        }
        // A6 (ledger 12): an unassigned unit-scoped caller's scope IS the empty
        // set — every aggregate answers zero.
        $unscopedUnit = in_array($slug, ['bhw', 'bhw-head', 'rhm', 'rhm-head'], true)
            && empty($barangayIds) && empty($clusterIds);

        // A BHW with no explicit purok is narrowed to their assigned purok(s).
        $puroks = $request->purok ? [$request->purok] : [];
        if ($slug === 'bhw' && !$puroks) $puroks = \App\Services\ScopeService::userPuroks($user);

        // Filters for any query that reaches a Household row.
        $applyHouseholdFilters = function ($w) use ($barangayId, $barangayIds, $clusterId, $clusterIds, $slug, $puroks) {
            return $w->when($barangayId, fn($x) => $x->where('barangay_id', $barangayId))
                ->when(!$barangayId && in_array($slug, ['bhw', 'bhw-head'], true) && !empty($barangayIds), fn($x) => $x->whereIn('barangay_id', $barangayIds))
                ->when($clusterId, fn($x) => $x->where('cluster_id', $clusterId))
                ->when(!$clusterId && in_array($slug, ['rhm', 'rhm-head'], true) && !empty($clusterIds), fn($x) => $x->whereIn('cluster_id', $clusterIds))
                ->when($puroks, fn($x) => $x->whereIn('purok', $puroks));
        };

        $officialOnly = $request->boolean('official', true);
        $officialHhIds = \App\Services\OfficialScope::householdIds($year);

        // Households card: calendar-year households, official-gated by default.
        $households = $applyHouseholdFilters(Household::where('calendar_year', $year))
            ->when($unscopedUnit, fn($w) => $w->whereRaw('1 = 0'))
            ->when($officialOnly, fn($w) => $w->whereIn('id', $officialHhIds))
            ->count();
        // People in Barangay: every member of an officially received household.
        // D/V eligibility is judged at each household's receipt date, so a
        // member's age is not re-evaluated against today's date.
        $receiptDates = \App\Services\EligibleMembers::receivedHouseholds($year);
        $scopedHouseholdIds = $applyHouseholdFilters(Household::whereIn('id', array_keys($receiptDates)))
            ->when($unscopedUnit, fn($w) => $w->whereRaw('1 = 0'))
            ->pluck('id')->all();
        $scopedDates = array_intersect_key($receiptDates, array_flip($scopedHouseholdIds));
        $reference = \App\Services\EligibleMembers::referenceDate($year);

        $members = empty($scopedHouseholdIds)
            ? 0
            : Member::whereHas('family', fn($w) => $w->whereIn('household_id', $scopedHouseholdIds))->count();
        $dewormingEligible = \App\Services\EligibleMembers::members('deworming', $scopedDates, null, $reference)->count();
        $vitaminAEligible = \App\Services\EligibleMembers::members('vitamin_a', $scopedDates, null, $reference)->count();

        // WRA and Family Planning come from officially received FP records
        // (the same source as the WRA page). WRA counts every WRA-aged member
        // with an official FP record; Family Planning counts the Users.
        $fpIds = \App\Services\OfficialScope::receivedMap($year)['family_planning'] ?? [];
        $fpBase = fn() => FamilyPlanningRecord::whereIn('id', $fpIds)
            ->where('calendar_year', $year)
            ->whereHas('member.family.household', fn($w) => $applyHouseholdFilters($w))
            ->when($unscopedUnit, fn($w) => $w->whereRaw('1 = 0'));
        $familyPlanning = $fpBase()->where('status', 'User')->count();
        $wra = $fpBase()
            ->whereHas('member', fn($w) => $w->where('sex', 'Female')
                ->whereDate('birth_date', '<=', now()->subYears(10))
                ->whereDate('birth_date', '>', now()->subYears(50)))
            ->distinct()
            ->count('member_id');

        return response()->json(['data' => [
            'calendar_year' => $year,
            'official_only' => $officialOnly,
            'households' => $households,
            'members' => $members,
            'deworming_eligible' => $dewormingEligible,
            'vitamin_a_eligible' => $vitaminAEligible,
            'wra' => $wra,
            'family_planning' => $familyPlanning,
        ]]);
    }
}
