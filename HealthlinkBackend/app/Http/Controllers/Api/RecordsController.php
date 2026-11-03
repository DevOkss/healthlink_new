<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Models\Submission;
use Illuminate\Http\Request;

class RecordsController extends Controller {
    // Feed types the UI can filter by. 'wra' is a derived cohort of official
    // members, not a stored record type (§8 masterlist).
    public const TYPES = ['household', 'deworming', 'vitamin_a', 'family_planning', 'wra'];
    private const CAP = 5000;

    // Unified official record feed (§11, §24): every household and health-service
    // record a BHW submitted and the PHN received, in one list. Only received
    // submissions qualify — draft/submitted/returned/approved/forwarded records
    // are working data and never appear here.
    // Scoped to the caller's unit (§13): barangay (+purok for BHW) for
    // BHW/BHW Head, cluster for RHM/RHM Head, everything for PHN/Admin.
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        $type = in_array($request->type, self::TYPES, true) ? $request->type : null;
        $types = $type ? [$type] : array_slice(self::TYPES, 0, 4);

        $received = $this->receivedInScope($user, $slug, $request->calendar_year);
        $rows = [];
        $counts = [];
        foreach ($types as $t) {
            $built = $t === 'wra'
                ? $this->buildWra($received, $user, $slug, $request)
                : $this->build($t, $received[$t] ?? [], $user, $slug, $request);
            $counts[$t] = count($built);
            $rows = array_merge($rows, $built);
        }
        // WRA is a summary tile, not a filtered result — it is counted on every
        // request so the card stays populated whichever type is selected.
        if ($type !== 'wra') {
            $counts['wra'] = count($this->buildWra($received, $user, $slug, $request));
        }

        // Newest first; records without a usable date sink to the bottom.
        usort($rows, fn($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        $perPage = max(1, min(100, $request->integer('per_page', 25)));
        $page = max(1, $request->integer('page', 1));
        return response()->json([
            'data' => array_slice($rows, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'total' => count($rows),
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => max(1, (int) ceil(count($rows) / $perPage)),
                'counts' => $counts,
                'official_only' => true,
            ],
        ]);
    }

    // One official record in full, plus the same household's earlier years.
    // Scoped exactly like the feed, so a unit-scoped role cannot read a record
    // it would not be allowed to list.
    public function show(Request $request, string $type, int $id) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $type = $type === 'wra' ? 'member' : $type;
        if (!in_array($type, ['household', 'member', 'deworming', 'vitamin_a', 'family_planning'], true)) {
            return response()->json(['message' => 'Unknown record type.'], 404);
        }

        $class = \App\Services\RecordPresenter::modelFor($type);
        // Only load the relations this type actually has — asking a Household
        // for `member` is an undefined-relationship error, not an empty result.
        // `members` rides along so the feed can report household size without
        // an N+1 (nested withCount is not supported for two-hop paths).
        $with = match ($type) {
            'household' => ['barangay', 'cluster', 'sanitationTypes', 'families.members'],
            'member' => ['family.household.barangay', 'family.household.sanitationTypes', 'family.household.families.members'],
            default => ['member.family.household.barangay', 'member.family.household.sanitationTypes', 'member.family.household.families.members'],
        };
        $q = $class::query()->with($with);
        $f = $this->filters($user, $slug, $request);

        // Path from the record up to its household, which is where barangay and
        // cluster live. A member hangs off a family; a service record hangs off
        // a member.
        $toHousehold = match ($type) {
            'household' => null,
            'member' => 'family.household',
            default => 'member.family.household',
        };

        // The assignment clauses are unconditional, so an empty assignment
        // matches nothing rather than everything (ReportScope.php:105-106).
        if (in_array($slug, ['bhw', 'bhw-head'], true)) {
            $b = \App\Services\ScopeService::userBarangayIds($user);
            $toHousehold
                ? $q->whereHas($toHousehold, fn($x) => $x->whereIn('barangay_id', $b))
                : $q->whereIn('barangay_id', $b);
        } elseif (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $c = \App\Services\ScopeService::userClusterIds($user);
            $toHousehold
                ? $q->whereHas($toHousehold, fn($x) => $x->whereIn('cluster_id', $c))
                : $q->whereIn('cluster_id', $c);
        }
        // Explicit filters narrow further but never widen.
        if ($f['barangayIds']) {
            $toHousehold
                ? $q->whereHas($toHousehold, fn($x) => $x->whereIn('barangay_id', $f['barangayIds']))
                : $q->whereIn('barangay_id', $f['barangayIds']);
        }
        if ($f['clusterId']) {
            $toHousehold
                ? $q->whereHas($toHousehold, fn($x) => $x->where('cluster_id', $f['clusterId']))
                : $q->where('cluster_id', $f['clusterId']);
        }
        if ($f['puroks']) {
            $toHousehold
                ? $q->whereHas($toHousehold, fn($x) => $x->whereIn('purok', $f['puroks']))
                : $q->whereIn('purok', $f['puroks']);
        }

        $rec = $q->find($id);
        if (!$rec) return response()->json(['message' => 'Record not found in your scope.'], 404);

        // The official gate for the two closed types. The list sibling already
        // builds its rows from receivedInScope(); this single-record path used
        // to serve the same un-received dose by id. The refusal reuses this
        // endpoint's own not-found body verbatim, so "exists but not received"
        // is byte-identical to "does not exist" — anything else is an oracle
        // for dose ids. household, member, wra and family_planning keep their
        // scope-only path unchanged.
        if (\App\Services\OfficialServiceRecords::isClosedType($type)
            && !\App\Services\OfficialServiceRecords::isOfficial($type, (int) $rec->id, (int) $rec->calendar_year)) {
            return response()->json(['message' => 'Record not found in your scope.'], 404);
        }

        return response()->json([
            'data' => \App\Services\RecordPresenter::row($type, $rec),
            'household' => \App\Services\RecordPresenter::householdDetail($rec),
            'history' => \App\Services\RecordPresenter::householdHistory($rec),
        ]);
    }

