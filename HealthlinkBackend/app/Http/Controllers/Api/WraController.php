<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\Request;

class WraController extends Controller {
    // Women of Reproductive Age (10–49): the widened cohort (contracts/wra.yaml
    // → x-wra-window-rule). Girls 10–14 are WRA but NOT family-planning
    // eligible; FP keeps its own 15+ entry gate (Member::isFamilyPlanningEligible).
    // Scoped to the caller's unit (§13). Official-only by default (derived from
    // PHN-received submissions like the former masterlist); pass official=0
    // for the working list.
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        // The canonical WRA window (contracts/wra.yaml → x-wra-window-rule):
        // age 10–49, so birth_date <= now-10y (in on her 10th birthday) and
        // birth_date > now-50y (out on her 50th birthday).
        $upper = now()->subYears(10)->toDateString();
        $lower = now()->subYears(50)->toDateString();

        $barangayId = $request->barangay_id ? (int) $request->barangay_id : null;
        $barangayIds = \App\Services\ScopeService::userBarangayIds($user);
        $clusterIds = \App\Services\ScopeService::userClusterIds($user);

        // A BHW with no explicit purok is narrowed to their assigned purok(s),
        // the same rule GET /api/records applies (RecordsController.php:155).
        $puroks = $request->purok ? [$request->purok] : [];
        if ($slug === 'bhw' && !$puroks) $puroks = \App\Services\ScopeService::userPuroks($user);

        $q = Member::with(['household.family.barangay'])
            ->where('sex', 'Female')
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower)
            // An explicit barangay_id is a filter, never a replacement for the
            // caller's assignment: it ANDs with the scope clauses below, so an
            // out-of-scope id yields an empty page (ReportScope.php:99-103).
            ->when($barangayId, fn($w) => $w->whereHas('household.family', fn($x) => $x->where('barangay_id', $barangayId)))
            // The assignment clauses are unconditional, so an explicit
            // barangay_id intersects with them instead of skipping them. An
            // empty assignment matches nothing rather than everything
            // (ReportScope.php:106).
            ->when(in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => $w->whereHas('household.family', fn($x) => $x->whereIn('barangay_id', $barangayIds)))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => $w->whereHas('household.family', fn($x) => $x->whereIn('cluster_id', $clusterIds)))
            ->when($puroks, fn($w) => $w->whereHas('household.family', fn($x) => $x->whereIn('purok', $puroks)))
            ->when($request->search, fn($w) => $w->where(function ($x) use ($request) {
                $x->where('first_name', 'like', "%{$request->search}%")
                  ->orWhere('last_name', 'like', "%{$request->search}%");
            }))
            ->orderBy('birth_date');

        $officialOnly = $request->boolean('official', true);
        if ($officialOnly) {
            $receivedIds = \App\Models\Submission::where('status', 'received')
                ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
                ->with('items')->get()
                ->flatMap(fn($s) => $s->items->where('record_type', 'member')->pluck('record_id'))
                ->unique()->values();
            if ($receivedIds->isEmpty()) {
                return response()->json(['data' => [], 'meta' => ['official_only' => true, 'message' => 'No PHN-received records yet']]);
            }
            $q->whereIn('members.id', $receivedIds);
        }

        $page = $q->paginate($request->integer('per_page', 15));
        $ageOf = fn($birth) => (int) \Carbon\Carbon::parse($birth)->diffInYears(now());
        $page->getCollection()->transform(function ($m) use ($ageOf) {
            $m->age_years = $ageOf($m->birth_date);
            return $m;
        });
        $allAges = (clone $q)->get(['birth_date'])->map(fn($m) => $ageOf($m->birth_date));
        return response()->json(array_merge($page->toArray(), ['summary' => [
            'official_only' => $officialOnly,
            'total' => $allAges->count(),
            'age_10_14' => $allAges->filter(fn($a) => $a >= 10 && $a <= 14)->count(),
            'age_15_19' => $allAges->filter(fn($a) => $a >= 15 && $a <= 19)->count(),
            'age_20_49' => $allAges->filter(fn($a) => $a >= 20 && $a <= 49)->count(),
        ]]));
    }
}
