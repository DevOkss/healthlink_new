<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\EnvironmentalSanitationType;
use App\Models\Household;
use App\Services\OfficialScope;
use App\Services\ScopeService;
use Illuminate\Http\Request;

// Household is the top-level survey record. This is the endpoint that returns a
// household with its whole tree (families + members) for offline download.
class HouseholdController extends Controller {
    public function index(Request $request) {
        $q = Household::with(['barangay', 'cluster', 'sanitationTypes', 'families.members'])
            ->when($request->barangay_ids || $request->barangay_id, fn($w) => $w->whereIn('barangay_id',
                ScopeService::intList($request->barangay_ids ?? $request->barangay_id)))
            ->when($request->cluster_id, fn($w) => $w->where('cluster_id', $request->cluster_id))
            ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
            ->when($request->purok, fn($w) => $w->where('purok', $request->purok))
            ->when($request->search, fn($w) => $w->where(fn($x) => $x
                ->where('household_no', 'like', "%{$request->search}%")
                ->orWhere('household_name', 'like', "%{$request->search}%")))
            ->when($request->family, fn($w) => $w->whereHas('families', fn($x) => $x
                ->where('family_name', 'like', "%{$request->family}%")))
            ->orderByDesc('id');
        // §13: BHWs are scoped to assigned barangays, RHMs to their cluster.
        // An unassigned unit-scoped caller gets a clean empty page, never
        // city-wide rows, and ?official=1 can only narrow.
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
        // ?official=1 — only households in PHN-received submissions (Tab 1).
        if ($request->boolean('official')) {
            $ids = OfficialScope::householdIds(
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
            'household_no' => 'required|string|max:50',
            'household_name' => 'required|string|max:255',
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
        // Natural-key dedup: same household_no + purok + barangay + year is one
        // household. A re-sync or double entry returns 409 with the existing
        // record instead of duplicating.
        $existing = Household::where('barangay_id', $data['barangay_id'])
            ->where('purok', $data['purok'])
            ->where('calendar_year', $data['calendar_year'])
            ->where('household_no', $data['household_no'])
            ->first();
        if ($existing) {
            return response()->json(['message' => 'Duplicate: this household already exists for this purok and year.', 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
        }
        $household = Household::create([
            'household_no' => $data['household_no'],
            'household_name' => $data['household_name'],
            'purok' => $data['purok'],
            'calendar_year' => $data['calendar_year'],
            'water_sanitation' => $data['water_sanitation'],
            'water_source_id' => $data['water_source_id'] ?? null,
            'barangay_id' => $data['barangay_id'],
            'cluster_id' => $barangay->cluster_id,
            'created_by' => $user->id,
        ]);
        if (!empty($data['sanitation'])) {
            $ids = EnvironmentalSanitationType::whereIn('slug', $data['sanitation'])->orWhereIn('name', $data['sanitation'])->pluck('id');
            $household->sanitationTypes()->sync($ids);
        }
        return response()->json(['data' => $household->load(['sanitationTypes'])], 201);
    }

    public function show(Request $request, Household $household) {
        // This is the endpoint behind "Download a single household". Scoping the
        // search box is not enough on its own — without this, a BHW could pull
        // any household in the city, and all its members, just by guessing the
        // ID in the URL.
        ScopeService::assertCanAccessRecord($request, 'household', $household->id);
        return response()->json(['data' => $household->load([
            'barangay', 'cluster', 'sanitationTypes', 'families.members',
        ])]);
    }

    public function update(Request $request, Household $household) {
        ScopeService::assertCanAccessRecord($request, 'household', $household->id);
        $data = $request->validate([
            'household_no' => 'sometimes|string|max:50',
            'household_name' => 'sometimes|string|max:255',
            'purok' => 'sometimes|string|max:255',
            'water_sanitation' => 'sometimes|in:Improved,Natural,Questionable',
            'water_source_id' => 'nullable|exists:water_source_types,id',
            'sanitation' => 'nullable|array',
        ]);
        if (!ScopeService::canAccessBarangay($request->user(), $household->barangay_id, $data['purok'] ?? $household->purok)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        // §12: never silently overwrite a PHN-received (official) record
        if (OfficialScope::isReceived('household', $household->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $sanitation = $data['sanitation'] ?? null;
        unset($data['sanitation']);
        $household->fill($data);
        $household->save();
        if (is_array($sanitation)) {
            $ids = EnvironmentalSanitationType::whereIn('slug', $sanitation)->orWhereIn('name', $sanitation)->pluck('id');
            $household->sanitationTypes()->sync($ids);
        }
        return response()->json(['data' => $household->load(['sanitationTypes', 'families.members'])]);
    }

    public function destroy(Request $request, Household $household) {
        ScopeService::assertCanAccessRecord($request, 'household', $household->id);
        if (OfficialScope::isReceived('household', $household->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $household->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
