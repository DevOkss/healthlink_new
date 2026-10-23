<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\DewormingRecord;
use App\Models\Family;
use App\Models\FamilyPlanningRecord;
use App\Models\Member;
use App\Models\VitaminARecord;
use Illuminate\Http\Request;

class AnalyticsController extends Controller {
    public function summary(Request $request) {
        $year = $request->integer('calendar_year', (int) date('Y'));
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        // Default scope = own unit; explicit filters must stay inside scope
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
        // A6 (ledger 12): an unassigned unit-scoped caller's scope IS the
        // empty set - every aggregate, members included, answers zero and no
        // explicit filter or official widening can rescue it.
        $unscopedUnit = in_array($slug, ['bhw', 'bhw-head', 'rhm', 'rhm-head'], true) && empty($barangayIds) && empty($clusterIds);

        $f = Family::where('calendar_year', $year)
            ->when($barangayId, fn($w) => $w->where('barangay_id', $barangayId))
            ->when(!$barangayId && in_array($slug, ['bhw', 'bhw-head'], true) && !empty($barangayIds), fn($w) => $w->whereIn('barangay_id', $barangayIds))
            ->when($clusterId, fn($w) => $w->where('cluster_id', $clusterId))
            ->when(!$clusterId && in_array($slug, ['rhm', 'rhm-head'], true) && !empty($clusterIds), fn($w) => $w->whereIn('cluster_id', $clusterIds))
            ->when($request->purok, fn($w) => $w->where('purok', $request->purok))
            ->when($unscopedUnit, fn($w) => $w->whereRaw('1 = 0'));

        // §11/§24: official analytics derive from PHN-received submissions only.
        // Pass official=0 to include working (draft/pending) records.
        $officialOnly = $request->boolean('official', true);
        if ($officialOnly) {
            $officialFamIds = \App\Services\OfficialScope::familyIds($year, $barangayId, $clusterId, $request->purok);
            $f->whereIn('id', $officialFamIds);
        }
        $scopeDoses = function ($q, string $rtype) use ($barangayId, $barangayIds, $clusterId, $clusterIds, $slug, $unscopedUnit, $officialOnly, $year) {
            $q = $q->when($barangayId, fn($w) => $w->where('barangay_id', $barangayId))
                ->when(!$barangayId && in_array($slug, ['bhw', 'bhw-head'], true) && !empty($barangayIds), fn($w) => $w->whereIn('barangay_id', $barangayIds))
                ->when($clusterId, fn($w) => $w->where('cluster_id', $clusterId))
                ->when(!$clusterId && in_array($slug, ['rhm', 'rhm-head'], true) && !empty($clusterIds), fn($w) => $w->whereIn('cluster_id', $clusterIds))
                ->when($unscopedUnit, fn($w) => $w->whereRaw('1 = 0'));
            // D/V doses are always received-gated for every role: the closed
            // types carry no opt-out, so ?official=0 widens only the non-D/V
            // fields. family_planning keeps its pre-existing official semantics.
            $gate = $officialOnly || \App\Services\OfficialServiceRecords::isClosedType($rtype);
            if ($gate) {
                $ids = \App\Services\OfficialScope::receivedMap($year)[$rtype] ?? [];
                $q->whereIn('id', $ids);
            }
            return $q;
        };
        return response()->json(['data' => [
            'calendar_year' => $year,
            'official_only' => $officialOnly,
            'families' => (clone $f)->count(),
            'water' => (clone $f)->selectRaw('water_sanitation, COUNT(*) c')->groupBy('water_sanitation')->pluck('c', 'water_sanitation'),
            'deworming_doses' => $scopeDoses(DewormingRecord::where('calendar_year', $year), 'deworming')->count(),
            'vitamin_a_doses' => $scopeDoses(VitaminARecord::where('calendar_year', $year), 'vitamin_a')->count(),
            'fp_users' => $scopeDoses(FamilyPlanningRecord::where('calendar_year', $year), 'family_planning')->where('status', 'User')->count(),
            'fp_non_users' => $scopeDoses(FamilyPlanningRecord::where('calendar_year', $year), 'family_planning')->where('status', 'Non-user')->count(),
            'members' => Member::whereHas('household.family', fn($w) => $w->where('calendar_year', $year))
                ->when($unscopedUnit, fn($w) => $w->whereRaw('1 = 0'))
                ->count(),
        ]]);
    }
}
