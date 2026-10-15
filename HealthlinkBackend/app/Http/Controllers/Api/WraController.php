<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\Request;

class WraController extends Controller {
    // Women of Reproductive Age (15–49): the family-planning target population.
    // Scoped to the caller's unit (§13). Official-only by default (derived from
    // PHN-received submissions like the former masterlist); pass official=0
    // for the working list.
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        $upper = now()->subYears(15)->toDateString();
        $lower = now()->subYears(50)->toDateString();

        $barangayId = $request->barangay_id ? (int) $request->barangay_id : null;
        $barangayIds = \App\Services\ScopeService::userBarangayIds($user);
        $clusterIds = \App\Services\ScopeService::userClusterIds($user);

        $q = Member::with(['household.family.barangay'])
            ->where('sex', 'Female')
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower)
            ->when($barangayId, fn($w) => $w->whereHas('household.family', fn($x) => $x->where('barangay_id', $barangayId)))
            ->when(!$barangayId && in_array($slug, ['bhw', 'bhw-head'], true) && !empty($barangayIds),
                fn($w) => $w->whereHas('household.family', fn($x) => $x->whereIn('barangay_id', $barangayIds)))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true) && !empty($clusterIds),
                fn($w) => $w->whereHas('household.family', fn($x) => $x->whereIn('cluster_id', $clusterIds)))
            ->when($request->purok, fn($w) => $w->whereHas('household.family', fn($x) => $x->where('purok', $request->purok)))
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
            'age_15_19' => $allAges->filter(fn($a) => $a >= 15 && $a <= 19)->count(),
            'age_20_49' => $allAges->filter(fn($a) => $a >= 20 && $a <= 49)->count(),
        ]]));
    }
}
