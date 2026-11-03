<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\DewormingRecord;
use App\Models\FamilyPlanningRecord;
use App\Models\Member;
use App\Models\VitaminARecord;
use App\Services\ScopeService;
use Illuminate\Http\Request;

class ServiceRecordController extends Controller {
    // Deworming and Vitamin A are no longer collected in the field. They are
    // entered by the PHN and are readable only once the PHN has received them,
    // so they are read-only views over PHN-supplied data. This one pair drives
    // both the read gate and the closed collection channel; keeping them in a
    // single constant is what stops the two decisions drifting apart. It is
    // sourced from OfficialServiceRecords so the pair cannot fork between the
    // list gate, the closed channel and the by-id reads.
    private const PHN_ONLY = \App\Services\OfficialServiceRecords::TYPES;

    public function options() {
        // deworming_types is gone: the Deworming and Vitamin A collection
        // channel is closed, so the drug list no longer drives any form.
        return response()->json(['data' => [
            'family_planning_methods' => ['Pills', 'Condom', 'IUD', 'Injectable', 'Implant', 'LAM', 'BTL', 'Vasectomy', 'NFP'],
        ]]);
    }
    public function index(Request $request) {
        // ?type=deworming|vitamin_a|family_planning
        $type = $request->get('type', 'deworming');
        $map = ['deworming' => DewormingRecord::class, 'vitamin_a' => VitaminARecord::class, 'family_planning' => FamilyPlanningRecord::class];
        $rtype = array_key_exists($type, $map) ? $type : 'deworming';
        $model = $map[$rtype];
        $year = $request->calendar_year ? (int) $request->calendar_year : null;
        // §13: BHWs see their assigned barangays, RHMs their clusters. The
        // filter below can only narrow this, never widen it.
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
        $scopeBarangayIds = ScopeService::userBarangayIds($user);
        $scopeClusterIds = ScopeService::userClusterIds($user);
        $q = $model::with(['member.family.household.barangay'])->orderByDesc('id')
            ->when($request->member_id, fn($w) => $w->where('member_id', $request->member_id))
            ->when($request->family_id, fn($w) => $w->whereHas('member', fn($x) => $x->where('family_id', $request->family_id)))
            ->when($request->household_id, fn($w) => $w->whereHas('member.family', fn($x) => $x->where('household_id', $request->household_id)))
            ->when($year, fn($w) => $w->where('calendar_year', $year))
            ->when($request->barangay_ids || $request->barangay_id, fn($w) => $w->whereIn('barangay_id',
                ScopeService::intList($request->barangay_ids ?? $request->barangay_id)))
            // Family planning is either a User or a Non-user survey. The
            // filter is ignored for the other service types, whose rows carry
            // no such column, rather than emptying their lists.
            ->when($rtype === 'family_planning' && in_array($request->status, ['User', 'Non-user'], true),
                fn($w) => $w->where('status', $request->status))
            // Name search across the member's first/last name, grouped so an
            // OR never escapes the scope gates below.
            ->when($request->search, fn($w) => $w->whereHas('member', fn($x) => $x->where(fn($y) => $y
                ->where('first_name', 'like', "%{$request->search}%")
                ->orWhere('last_name', 'like', "%{$request->search}%"))))
            ->when(in_array($slug, ['bhw', 'bhw-head'], true),
                fn($w) => empty($scopeBarangayIds)
                    ? $w->whereRaw('1 = 0')
                    : $w->whereIn('barangay_id', $scopeBarangayIds))
            // Cluster scope is resolved through the member's household, so it
            // also covers older rows whose cluster_id was never stamped.
            ->when(in_array($slug, ['rhm', 'rhm-head'], true),
                fn($w) => empty($scopeClusterIds)
                    ? $w->whereRaw('1 = 0')
                    : $w->whereHas('member.family.household',
                        fn($x) => $x->whereIn('cluster_id', $scopeClusterIds)));

        // ?round=1|2 — deworming and Vitamin A are semiannual, so the BHW
        // submits each round as its own batch. Family planning is annual and has
        // no round column, so the filter is ignored there rather than applied
        // to a table that has no such column.
        $round = $request->integer('round') ?: null;
        if ($round && in_array($round, [1, 2], true) && in_array($rtype, self::PHN_ONLY, true)) {
            $q->where('round', $round);
        }

        // ?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD — inclusive bounds on
        // date_given, the dose date. It is the only date column on a dose row
        // and the date every surface already treats as the record's date: the
        // list displays it, the report prints it as "Date Given", and round is
        // derived from it above. Gated to deworming and Vitamin A exactly like
        // the round filter: family planning has no date_given column, so both
        // parameters are accepted and silently ignored there — the documented
        // round rule — rather than rejected or applied to a table that cannot
        // answer them.
        //
        // Unlike the round filter, a malformed date or a reversed range is a
        // 422 rather than a silent no-match: this is the official
        // received-records browser, where an empty page must mean "no doses in
        // this range", never "the dates did not parse".
        if (in_array($rtype, self::PHN_ONLY, true)) {
            $dates = $request->validate([
                'date_from' => 'nullable|date',
                'date_to' => 'nullable|date|after_or_equal:date_from',
            ]);
            $q->when($dates['date_from'] ?? null, fn($w) => $w->whereDate('date_given', '>=', $dates['date_from']))
                ->when($dates['date_to'] ?? null, fn($w) => $w->whereDate('date_given', '<=', $dates['date_to']));
        }

        // D/V age windows. The same bounds the write paths enforce at creation
        // time, applied again at read time so a later birth-date correction
        // cannot leave an ineligible member on the official list:
        // deworming 1-19 whole years, Vitamin A 6-59 whole months.
        if ($rtype === 'deworming') {
            $q->whereHas('member', fn($w) => $w->whereDate('birth_date', '<=', now()->subYears(1))
                ->whereDate('birth_date', '>', now()->subYears(20)));
        } elseif ($rtype === 'vitamin_a') {
            $q->whereHas('member', fn($w) => $w->whereDate('birth_date', '<=', now()->subMonths(6))
                ->whereDate('birth_date', '>', now()->subMonths(60)));
        }

        // The read gate. A Deworming or Vitamin A record is visible only once the
        // submission carrying it has been received by the PHN, and this is
        // unconditional: the same set for every role, with no query parameter,
        // header or field that can widen it.
        //
        // ?official=1 used to switch this on. It is now a no-op, kept only so an
        // existing caller receives 200 instead of 400. It changes nothing.
        //
        // The call must stay unconditional: an empty received list has to produce
        // an empty page, and whereIn() on an empty array compiles to `0 = 1`
        // (Illuminate\Database\Query\Grammars\Grammar::whereIn), which is false
        // for every row rather than "match everything". Skipping the call when
        // the list is empty would invert that and leak every unapproved record.
        if (in_array($rtype, self::PHN_ONLY, true)) {
            // D/V records are official once their member's household is
            // PHN-received; there is no separate service submission.
            $q->whereIn('id', \App\Services\OfficialServiceRecords::receivedByType($year)[$rtype] ?? []);
        } elseif ($rtype === 'family_planning') {
            // Family planning is collected by the BHW. Reviewing desks only see
            // the surveys the PHN has received, never the unofficial working
            // records. The BHW's Received by PHN tab asks for the same set with
            // ?official=1; its working records stay on the Ready to Submit tab
            // (?submittable=1) and on Data Collection.
            $isBhw = $request->user()->loadMissing('role')->role?->slug === 'bhw';
            if (!$isBhw || $request->boolean('official')) {
                $q->whereIn('id', \App\Services\OfficialScope::receivedMap($year)['family_planning'] ?? []);
            }
        }

        // ?submittable=1 — ready to submit: the member's household data is
        // synced AND officially received, and this record is not in-flight
        // or finalized (Ready tab).
        if ($request->boolean('submittable')) {
            if (in_array($rtype, self::PHN_ONLY, true)) {
                // Abolished for these two types. The ready-to-submit set was the
                // one place unapproved Deworming and Vitamin A surfaced, which
                // is exactly what no longer has a collection channel. Empty
                // whereIn => `0 = 1` => an empty page in the normal envelope.
                $q->whereIn('id', []);
            } else {
                // Family planning is untouched: it keeps its submittable
                // semantics exactly as before.
                $officialHh = \App\Services\OfficialScope::householdIds($year);
                $q->whereHas('member.family.household', fn($w) => $w->whereIn('id', $officialHh));
                $busy = \App\Models\Submission::whereIn('status', ['submitted', 'approved', 'forwarded', 'received'])
                    ->when($year, fn($w) => $w->where('calendar_year', $year))
                    ->with('items')->get()
                    ->flatMap(fn($s) => $s->items->where('record_type', $rtype)->pluck('record_id'))
                    ->unique()->values()->toArray();
                if (!empty($busy)) $q->whereNotIn('id', $busy);
            }
        }
        $paged = $q->paginate($request->integer('per_page', 15));
        // Family planning is collected and edited in the field until the PHN
        // receives it. The list carries that boundary so the client can lock
        // the row instead of offering an edit the server would refuse.
        if ($rtype === 'family_planning') {
            $official = array_flip(\App\Services\OfficialScope::receivedMap()['family_planning'] ?? []);
            $paged->getCollection()->transform(function ($row) use ($official) {
                $row->setAttribute('official', isset($official[$row->id]));
                $row->setAttribute('barangay', $row->member?->family?->household?->barangay?->name);
                return $row;
            });
        }
        return response()->json($paged);
    }
    // Deworming and Vitamin A run on a semiannual cadence, so a record needs to
// say which round of the year it belongs to. When the caller does not say,
// derive it from the date given: July-December is round 2.
private function resolveRound(array $data): int
{
    if (!empty($data['round'])) {
        return (int) $data['round'];
    }
    $month = (int) substr((string) $data['date_given'], 5, 2);
    return $month >= 7 ? 2 : 1;
}

public function store(Request $request) {
        $type = $request->get('type', $request->record_type ?? 'deworming');

        // R7 channel closure (phase E5B; contracts/service-records.yaml
        // createServiceRecord): manual Deworming / Vitamin A dose entry is
        // refused for EVERY actor, admin included — the channel, not one role,
        // is what the user's directive closed. Checked immediately after type
        // resolution and before member resolution, so a refused request touches
        // no member data: never the member 404, never the scope 403, never an
        // eligibility or validation 422, never a duplicate 409/422. Family
        // planning is type-scoped out of this branch and keeps its shipped
        // semantics below, byte for byte.
        if (in_array($type, self::PHN_ONLY, true)) {
            return response()->json([
                'message' => 'Deworming and Vitamin A records are no longer entered manually. This channel is closed for every role.',
                'code' => 'collection_closed',
            ], 403);
        }

        // The field collection channel is closed to BHW for these two types.
        // Checked before anything else so a BHW gets one unambiguous answer and
        // is never told whether a member was eligible — the channel is closed,
        // not advisory. Subsumed by the R7 closure above since E5B: unreachable
        // for the D/V types (every role is refused earlier) and never fired for
        // family planning; kept in place so the shipped error shape stays
        // declared for the FP path's audit trail.
        if (in_array($type, self::PHN_ONLY, true) && $request->user()->role?->slug === 'bhw') {
            return response()->json([
                'message' => 'Deworming and Vitamin A are no longer collected in the field. Your PHN enters them, and they appear here once received.',
                'code' => 'collection_closed',
            ], 403);
        }

        $member = Member::findOrFail($request->member_id);
        $household = $member->family?->household;
        $barangayId = $household?->barangay_id;
        $clusterId = $household?->cluster_id;
        // The store path is scoped like every other write: the actor must match
        // the member's family barangay (and purok, for BHW) or the request is
        // refused. Checked before the eligibility, validation and duplicate
        // blocks below so a refused actor learns nothing about the member -
        // neither age eligibility nor dose history - and gets the same 403 for
        // an eligible, a malformed or a would-be-duplicate payload alike.
        // Unassigned unit-scoped roles match no unit and fail closed.
        if (!$household || !\App\Services\ScopeService::canAccessBarangay($request->user(), $household->barangay_id, $household->purok)) {
            return response()->json(['message' => 'Forbidden for this barangay/purok'], 403);
        }
        if ($type === 'deworming' && !$member->isDewormingEligible()) {
            return response()->json(['message' => 'Family member not eligible for deworming (1-19 years old)'], 422);
        }
        if ($type === 'vitamin_a' && !$member->isVitaminAEligible()) {
            return response()->json(['message' => 'Family member not eligible for Vitamin A (6-59 months)'], 422);
        }
        if ($type === 'family_planning' && !$member->isFamilyPlanningEligible()) {
            return response()->json(['message' => 'Family member not eligible for family planning (women 10-49)'], 422);
        }
        $base = ['member_id' => $member->id, 'barangay_id' => $barangayId, 'cluster_id' => $clusterId, 'created_by' => $request->user()->id];
        if ($type === 'deworming') {
            $data = $request->validate(['member_id' => 'required|exists:members,id', 'date_given' => 'required|date', 'deworming_type' => 'required|string', 'quantity' => 'required|string', 'remarks' => 'nullable|string', 'calendar_year' => 'required|integer', 'round' => 'nullable|integer|min:1|max:2']);
            $data['round'] = $this->resolveRound($data);
            // One dose per member per calendar-year round. This is the semiannual
            // cadence, so a second dose later the same year is legitimate — a
            // repeat within the same round is not.
            $existing = DewormingRecord::where('member_id', $member->id)
                ->where('calendar_year', $data['calendar_year'])
                ->where('round', $data['round'])
                ->first();
            if ($existing) {
                return response()->json(['message' => "Duplicate: this family member already has a deworming dose recorded for round {$data['round']} of {$data['calendar_year']}.", 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
            }
            $rec = DewormingRecord::create(array_merge($base, $data));
            return response()->json(['data' => $rec], 201);
        }
        if ($type === 'vitamin_a') {
            $data = $request->validate(['member_id' => 'required|exists:members,id', 'date_given' => 'required|date', 'quantity' => 'required|string', 'remarks' => 'nullable|string', 'calendar_year' => 'required|integer', 'round' => 'nullable|integer|min:1|max:2']);
            $data['round'] = $this->resolveRound($data);
            $existing = VitaminARecord::where('member_id', $member->id)
                ->where('calendar_year', $data['calendar_year'])
                ->where('round', $data['round'])
                ->first();
            if ($existing) {
                return response()->json(['message' => "Duplicate: this family member already has a Vitamin A dose recorded for round {$data['round']} of {$data['calendar_year']}.", 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
            }
            $rec = VitaminARecord::create(array_merge($base, $data));
            return response()->json(['data' => $rec], 201);
        }
        $data = $request->validate([
            'member_id' => 'required|exists:members,id', 'calendar_year' => 'required|integer',
            'status' => 'required|in:User,Non-user', 'is_pregnant' => 'boolean',
            'method_used' => 'nullable|string', 'occupation' => 'nullable|string', 'education' => 'nullable|string',
            'number_of_children' => 'nullable|integer|min:0', 'monthly_income' => 'nullable|numeric',
            'partner_member_id' => 'nullable|exists:members,id',
        ]);
        // Partner must be same household
        if (!empty($data['partner_member_id'])) {
            $partner = Member::find($data['partner_member_id']);
            if ($partner->family_id !== $member->family_id) {
                return response()->json(['message' => 'Partner must be from the same family'], 422);
            }
        }
        // One record per member per year (annual record, §8) — friendly 422 instead of a raw unique-constraint 500.
        $existingFp = FamilyPlanningRecord::where('member_id', $member->id)->where('calendar_year', $data['calendar_year'])->first();
        if ($existingFp) {
            return response()->json(['message' => 'Duplicate: a family planning record already exists for this family member and year.', 'code' => 'duplicate', 'existing_id' => $existingFp->id], 422);
        }
        $rec = FamilyPlanningRecord::create(array_merge($base, $data));
        return response()->json(['data' => $rec], 201);
    }
    protected function resolve(Request $request, string $record): array {
        $type = $request->get('type', 'deworming');
        $model = match ($type) {
            'vitamin_a' => VitaminARecord::class,
            'family_planning' => FamilyPlanningRecord::class,
            default => DewormingRecord::class,
        };
        $rec = $model::findOrFail($record);
        $rtype = $type === 'vitamin_a' ? 'vitamin_a' : $type;
        return [$rec, $rtype];
    }
    public function show(Request $request, string $record) {
        [$rec, $rtype] = $this->resolve($request, $record);
        \App\Services\ScopeService::assertCanAccessRecord($request, $rtype, $rec->id);
        // The official gate for the two closed types: a dose the PHN has not
        // received yet must be indistinguishable from one that does not exist,
        // so it is concealed by raising the very not-found the ORM raises for
        // an absent id — same class, same message, byte-identical response.
        // A distinct 403 or message would turn this into an oracle for which
        // dose ids exist and whether each is approved. Family planning is
        // deliberately not gated here.
        if (in_array($rtype, self::PHN_ONLY, true)
            && !\App\Services\OfficialServiceRecords::isOfficial($rtype, (int) $rec->id, (int) $rec->calendar_year)) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException)
                ->setModel(get_class($rec), $record);
        }
        return response()->json(['data' => $rec->load('member')]);
    }
    public function update(Request $request, string $record) {
        [$rec, $rtype] = $this->resolve($request, $record);
        \App\Services\ScopeService::assertCanAccessRecord($request, $rtype, $rec->id);
        if (\App\Services\OfficialScope::isReceived($rtype, $rec->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $data = $request->validate([
            'date_given' => 'sometimes|date', 'deworming_type' => 'sometimes|string',
            'quantity' => 'sometimes|string', 'remarks' => 'nullable|string',
            'round' => 'sometimes|integer|min:1|max:2',
            'status' => 'sometimes|in:User,Non-user', 'is_pregnant' => 'sometimes|boolean',
            'method_used' => 'nullable|string', 'occupation' => 'nullable|string', 'education' => 'nullable|string',
            'number_of_children' => 'nullable|integer|min:0', 'monthly_income' => 'nullable|numeric',
            'partner_member_id' => 'nullable|exists:members,id',
        ]);
        // The partner must belong to the same family as the woman being
        // recorded, exactly as the create path requires.
        if (array_key_exists('partner_member_id', $data) && !empty($data['partner_member_id'])) {
            $partner = Member::find($data['partner_member_id']);
            if ($partner->family_id !== $rec->member?->family_id) {
                return response()->json(['message' => 'Partner must be from the same family'], 422);
            }
        }
        $rec->fill($data);
        $rec->save();
        return response()->json(['data' => $rec]);
    }
    public function destroy(Request $request, string $record) {
        [$rec, $rtype] = $this->resolve($request, $record);
        \App\Services\ScopeService::assertCanAccessRecord($request, $rtype, $rec->id);
        if (\App\Services\OfficialScope::isReceived($rtype, $rec->id)) {
            return response()->json(['message' => 'Conflict: record is part of a PHN-received submission and is locked.', 'code' => 'locked'], 409);
        }
        $rec->delete();
        return response()->json(['message' => 'Deleted']);
    }
}
