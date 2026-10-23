<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\Request;

class MasterlistController extends Controller {
    // Official roster derived from PHN-received submissions only (§8, §11).
    // In-progress (draft/submitted/returned/approved/forwarded) records are
    // never listed. Scoped to the caller's unit (§13).
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        $receivedIds = \App\Models\Submission::where('status', 'received')
            ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
            ->with('items')->get()->flatMap(fn($s) => $s->items->where('record_type', 'member')->pluck('record_id'))->unique()->values();

        if ($receivedIds->isEmpty()) {
            return response()->json(['data' => [], 'meta' => ['official_only' => true, 'message' => 'No PHN-received records yet']]);
        }

        $barangayId = $request->barangay_id ? (int) $request->barangay_id : null;
        $barangayIds = \App\Services\ScopeService::userBarangayIds($user);
        $clusterIds = \App\Services\ScopeService::userClusterIds($user);

        $q = Member::with('household.family.barangay')
            ->whereIn('id', $receivedIds)
            ->when($barangayId, fn($w) => $w->whereHas('household.family', fn($x) => $x->where('barangay_id', $barangayId)))
            // A6 (ledger 9): an unassigned unit-scoped caller matches no unit
            // and gets a clean empty page - never the city-wide roster.
            ->when(!$barangayId && in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => empty($barangayIds) ? $w->whereRaw('1 = 0') : $w->whereHas('household.family', fn($x) => $x->whereIn('barangay_id', $barangayIds)))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => empty($clusterIds) ? $w->whereRaw('1 = 0') : $w->whereHas('household.family', fn($x) => $x->whereIn('cluster_id', $clusterIds)))
            ->when($request->search, fn($w) => $w->where('last_name', 'like', "%{$request->search}%"));
        return response()->json($q->paginate($request->integer('per_page', 15)));
    }
}
