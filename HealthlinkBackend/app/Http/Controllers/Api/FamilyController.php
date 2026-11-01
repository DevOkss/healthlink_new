<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Services\OfficialScope;
use App\Services\ScopeService;
use Illuminate\Http\Request;

// Family is a family within a household. Household-level fields (household_no,
// purok, barangay, calendar_year, water/sanitation) live on the household.
class FamilyController extends Controller {
    public function index(Request $request) {
        $q = Family::with(['household.barangay', 'household.cluster', 'members'])
            ->when($request->household_id, fn($w) => $w->where('household_id', $request->household_id))
            ->when($request->barangay_id, fn($w) => $w->whereHas('household', fn($x) => $x->where('barangay_id', $request->barangay_id)))
            ->when($request->cluster_id, fn($w) => $w->whereHas('household', fn($x) => $x->where('cluster_id', $request->cluster_id)))
            ->when($request->calendar_year, fn($w) => $w->whereHas('household', fn($x) => $x->where('calendar_year', $request->calendar_year)))
            ->when($request->purok, fn($w) => $w->whereHas('household', fn($x) => $x->where('purok', $request->purok)))
            ->when($request->search, fn($w) => $w->where('family_name', 'like', "%{$request->search}%"))
            ->orderByDesc('id');
        // §13: BHWs are scoped to assigned barangays, RHMs to their cluster.
        $user = $request->user()->load('role');
        if (in_array($user->role->slug, ['bhw', 'bhw-head'], true)) {
            $ids = ScopeService::userBarangayIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereHas('household', fn($x) => $x->whereIn('barangay_id', $ids));
        } elseif (in_array($user->role->slug, ['rhm', 'rhm-head'], true)) {
            $ids = ScopeService::userClusterIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereHas('household', fn($x) => $x->whereIn('cluster_id', $ids));
        }
        return response()->json($q->paginate($request->integer('per_page', 15)));
    }

    public function store(Request $request) {
        $data = $request->validate([
            'household_id' => 'required|exists:households,id',
            'family_name' => 'required|string|max:255',
            'is_4ps' => 'boolean',
        ]);
        $household = \App\Models\Household::findOrFail($data['household_id']);
        if (!ScopeService::canAccessBarangay($request->user(), $household->barangay_id, $household->purok)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $existing = Family::where('household_id', $household->id)
            ->where('family_name', $data['family_name'])
            ->first();
        if ($existing) {
            return response()->json(['message' => 'Duplicate: this family already exists in the household.', 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
        }
        $family = Family::create([
            'household_id' => $household->id,
            'family_name' => $data['family_name'],
            'is_4ps' => $data['is_4ps'] ?? false,
        ]);
        return response()->json(['data' => $family], 201);
    }

    public function show(Request $request, Family $family) {
        ScopeService::assertCanAccessRecord($request, 'family', $family->id);
        return response()->json(['data' => $family->load([
            'household.barangay', 'household.cluster', 'household.sanitationTypes', 'members',
        ])]);
    }

    public function update(Request $request, Family $family) {
        ScopeService::assertCanAccessRecord($request, 'family', $family->id);
        $data = $request->validate([
            'family_name' => 'sometimes|string|max:255',
            'is_4ps' => 'sometimes|boolean',
            'head_member_id' => 'nullable|exists:members,id',
        ]);
        // §12: never silently overwrite a PHN-received (official) record
        if (OfficialScope::isReceived('family', $family->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        // One head per family: must be an existing member of this family (no
        // duplicate info, §6). Headship is the member's is_head flag
        // (relationship stays free text): clear every flag in the family, then
        // set the new head — the old head is automatically unmarked in the same
        // transaction.
        if (array_key_exists('head_member_id', $data) && !empty($data['head_member_id'])) {
            $head = \App\Models\Member::find($data['head_member_id']);
            if (!$head || $head->family_id !== $family->id) {
                return response()->json(['message' => 'Household head must be an existing member of this family.'], 422);
            }
            \Illuminate\Support\Facades\DB::transaction(function () use ($family, $head) {
                \App\Models\Member::where('family_id', $family->id)->update(['is_head' => false]);
                $head->update(['is_head' => true]);
            });
            unset($data['head_member_id']);
        }
        $family->fill($data);
        $family->save();
        return response()->json(['data' => $family->load('members')]);
    }

    public function destroy(Request $request, Family $family) {
        ScopeService::assertCanAccessRecord($request, 'family', $family->id);
        if (OfficialScope::isReceived('family', $family->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $family->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