    // record_type => ids locked in received submissions the caller may see.
    // Scoping the SUBMISSION query first keeps this cheap for unit-scoped roles.
    private function receivedInScope($user, string $slug, $calendarYear): array {
        $q = Submission::where('status', 'received');
        if ($calendarYear) $q->where('calendar_year', $calendarYear);
        // The assignment clauses are unconditional, so an empty assignment
        // matches nothing rather than everything (ReportScope.php:105-106).
        if (in_array($slug, ['bhw', 'bhw-head'], true)) {
            $b = \App\Services\ScopeService::userBarangayIds($user);
            $q->whereIn('barangay_id', $b);
        } elseif (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $c = \App\Services\ScopeService::userClusterIds($user);
            $q->whereIn('cluster_id', $c);
        }
        $map = [];
        foreach ($q->with('items')->get() as $s) {
            foreach ($s->items as $it) $map[$it->record_type][] = $it->record_id;
        }
        foreach ($map as $k => $v) $map[$k] = array_values(array_unique($v));

        // D/V no longer ride submissions: their official ids come from the
        // received households in this caller's scope, including households
        // reached through received member/family items.
        $householdIds = $map['household'] ?? [];
        $memberIds = $map['member'] ?? [];
        $familyIds = $map['family'] ?? [];
        if ($memberIds) {
            $familyIds = array_merge($familyIds, \App\Models\Member::whereIn('id', $memberIds)->pluck('family_id')->all());
        }
        if ($familyIds) {
            $householdIds = array_merge($householdIds,
                \App\Models\Family::whereIn('id', array_values(array_unique($familyIds)))->pluck('household_id')->all());
        }
        $dv = \App\Services\OfficialServiceRecords::forHouseholds($householdIds);
        $map['deworming'] = $dv['deworming'];
        $map['vitamin_a'] = $dv['vitamin_a'];
        return $map;
    }

    // Shared filters. $puroks is a list because a BHW may hold several
    // assignments on the user_barangays pivot; barangayIds is a list because
    // the UI lets a reviewer pick several at once.
    // Accepts ?barangay_ids=1,2,3 or ?barangay_ids[]=1&barangay_ids[]=2, and
    // still honours the older single ?barangay_id=.
    private function filters($user, string $slug, Request $request): array {
        $puroks = $request->purok ? [$request->purok] : [];
        if ($slug === 'bhw' && !$puroks) $puroks = \App\Services\ScopeService::userPuroks($user);
        return [
            'from' => $request->date_from ?: null,
            'to' => $request->date_to ?: null,
            'barangayIds' => $this->intList($request->barangay_ids ?? $request->barangay_id),
            'clusterId' => $request->cluster_id ? (int) $request->cluster_id : null,
            'puroks' => $puroks,
            'search' => trim((string) $request->search),
        ];
    }

    private function intList($raw): array {
        if (empty($raw)) return [];
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        return array_values(array_unique(array_filter(array_map('intval', $parts))));
    }

