<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Household;
use App\Models\Member;
use Illuminate\Http\Request;

class MemberController extends Controller {
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $q = Member::with('household.family')
            ->when($request->household_id, fn($w) => $w->where('household_id', $request->household_id))
            // Grouped: AND binds tighter than OR, so an ungrouped orWhere here would leave
            // `first_name LIKE ?` outside the barangay/cluster scope applied below.
            ->when($request->search, fn($w) => $w->where(fn($x) => $x
                ->where('first_name', 'like', "%{$request->search}%")
                ->orWhere('last_name', 'like', "%{$request->search}%")))
            ->orderByDesc('id');
        // §13: BHWs see members of their assigned barangays; RHMs of their cluster
        if (in_array($slug, ['bhw', 'bhw-head'], true)) {
            $ids = \App\Services\ScopeService::userBarangayIds($user);
            // A6 (ledger 6): an unassigned unit-scoped caller gets a clean
            // empty page - never the city-wide member list.
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereHas('household.family', fn($w) => $w->whereIn('barangay_id', $ids));
        } elseif (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $ids = \App\Services\ScopeService::userClusterIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereHas('household.family', fn($w) => $w->whereIn('cluster_id', $ids));
        }
        return response()->json($q->paginate($request->integer('per_page', 15)));
    }
    public function store(Request $request) {
        $data = $request->validate([
            'household_id' => 'required|exists:households,id',
            'first_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'last_name' => 'required|string|max:100',
            'birth_date' => 'required|date|before_or_equal:today',
            'sex' => 'required|in:Male,Female',
            'relationship' => 'required|string|max:100',
            'civil_status' => 'required|string|max:50',
            'philhealth_id' => 'nullable|string|max:50',
        ]);
        $household = Household::with('family')->findOrFail($data['household_id']);
        if (!\App\Services\ScopeService::canAccessBarangay($request->user(), $household->family->barangay_id, $household->family->purok)) {
            return response()->json(['message' => 'Forbidden for this barangay/purok'], 403);
        }
        // Natural-key dedup: same name + birth date in one household is one person.
        $existing = Member::where('household_id', $household->id)
            ->where('first_name', $data['first_name'])
            ->where('last_name', $data['last_name'])
            ->whereDate('birth_date', $data['birth_date'])
            ->first();
        if ($existing) {
            return response()->json(['message' => 'Duplicate: this member already exists in this household.', 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
        }
        $m = Member::create($data);
        return response()->json(['data' => $m], 201);
    }
    public function show(Request $request, Member $member) {
        \App\Services\ScopeService::assertCanAccessRecord($request, 'member', $member->id);
        $member->load('household.family');
        $data = $member->toArray();
        $data['eligibility'] = [
            'deworming' => $member->isDewormingEligible(),
            'vitamin_a' => $member->isVitaminAEligible(),
            'family_planning' => $member->isFamilyPlanningEligible(),
        ];
        return response()->json(['data' => $data]);
    }
    public function update(Request $request, Member $member) {
        \App\Services\ScopeService::assertCanAccessRecord($request, 'member', $member->id);
        $data = $request->validate([
            'first_name' => 'sometimes|string|max:100', 'middle_name' => 'nullable|string|max:100',
            'last_name' => 'sometimes|string|max:100', 'birth_date' => 'sometimes|date|before_or_equal:today',
            'sex' => 'sometimes|in:Male,Female', 'relationship' => 'sometimes|string|max:100',
            'civil_status' => 'sometimes|string|max:50', 'philhealth_id' => 'nullable|string|max:50',
        ]);
        if (\App\Services\OfficialScope::isReceived('member', $member->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $member->fill($data);
        $member->save();
        return response()->json(['data' => $member]);
    }
    public function destroy(Request $request, Member $member) {
        \App\Services\ScopeService::assertCanAccessRecord($request, 'member', $member->id);
        if (\App\Services\OfficialScope::isReceived('member', $member->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        // Headship lives on the member row (is_head) and dies with it — no pointer to clear.
        $member->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
