<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\EnvironmentalSanitationType;
use App\Models\Family;
use App\Services\ScopeService;
use Illuminate\Http\Request;

class FamilyController extends Controller {
    public function index(Request $request) {
        $q = Family::with(['barangay', 'cluster', 'sanitationTypes', 'households.members'])
            ->when($request->barangay_id, fn($w) => $w->where('barangay_id', $request->barangay_id))
            ->when($request->cluster_id, fn($w) => $w->where('cluster_id', $request->cluster_id))
            ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
            ->when($request->purok, fn($w) => $w->where('purok', $request->purok))
            ->when($request->search, fn($w) => $w->where('family_name', 'like', "%{$request->search}%"))
            ->when($request->household, fn($w) => $w->whereHas('households', fn($x) => $x
                ->where('household_no', 'like', "%{$request->household}%")
                ->orWhere('household_name', 'like', "%{$request->household}%")))
            ->orderByDesc('id');
        // §13: BHWs are scoped to assigned barangays, RHMs to their cluster
        // (the RHM branch is new - ledger 8). An unassigned unit-scoped
        // caller gets a clean empty page, never city-wide rows.
        $user = $request->user()->load('role');
        if (in_array($user->role->slug, ['bhw', 'bhw-head'], true)) {
            $ids = ScopeService::userBarangayIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereIn('barangay_id', $ids);
        } elseif (in_array($user->role->slug, ['rhm', 'rhm-head'], true)) {
            $ids = ScopeService::userClusterIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereIn('cluster_id', $ids);
        }
        return response()->json($q->paginate($request->integer('per_page', 15)));
    }

    public function store(Request $request) {
        $data = $request->validate([
            'family_name' => 'required|string|max:255',
            'purok' => 'required|string|max:255',
            'calendar_year' => 'required|integer|min:2000|max:2100',
            'water_sanitation' => 'required|in:Improved,Natural,Questionable',
            'water_source_id' => 'nullable|exists:water_source_types,id',
            'barangay_id' => 'required|exists:barangays,id',
            'sanitation' => 'nullable|array',
            'sanitation.*' => 'string',
        ]);
        $user = $request->user();
        if (!ScopeService::canAccessBarangay($user, (int) $data['barangay_id'], $data['purok'])) {
            return response()->json(['message' => 'Forbidden for this barangay/purok'], 403);
        }
        $barangay = \App\Models\Barangay::find($data['barangay_id']);
        // Natural-key dedup: same name + purok + barangay + year is one family.
        // A re-sync or double entry returns 409 with the existing record instead of duplicating.
        $existing = Family::where('barangay_id', $data['barangay_id'])
            ->where('purok', $data['purok'])
            ->where('calendar_year', $data['calendar_year'])
            ->where('family_name', $data['family_name'])
            ->first();
        if ($existing) {
            return response()->json(['message' => 'Duplicate: this family already exists for this purok and year.', 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
        }
        $family = Family::create([
            'family_name' => $data['family_name'], 'purok' => $data['purok'],
            'calendar_year' => $data['calendar_year'], 'water_sanitation' => $data['water_sanitation'],
            'water_source_id' => $data['water_source_id'] ?? null,
            'barangay_id' => $data['barangay_id'], 'cluster_id' => $barangay->cluster_id,
            'created_by' => $user->id,
        ]);
        if (!empty($data['sanitation'])) {
            $ids = EnvironmentalSanitationType::whereIn('slug', $data['sanitation'])->orWhereIn('name', $data['sanitation'])->pluck('id');
            $family->sanitationTypes()->sync($ids);
        }
        return response()->json(['data' => $family->load(['sanitationTypes'])], 201);
    }

    public function show(Request $request, Family $family) {
        ScopeService::assertCanAccessRecord($request, 'family', $family->id);
        return response()->json(['data' => $family->load(['barangay', 'cluster', 'sanitationTypes', 'households.members'])]);
    }

    public function update(Request $request, Family $family) {
        $data = $request->validate([
            'family_name' => 'sometimes|string|max:255',
            'purok' => 'sometimes|string|max:255',
            'water_sanitation' => 'sometimes|in:Improved,Natural,Questionable',
            'water_source_id' => 'nullable|exists:water_source_types,id',
            'sanitation' => 'nullable|array',
            'head_member_id' => 'nullable|exists:members,id',
        ]);
        if (!ScopeService::canAccessBarangay($request->user(), $family->barangay_id, $data['purok'] ?? $family->purok)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        // §12: never silently overwrite a PHN-received (official) record
        if (\App\Services\OfficialScope::isReceived('family', $family->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        // One head per family: must be an existing member of this family (no duplicate info, §6).
        // Headship is the member's is_head flag (relationship stays free text):
        // clear every flag in the family, then set the new head — the old head
        // is automatically unmarked in the same transaction.
        if (array_key_exists('head_member_id', $data) && !empty($data['head_member_id'])) {
            $head = \App\Models\Member::with('household')->find($data['head_member_id']);
            if (!$head || !$head->household || $head->household->family_id !== $family->id) {
                return response()->json(['message' => 'Head must be an existing member of this family.'], 422);
            }
            $hhIds = $family->households()->pluck('id');
            \Illuminate\Support\Facades\DB::transaction(function () use ($hhIds, $head) {
                \App\Models\Member::whereIn('household_id', $hhIds)->update(['is_head' => false]);
                $head->update(['is_head' => true]);
            });
            unset($data['head_member_id']);
        }
        $family->fill($data);
        $family->save();
        if (array_key_exists('sanitation', $data) && is_array($data['sanitation'])) {
            $ids = EnvironmentalSanitationType::whereIn('slug', $data['sanitation'])->orWhereIn('name', $data['sanitation'])->pluck('id');
            $family->sanitationTypes()->sync($ids);
        }
        return response()->json(['data' => $family->load('sanitationTypes')]);
    }

    public function destroy(Request $request, Family $family) {
        ScopeService::assertCanAccessRecord($request, 'family', $family->id);
        if (\App\Services\OfficialScope::isReceived('family', $family->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $family->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