    private function build(string $type, array $ids, $user, string $slug, Request $request): array {
        if (empty($ids)) return [];
        $f = $this->filters($user, $slug, $request);

        if ($type === 'household') {
            $q = \App\Models\Household::query()->with(['barangay', 'cluster', 'sanitationTypes', 'families.members'])
                ->whereIn('id', $ids)
                ->when($f['from'], fn($w) => $w->whereDate('created_at', '>=', $f['from']))
                ->when($f['to'], fn($w) => $w->whereDate('created_at', '<=', $f['to']))
                ->when($f['barangayIds'], fn($w) => $w->whereIn('barangay_id', $f['barangayIds']))
                ->when($f['clusterId'], fn($w) => $w->where('cluster_id', $f['clusterId']))
                ->when($f['puroks'], fn($w) => $w->whereIn('purok', $f['puroks']))
                ->when($f['search'], fn($w) => $w->where(fn($x) => $x
                    ->where('household_name', 'like', "%{$f['search']}%")
                    ->orWhere('household_no', 'like', "%{$f['search']}%")
                    ->orWhereHas('families', fn($fam) => $fam->where('family_name', 'like', "%{$f['search']}%"))
                    ->orWhereHas('members', fn($m) => $m
                        ->where('first_name', 'like', "%{$f['search']}%")
                        ->orWhere('last_name', 'like', "%{$f['search']}%"))))
                ->limit(self::CAP);
            return array_map(fn($h) => \App\Services\RecordPresenter::row('household', $h), $q->get()->all());
        }

        $model = \App\Services\RecordPresenter::modelFor($type);
        $dateCol = $type === 'family_planning' ? 'created_at' : 'date_given';
            $q = $model::with(['member.family.household.barangay', 'member.family.household.sanitationTypes', 'member.family.household.families.members'])
            ->whereIn('id', $ids)
            ->when($f['from'], fn($w) => $w->whereDate($dateCol, '>=', $f['from']))
            ->when($f['to'], fn($w) => $w->whereDate($dateCol, '<=', $f['to']))
            ->when($f['barangayIds'], fn($w) => $w->whereIn('barangay_id', $f['barangayIds']))
            ->when($f['clusterId'], fn($w) => $w->where('cluster_id', $f['clusterId']))
            ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
            ->when($f['puroks'], fn($w) => $w->whereHas('member.family.household', fn($x) => $x->whereIn('purok', $f['puroks'])))
            ->when($f['search'], fn($w) => $w->whereHas('member', fn($m) => $m
                ->where('first_name', 'like', "%{$f['search']}%")
                ->orWhere('last_name', 'like', "%{$f['search']}%")))
            ->limit(self::CAP);
        return array_map(fn($r) => \App\Services\RecordPresenter::row($type, $r), $q->get()->all());
    }

    // Women of Reproductive Age (10–49) — the widened cohort (§8); family
    // planning follows the same 10–49 window, so every WRA member is also
    // FP-eligible. Derived from officially received members, never a separate
    // database.
    private function buildWra(array $received, $user, string $slug, Request $request): array {
        $memberIds = $received['member'] ?? [];
        if (!empty($received['household'])) {
            $familyIds = \App\Models\Family::whereIn('household_id', $received['household'])->pluck('id')->toArray();
            $memberIds = array_merge($memberIds, Member::whereIn('family_id', $familyIds)->pluck('id')->toArray());
        }
        $memberIds = array_values(array_unique($memberIds));
        if (empty($memberIds)) return [];
        $f = $this->filters($user, $slug, $request);

        // The canonical WRA window (contracts/wra.yaml → x-wra-window-rule):
        // age 10–49, so birth_date <= now-10y (in on her 10th birthday) and
        // birth_date > now-50y (out on her 50th birthday). Evaluated against
        // birth_date, never a stored age, so the range stays correct as time
        // passes and members age in and out of the cohort.
        $upper = now()->subYears(10)->toDateString();
        $lower = now()->subYears(50)->toDateString();
        $q = Member::with(['family.household.barangay', 'family.household.sanitationTypes', 'family.household.families.members'])
            ->whereIn('id', $memberIds)
            ->where('sex', 'Female')
            ->whereNotNull('birth_date')
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower)
            ->when($f['from'], fn($w) => $w->whereDate('created_at', '>=', $f['from']))
            ->when($f['to'], fn($w) => $w->whereDate('created_at', '<=', $f['to']))
            ->when($f['barangayIds'], fn($w) => $w->whereHas('family.household', fn($x) => $x->whereIn('barangay_id', $f['barangayIds'])))
            ->when($f['clusterId'], fn($w) => $w->whereHas('family.household', fn($x) => $x->where('cluster_id', $f['clusterId'])))
            ->when($f['puroks'], fn($w) => $w->whereHas('family.household', fn($x) => $x->whereIn('purok', $f['puroks'])))
            ->when($f['search'], fn($w) => $w->where(fn($x) => $x
                ->where('first_name', 'like', "%{$f['search']}%")
                ->orWhere('last_name', 'like', "%{$f['search']}%")))
            ->orderBy('last_name')
            ->limit(self::CAP);

        return $q->get()->map(function ($m) {
            $row = \App\Services\RecordPresenter::row('member', $m);
            $row['record_type'] = 'wra';
            $row['age_years'] = $m->ageYears();
            return $row;
        })->all();
    }
}
