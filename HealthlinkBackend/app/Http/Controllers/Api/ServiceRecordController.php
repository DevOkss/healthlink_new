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
    public function options() {
        return response()->json(['data' => [
            'deworming_types' => ['Albendazole', 'Mebendazole'],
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
        $q = $model::with('member')->orderByDesc('id')
            ->when($request->member_id, fn($w) => $w->where('member_id', $request->member_id))
            ->when($request->household_id, fn($w) => $w->whereHas('member', fn($x) => $x->where('household_id', $request->household_id)))
            ->when($year, fn($w) => $w->where('calendar_year', $year))
            ->when($request->barangay_id, fn($w) => $w->where('barangay_id', $request->barangay_id));

        // ?round=1|2 — deworming and Vitamin A are semiannual, so the BHW
        // submits each round as its own batch. Family planning is annual and has
        // no round column, so the filter is ignored there rather than applied
        // to a table that has no such column.
        $round = $request->integer('round') ?: null;
        if ($round && in_array($round, [1, 2], true) && in_array($rtype, ['deworming', 'vitamin_a'], true)) {
            $q->where('round', $round);
        }
        // ?official=1 — only records in PHN-received submissions (Submitted tab).
        if ($request->boolean('official')) {
            $ids = \App\Services\OfficialScope::receivedMap($year)[$rtype] ?? [];
            $q->whereIn('id', $ids);
        }
        // ?submittable=1 — ready to submit: the member's household data is
        // synced AND officially received, and this record is not in-flight
        // or finalized (Ready tab).
        if ($request->boolean('submittable')) {
            $officialHh = \App\Services\OfficialScope::householdIds($year);
            $q->whereHas('member.household', fn($w) => $w->whereIn('id', $officialHh));
            $busy = \App\Models\Submission::whereIn('status', ['submitted', 'approved', 'forwarded', 'received'])
                ->when($year, fn($w) => $w->where('calendar_year', $year))
                ->with('items')->get()
                ->flatMap(fn($s) => $s->items->where('record_type', $rtype)->pluck('record_id'))
                ->unique()->values()->toArray();
            if (!empty($busy)) $q->whereNotIn('id', $busy);
        }
        return response()->json($q->paginate($request->integer('per_page', 15)));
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
        $member = Member::findOrFail($request->member_id);
        if ($type === 'deworming' && !$member->isDewormingEligible()) {
            return response()->json(['message' => 'Member not eligible for deworming (1-19 years old)'], 422);
        }
        if ($type === 'vitamin_a' && !$member->isVitaminAEligible()) {
            return response()->json(['message' => 'Member not eligible for Vitamin A (6-59 months)'], 422);
        }
        if ($type === 'family_planning' && !$member->isFamilyPlanningEligible()) {
            return response()->json(['message' => 'Member not eligible for family planning (women 15+)'], 422);
        }
        $household = $member->household()->with('family')->first();
        $barangayId = $household->family->barangay_id;
        $clusterId = $household->family->cluster_id;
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
                return response()->json(['message' => "Duplicate: this member already has a deworming dose recorded for round {$data['round']} of {$data['calendar_year']}.", 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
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
                return response()->json(['message' => "Duplicate: this member already has a Vitamin A dose recorded for round {$data['round']} of {$data['calendar_year']}.", 'code' => 'duplicate', 'existing_id' => $existing->id], 409);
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
            if ($partner->household_id !== $member->household_id) {
                return response()->json(['message' => 'Partner must be from the same household'], 422);
            }
        }
        // One record per member per year (annual record, §8) — friendly 422 instead of a raw unique-constraint 500.
        $existingFp = FamilyPlanningRecord::where('member_id', $member->id)->where('calendar_year', $data['calendar_year'])->first();
        if ($existingFp) {
            return response()->json(['message' => 'Duplicate: a family planning record already exists for this member and year.', 'code' => 'duplicate', 'existing_id' => $existingFp->id], 422);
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
        ]);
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
