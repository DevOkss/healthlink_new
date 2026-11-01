<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\FamilyPlanningRecord;
use App\Services\OfficialScope;
use App\Services\ScopeService;
use Illuminate\Http\Request;

class WraController extends Controller {
    // Women of Reproductive Age (10–49), generated from officially received
    // Family Planning records. The FP record is the gate: a woman appears here
    // once the BHW's FP submission is received by the PHN, and the row carries
    // that record's status, method, pregnancy and year.
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $year = $request->calendar_year ? (int) $request->calendar_year : null;

        $fpIds = OfficialScope::receivedMap($year)['family_planning'] ?? [];
        if (empty($fpIds)) {
            return response()->json([
                'data' => [],
                'meta' => ['official_only' => true, 'message' => 'No PHN-received family planning records yet'],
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

        $q = FamilyPlanningRecord::with(['member.family.household.barangay'])
            ->whereIn('id', $fpIds)
            ->when($year, fn($w) => $w->where('calendar_year', $year))
            ->when($fpStatus, fn($w) => $w->where('status', $fpStatus))
            ->whereHas('member', fn($w) => $w->where('sex', 'Female')
                ->whereDate('birth_date', '<=', $upper)
                ->whereDate('birth_date', '>', $lower))
            ->when($filterBarangayIds, fn($w) => $w->whereHas('member.family.household',
                fn($x) => $x->whereIn('barangay_id', $filterBarangayIds)))
            // Assignment clauses are unconditional, so an explicit filter
            // intersects with them instead of skipping them.
            ->when(in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => empty($barangayIds)
                    ? $w->whereRaw('1 = 0')
                    : $w->whereHas('member.family.household', fn($x) => $x->whereIn('barangay_id', $barangayIds)))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => empty($clusterIds)
                    ? $w->whereRaw('1 = 0')
                    : $w->whereHas('member.family.household', fn($x) => $x->whereIn('cluster_id', $clusterIds)))
            ->when($clusterId, fn($w) => $w->whereHas('member.family.household',
                fn($x) => $x->where('cluster_id', $clusterId)))
            ->when($puroks, fn($w) => $w->whereHas('member.family.household',
                fn($x) => $x->whereIn('purok', $puroks)))
            ->when($request->search, fn($w) => $w->whereHas('member', fn($m) => $m
                ->where(fn($x) => $x
                    ->where('first_name', 'like', "%{$request->search}%")
                    ->orWhere('last_name', 'like', "%{$request->search}%"))))
            ->orderBy('id');

        $all = (clone $q)->get()->pluck('member')->filter();
        $page = $q->paginate($request->integer('per_page', 15));
        $page->getCollection()->transform(fn($fp) => $this->row($fp));

        $ages = $all->map(fn($m) => $m->ageYears());
        return response()->json(array_merge($page->toArray(), ['summary' => [
            'official_only' => true,
            'total' => $ages->count(),
            'age_10_14' => $ages->filter(fn($a) => $a >= 10 && $a <= 14)->count(),
            'age_15_19' => $ages->filter(fn($a) => $a >= 15 && $a <= 19)->count(),
            'age_20_49' => $ages->filter(fn($a) => $a >= 20 && $a <= 49)->count(),
        ]]));
    }

    private function row(FamilyPlanningRecord $fp): array {
        $m = $fp->member;
        $household = $m?->family?->household;
        return [
            'id' => $m?->id,
            'first_name' => $m?->first_name,
            'middle_name' => $m?->middle_name,
            'last_name' => $m?->last_name,
            'sex' => $m?->sex,
            'birth_date' => $m?->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
            'age_years' => $m?->ageYears(),
            'barangay' => $household?->barangay?->name,
            'purok' => $household?->purok,
            'family_planning' => [
                'id' => $fp->id,
                'status' => $fp->status,
                'is_pregnant' => (bool) $fp->is_pregnant,
                'method_used' => $fp->method_used,
                'calendar_year' => $fp->calendar_year,
            ],
        ];
    }
}
