<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\Request;

class EligibilityController extends Controller {
    // The Deworming / Vitamin A eligibility lists (§8, §22 step 7): members of
    // PHN-received households inside the D/V age windows. The cohort is derived
    // at read time — no eligibility table exists — and this controller
    // implements contracts/eligibility.yaml. Scoped to the caller's unit (§13)
    // with the shipped fail-closed doctrine: an unassigned unit-scoped role
    // matches nothing, and an explicit barangay_id/purok filters — it never
    // widens. Official-only by construction (plan ruling R5): receipt of the
    // household by the PHN is the gate, and there is no working-list mode.
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        // The only validated parameter (EligibilityTypeQueryParam): 422 fires
        // before the receipt gate or any scoping, so a refused request learns
        // nothing about the data (x-official-gate.ordering).
        $request->validate(['type' => 'required|in:deworming,vitamin_a']);
        ['upper' => $upper, 'lower' => $lower] = $this->windowBounds($request->type);

        // Official gate (x-official-gate): every row belongs to a PHN-received
        // household. An empty received set short-circuits before scoping or
        // pagination — for every role, admin included — with the shipped
        // empty-gate envelope (WraController.php:63-65).
        $receivedIds = \App\Services\OfficialScope::householdIds($request->calendar_year ? (int) $request->calendar_year : null);
        if (empty($receivedIds)) {
            return response()->json(['data' => [], 'meta' => ['official_only' => true, 'message' => 'No PHN-received records yet']]);
        }

        $barangayId = $request->barangay_id ? (int) $request->barangay_id : null;
        $barangayIds = \App\Services\ScopeService::userBarangayIds($user);
        $clusterIds = \App\Services\ScopeService::userClusterIds($user);

        // A BHW with no explicit purok is narrowed to their assigned purok(s),
        // the same rule GET /api/wra applies (WraController.php:30-31).
        $puroks = $request->purok ? [$request->purok] : [];
        if ($slug === 'bhw' && !$puroks) $puroks = \App\Services\ScopeService::userPuroks($user);

        $q = Member::with(['household.family.barangay'])
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower)
            // Receipt gate: members.household_id must be in the received set.
            ->whereIn('household_id', $receivedIds)
            // An explicit barangay_id is a filter, never a replacement for the
            // caller's assignment: it ANDs with the scope clauses below, so an
            // out-of-scope id yields an empty page (WraController.php:37-44).
            ->when($barangayId, fn($w) => $w->whereHas('household.family', fn($x) => $x->where('barangay_id', $barangayId)))
            // The assignment clauses are unconditional, so an explicit id
            // intersects with them instead of skipping them. An empty
            // assignment matches nothing rather than everything
            // (SubmissionController.php:70/:74, MasterlistController.php:30-35).
            ->when(in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => empty($barangayIds) ? $w->whereRaw('1 = 0') : $w->whereHas('household.family', fn($x) => $x->whereIn('barangay_id', $barangayIds)))
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => empty($clusterIds) ? $w->whereRaw('1 = 0') : $w->whereHas('household.family', fn($x) => $x->whereIn('cluster_id', $clusterIds)))
            ->when($puroks, fn($w) => $w->whereHas('household.family', fn($x) => $x->whereIn('purok', $puroks)))
            ->when($request->search, fn($w) => $w->where(function ($x) use ($request) {
                $x->where('first_name', 'like', "%{$request->search}%")
                  ->orWhere('last_name', 'like', "%{$request->search}%");
            }))
            ->orderBy('birth_date');

        // No sex filter and no dynamic age attribute on rows: the contract
        // declares neither (x-eligibility-window-rule.no-sex-filter;
        // EligibilityMemberRow) — E4 amends the contract first if the design
        // needs one.
        $page = $q->paginate($request->integer('per_page', 15));
        return response()->json(array_merge($page->toArray(), ['summary' => [
            'official_only' => true,
            'total' => $page->total(),
        ]]));
    }

    // The two D/V windows (x-eligibility-window-rule): deworming keeps members
    // aged 1–19 whole years, Vitamin A those aged 6–59 whole months. Both run
    // as birth-date comparisons in SQL. A member is IN once they have reached
    // the window's start (birth_date <= now - start: in on the 1st birthday,
    // at 6 months) and stays IN until they reach its end (birth_date > now -
    // end: out on the 20th birthday, at 60 months — the fifth birthday). The
    // bounds are equivalent to Member::isDewormingEligible() /
    // Member::isVitaminAEligible() (Member.php:11-12); the equivalence is
    // pinned by the boundary tests, not assumed.
    private function windowBounds(string $type): array {
        return $type === 'deworming'
            ? ['upper' => now()->subYears(1)->toDateString(), 'lower' => now()->subYears(20)->toDateString()]
            : ['upper' => now()->subMonths(6)->toDateString(), 'lower' => now()->subMonths(60)->toDateString()];
    }
}
