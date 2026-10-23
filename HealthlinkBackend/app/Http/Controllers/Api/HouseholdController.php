<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Household;
use App\Services\ScopeService;
use Illuminate\Http\Request;

class HouseholdController extends Controller {
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $q = Household::with(['family.barangay', 'members'])
            ->when($request->family_id, fn($w) => $w->where('family_id', $request->family_id))
            ->when($request->calendar_year, fn($w) => $w->whereHas('family', fn($x) => $x->where('calendar_year', $request->calendar_year)))
            ->when($request->barangay_id, fn($w) => $w->whereHas('family', fn($x) => $x->where('barangay_id', $request->barangay_id)))
            // Grouped: AND binds tighter than OR, so an ungrouped orWhere here would leave
            // `household_name LIKE ?` outside the barangay/cluster scope applied below.
            ->when($request->search, fn($w) => $w->where(fn($x) => $x
                ->where('household_name', 'like', "%{$request->search}%")
                ->orWhere('household_no', 'like', "%{$request->search}%")))
            ->orderByDesc('id');
        // §13: BHWs see households of their assigned barangays; RHMs of their cluster
        if (in_array($slug, ['bhw', 'bhw-head'], true)) {
            $ids = \App\Services\ScopeService::userBarangayIds($user);
            // A6 (ledger 7): an unassigned unit-scoped caller gets a clean
            // empty page - never the city-wide household list, and the
            // ?official=1 id-list below can only narrow, never widen.
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereHas('family', fn($w) => $w->whereIn('barangay_id', $ids));
        } elseif (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $ids = \App\Services\ScopeService::userClusterIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereHas('family', fn($w) => $w->whereIn('cluster_id', $ids));
        }
        // ?official=1 — only households in PHN-received submissions (Tab 1).
        if ($request->boolean('official')) {
            $ids = \App\Services\OfficialScope::householdIds(
                $request->calendar_year ? (int) $request->calendar_year : null
            );
            $q->whereIn('id', $ids);
        }
        // ?submittable=1 — synced working records not currently in-flight or
        // finalized (Tab 2, ready to bundle into a submission).
        if ($request->boolean('submittable')) {
            $busy = \App\Models\Submission::whereIn('status', ['submitted', 'approved', 'forwarded', 'received'])
                ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
                ->with('items')->get()
                ->flatMap(fn($s) => $s->items->where('record_type', 'household')->pluck('record_id'))
                ->unique()->values()->toArray();
            if (!empty($busy)) $q->whereNotIn('id', $busy);
        }
        return response()->json($q->paginate($request->integer('per_page', 15)));
    }
    public function store(Request $request) {
        $data = $request->validate([
            'family_id' => 'required|exists:families,id',
            'household_no' => 'required|string|max:50',
            'household_name' => 'required|string|max:255',
            'is_4ps' => 'boolean',
        ]);
        $family = \App\Models\Family::findOrFail($data['family_id']);
        if (!ScopeService::canAccessBarangay($request->user(), $family->barangay_id, $family->purok)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $hh = Household::create($data);
        return response()->json(['data' => $hh], 201);
    }
    public function show(Request $request, Household $household) {
        // This is the endpoint behind "Download a single household". Scoping the
        // search box is not enough on its own — without this, a BHW could pull
        // any household in the city, and all its members, just by guessing the
        // ID in the URL.
        ScopeService::assertCanAccessRecord($request, 'household', $household->id);
        // family.barangay is included so a BHW can pull one household (plus its
        // members and service records) onto the device for offline editing.
        return response()->json(['data' => $household->load(['family.barangay', 'members'])]);
    }
    public function update(Request $request, Household $household) {
        ScopeService::assertCanAccessRecord($request, 'household', $household->id);
        $data = $request->validate([
            'household_no' => 'sometimes|string|max:50',
            'household_name' => 'sometimes|string|max:255',
            'is_4ps' => 'sometimes|boolean',
        ]);
        if (\App\Services\OfficialScope::isReceived('household', $household->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $household->fill($data);
        $household->save();
        return response()->json(['data' => $household->load(['family', 'members'])]);
    }
    public function destroy(Request $request, Household $household) {
        ScopeService::assertCanAccessRecord($request, 'household', $household->id);
        if (\App\Services\OfficialScope::isReceived('household', $household->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $household->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
