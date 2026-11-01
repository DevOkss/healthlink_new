<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Models\SubmissionAction;
use App\Models\SubmissionItem;
use Illuminate\Http\Request;

class SubmissionController extends Controller {
    // Lifecycle: BHW creates -> submits to BHW Head -> Head reviews (return/forward to RHM) -> RHM validates (return/forward to PHN) -> PHN receives. Only received = official.
    public function index(Request $request) {
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;
            $q = Submission::with(['items', 'submitter', 'actions'])->orderByDesc('id')
            // ?status= may be a comma-separated list, e.g. "returned,rejected",
            // so a client can look up every submission it could still act on.
            ->when($request->status, fn($w) => $w->whereIn('status', array_filter(array_map('trim', explode(',', (string) $request->status)))))
            ->when($request->barangay_ids || $request->barangay_id, fn($w) => $w->whereIn('barangay_id',
                \App\Services\ScopeService::intList($request->barangay_ids ?? $request->barangay_id)))
            ->when($request->calendar_year, fn($w) => $w->where('calendar_year', $request->calendar_year))
            // ?stage= filters where the batch sits in the routing chain, which
            // is what a reviewer cares about. Comma list, as with ?status=.
            ->when($request->stage, fn($w) => $w->whereIn('current_stage', array_filter(array_map('trim', explode(',', (string) $request->stage)))));
        // Filter by what the submission actually carries, not just its declared
        // type: a household batch that includes members is stored as 'mixed',
        // so matching submission_type alone would hide most household work.
        if (in_array($request->submission_type, ['household', 'member', 'deworming', 'vitamin_a', 'family_planning'], true)) {
            $rt = $request->submission_type;
            $q->where(fn($w) => $w->where('submission_type', $rt)
                ->orWhereHas('items', fn($i) => $i->where('record_type', $rt)));
        }
        // Superseded batches were replaced by a later submission covering the
        // same records. Hidden for everyone but admin, who keeps visibility
        // for auditing.
        if ($slug !== 'admin') $q->whereNull('superseded_at');
        // Completed (PHN-received) batches leave the workflow queue for every
        // role; their records live on the field-record pages instead.
        $q->where('current_stage', '!=', 'Completed');

        // §9 routing is strictly BHW -> BHW Head -> RHM -> PHN. A submission is
        // only listed at the desks it has actually reached, so an RHM or PHN
        // never sees a batch the BHW Head has not reviewed yet.
        // $stages = null means "no stage restriction" (BHW owner, BHW Head, admin).
        $stages = match ($slug) {
            'rhm', 'rhm-head' => ['RHM', 'PHN'],
            // The PHN's queue is work awaiting receipt. Once received, the
            // records become official and live in /records instead, so the
            // submission itself leaves this list.
            'phn' => ['PHN'],
            default => null,
        };
        if ($stages !== null) $q->whereIn('current_stage', $stages);

        if (in_array($slug, ['bhw-head', 'rhm', 'rhm-head', 'phn'], true)) {
            // A draft is the BHW's private working state, and a rejection is
            // terminal — the batch went back to the BHW, so it clears every
            // reviewing desk. Admin keeps visibility of both for auditing.
            $q->whereNotIn('status', ['draft', 'rejected']);
        }
        if ($slug === 'bhw-head') {
            // Forwarding hands a batch on; it does not remove it from the BHW
            // Head's page. They keep sight of everything they manage until the
            // PHN makes it official. A returned batch belongs to the BHW again,
            // so it leaves the Head's queue until it is resubmitted.
            $q->whereNotIn('status', ['received', 'returned']);
        }
        // §13: BHWs see own submissions; heads see own barangays; RHMs see own cluster.
        // PHNs and admins see all barangays.
        if ($slug === 'bhw') {
            $q->where('submitted_by', $user->id);
        } elseif ($slug === 'bhw-head') {
            $ids = \App\Services\ScopeService::userBarangayIds($user);
            // A6 (ledger 5): an unassigned head has an empty scope and gets a
            // clean empty page - never city-wide.
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereIn('barangay_id', $ids);
        } elseif (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $ids = \App\Services\ScopeService::userClusterIds($user);
            if (empty($ids)) $q->whereRaw('1 = 0');
            else $q->whereIn('cluster_id', $ids);
        }
        $paged = $q->paginate($request->integer('per_page', 15));
        $this->attachSummaries($paged->getCollection());
        return response()->json($paged);
    }

    // A queue row has to answer "which family, which household, how many
    // people" without the reviewer opening every batch. Items only store
    // (record_type, record_id), so the names are resolved here — batched across
    // the page rather than per row.
    private function attachSummaries($submissions): void {
        if ($submissions->isEmpty()) return;
        $hhIds = $submissions
            ->flatMap(fn($s) => $s->items->where('record_type', 'household')->pluck('record_id'))
            ->unique()->filter()->values();
        $households = $hhIds->isEmpty()
            ? collect()
            : \App\Models\Household::with(['barangay', 'families'])->whereIn('id', $hhIds->all())->get()->keyBy('id');
        $fpIds = $submissions
            ->flatMap(fn($s) => $s->items->where('record_type', 'family_planning')->pluck('record_id'))
            ->unique()->filter()->values();
        $fpRecords = $fpIds->isEmpty()
            ? collect()
            : \App\Models\FamilyPlanningRecord::with('member')->whereIn('id', $fpIds->all())->get()->keyBy('id');
        // FP rows for the queue's Family Planning tab: the reviewer sees the
        // member, status, pregnancy, method and year without opening the batch.
        $fpSummary = function ($s) use ($fpRecords) {
            return $s->items->where('record_type', 'family_planning')->map(function ($it) use ($fpRecords) {
                $r = $fpRecords->get($it->record_id);
                if (!$r) return null;
                $m = $r->member;
                return [
                    'id' => $r->id,
                    'member' => $m ? trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')) : null,
                    'status' => $r->status,
                    'is_pregnant' => (bool) $r->is_pregnant,
                    'method_used' => $r->method_used,
                    'calendar_year' => $r->calendar_year,
                ];
            })->filter()->values();
        };
        $snapshots = \App\Services\SubmissionSnapshotService::latestRowsBySubmission($submissions->pluck('id')->all());

        foreach ($submissions as $s) {
            $snapshotRows = $s->status === 'received' ? null : ($snapshots[$s->id] ?? null);
            if ($snapshotRows !== null) {
                $snapshotHouseholds = collect($snapshotRows)->where('record_type', 'household');
                $s->setAttribute('summary', [
                    'members' => collect($snapshotRows)->where('record_type', 'member')->count(),
                    'household_count' => $snapshotHouseholds->count(),
                    'household_numbers' => $snapshotHouseholds->pluck('household_no')->filter()->unique()->values(),
                    'household_names' => $snapshotHouseholds->pluck('household_name')->filter()->unique()->values(),
                    'barangay_names' => $snapshotHouseholds->pluck('barangay')->filter()->unique()->values(),
                    'family_planning' => $fpSummary($s),
                ]);
                continue;
            }
            $rows = $households->whereIn('id', $s->items->where('record_type', 'household')->pluck('record_id')->all());
            $s->setAttribute('summary', [
                // Household batches carry every member, so the member items are
                // the household's headcount. Service-only batches fall back to
                // the distinct members they were given to.
                'members' => $s->items->where('record_type', 'member')->count(),
                'household_count' => $rows->count(),
                'household_numbers' => $rows->pluck('household_no')->filter()->unique()->values(),
                'household_names' => $rows->pluck('household_name')->filter()->unique()->values(),
                'barangay_names' => $rows->pluck('barangay.name')->filter()->unique()->values(),
                'family_planning' => $fpSummary($s),
            ]);
        }
    }
    public function store(Request $request) {
        $data = $request->validate([
            'barangay_id' => 'required|exists:barangays,id',
            'calendar_year' => 'required|integer',
            'submission_type' => 'nullable|string',
            'items' => 'required|array|min:1',
            // Field submissions carry household data (with its members) and
            // family planning. Deworming and Vitamin A are derived from the
            // received household, never submitted as their own batches.
            'items.*.record_type' => 'required|in:household,member,family_planning',
            'items.*.record_id' => 'required|integer',
        ]);
        // Origination is BHW-only (plan T2, ruling A1): the collector's own
        // household and service flows are the only legitimate entry point, so
        // every other role - bhw-head, rhm, rhm-head, phn and admin alike,
        // with no carve-out - is refused. Fail-closed: the check sits after
        // validation (which writes nothing) and before every write, so a
        // refused caller leaves no Submission, no SubmissionItem, no
        // SubmissionAction and no supersede pass behind. The refusal shape
        // follows the house role-refusal precedent (UserController::store).
        if ($request->user()->load('role')->role?->slug !== 'bhw') {
            return response()->json(['message' => 'Only BHW members may create submissions.'], 403);
        }
        // Unit-scope guard on the batch (plan T2, rulings A1/A2/A3). A batch may
        // only reference records the caller can actually access: the declared
        // address must pass ScopeService::canAccessBarangay() (barangay-level,
        // no purok - the address names the desk, not the data) and EVERY
        // record_id of every submitted item must pass
        // ScopeService::canAccessRecord() (each id resolved to its family and
        // judged WITH purok, exactly like the write paths).
        //
        // The refusal shape is the house store-guard precedent - 403 with
        // {"message": "Forbidden for this barangay/purok"} (FamilyController,
        // HouseholdController, MemberController, ServiceRecordController) - and
        // it is ONE refusal for the whole batch, with no per-item detail: a
        // refused actor learns nothing about which record tripped the gate
        // (the A5-R1 concealment rationale, ServiceRecordController.php:164-170).
        // Fail-closed: a missing record is refused exactly like a foreign one,
        // so the operation carries no existence oracle. The gate sits before
        // the received-gate and before every write, so a refused batch leaves
        // no Submission, no SubmissionItem, no SubmissionAction and no
        // supersede pass behind - and scope is judged before officialness, so
        // a refused actor cannot read a record's official state off a 422.
        if (($refusal = $this->scopeRefusal($request->user(), $data)) !== null) {
            return response()->json(['message' => $refusal], 403);
        }
        $barangay = \App\Models\Barangay::find($data['barangay_id']);
        // Family planning may only be submitted once its household's collected
        // data is synced and officially received by the PHN. D/V never travels
        // through the submission chain.
        $svcModels = ['family_planning' => \App\Models\FamilyPlanningRecord::class];
        $svcItems = array_values(array_filter($data['items'], fn($it) => isset($svcModels[$it['record_type']])));
        if (!empty($svcItems)) {
            $officialHh = \App\Services\OfficialScope::householdIds((int) $data['calendar_year']);
            foreach ($svcItems as $it) {
                $rec = $svcModels[$it['record_type']]::with('member.family.household')->find($it['record_id']);
                $hh = $rec?->member?->family?->household;
                if (!$hh || !in_array($hh->id, $officialHh, true)) {
                    return response()->json(['message' => "Record {$it['record_type']} #{$it['record_id']} cannot be submitted: its household data is not officially received yet."], 422);
                }
            }
        }
        $sub = Submission::create([
            'submitted_by' => $request->user()->id, 'barangay_id' => $data['barangay_id'],
            'cluster_id' => $barangay->cluster_id, 'calendar_year' => $data['calendar_year'],
            'submission_type' => $data['submission_type'] ?? 'household',
            'status' => 'draft', 'current_stage' => 'BHW Head',
        ]);
        foreach ($data['items'] as $it) SubmissionItem::create(['submission_id' => $sub->id, 'record_type' => $it['record_type'], 'record_id' => $it['record_id']]);
        SubmissionAction::create(['submission_id' => $sub->id, 'user_id' => $request->user()->id, 'action' => 'create', 'from_status' => null, 'to_status' => 'draft']);
        $this->supersedeOlder($sub, $request->user()->id);
        return response()->json(['data' => $sub->load('items')], 201);
    }

    // The unit-scope guard's decision (plan T2): null when the batch may
    // proceed, the refusal message when it may not. Two checks, both reusing
    // the primitives the write paths already use - no new mechanism.
    private function scopeRefusal(\App\Models\User $user, array $data): ?string {
        // The address names the desk, not the data: barangay-level, no purok.
        if (!\App\Services\ScopeService::canAccessBarangay($user, (int) $data['barangay_id'])) {
            return 'Forbidden for this barangay/purok';
        }
        // Every referenced record, resolved to its family
        // and judged with purok. canAccessRecord() answers false for a missing
        // record too, so a nonexistent id is refused exactly like a foreign one
        // - no existence oracle, and no dangling submission item.
        foreach ($data['items'] as $item) {
            if (!\App\Services\ScopeService::canAccessRecord($user, $item['record_type'], (int) $item['record_id'])) {
                return 'Forbidden for this barangay/purok';
            }
        }
        return null;
    }

    // Building a batch again after a rejection used to leave the old row alive,
    // so the same household showed up twice in the BHW's queue — once
    // rejected, once submitted. Any open (returned/rejected) submission from
    // the same BHW that covered any of these records is marked superseded and
    // drops out of every queue. Marked, not deleted, so the audit trail stays.
    private function supersedeOlder(Submission $new, int $userId): int {
        $keys = $new->items->map(fn($i) => $i->record_type . ':' . $i->record_id)->flip();
        $stale = Submission::where('submitted_by', $userId)
            ->whereIn('status', ['returned', 'rejected'])
            ->whereNull('superseded_at')
            ->where('id', '<', $new->id)
            ->with('items')->get()
            ->filter(fn($s) => $s->items->contains(fn($i) => $keys->has($i->record_type . ':' . $i->record_id)));
        foreach ($stale as $s) {
            $s->update(['superseded_at' => now(), 'superseded_by_id' => $new->id]);
        }
        return $stale->count();
    }
    public function show(Request $request, Submission $submission) {
        $user = $request->user()->load('role');
        $slug = $user->role->slug;
        // A6 (ledger 10): the detail read is role-scoped like the queue list -
        // bhw sees own batches, heads/RHMs their unit, admin/phn everything.
        // Runs before any load or hydration so a refused caller learns nothing.
        $allowed = match ($slug) {
            'admin', 'phn' => true,
            'bhw' => $submission->submitted_by === $user->id,
            'bhw-head' => in_array($submission->barangay_id, \App\Services\ScopeService::userBarangayIds($user), true),
            'rhm', 'rhm-head' => in_array($submission->cluster_id, \App\Services\ScopeService::userClusterIds($user), true),
            default => false,
        };
        if (!$allowed) return response()->json(['message' => 'You cannot access submissions outside your scope.'], 403);
        $submission->load(['items', 'actions.user', 'submitter']);
        // Reviewers need the actual record values, not just "type #id", so the
        // stored pairs are expanded into the same shape the All Records feed uses.
        //
        // The official gate: a Deworming or Vitamin A row is withheld until the
        // PHN has received it — omitted from the array, not 404'd, because the
        // submission itself is legitimately visible to its owner and its
        // reviewers. `items` stays unfiltered (it stores only type#id pairs and
        // carries no clinical detail). household / member / family_planning
        // hydrate exactly as before — family planning is still BHW-collected
        // working data and must not be hidden from its creator.
        $official = \App\Services\OfficialServiceRecords::receivedByType((int) $submission->calendar_year);
        $snapshotRows = $submission->status === 'received'
            ? null
            : \App\Services\SubmissionSnapshotService::latestRows($submission);
        $records = array_values(array_filter(
            $snapshotRows ?? \App\Services\RecordPresenter::hydrateItems($submission->items),
            fn($row) => !\App\Services\OfficialServiceRecords::isClosedType($row['record_type'])
                || in_array((int) $row['record_id'], $official[$row['record_type']], true)
        ));
        return response()->json(['data' => [
            'id' => $submission->id,
            'submission_type' => $submission->submission_type,
            'status' => $submission->status,
            'current_stage' => $submission->current_stage,
            'calendar_year' => $submission->calendar_year,
            'barangay_id' => $submission->barangay_id,
            'cluster_id' => $submission->cluster_id,
            'submitted_at' => $submission->submitted_at,
            'approved_at' => $submission->approved_at,
            'received_at' => $submission->received_at,
            'created_at' => $submission->created_at,
            'submitter' => $submission->submitter,
            'items' => $submission->items,
            'records' => $records,
            'actions' => $submission->actions,
        ]]);
    }
    public function destroy(Request $request, Submission $submission) {
        $user = $request->user()->load('role');
        if ($user->role?->slug !== 'bhw' || $submission->submitted_by !== $user->id) {
            return response()->json(['message' => 'Only the BHW who owns this submission can delete it.'], 403);
        }

        $cancellable = in_array($submission->status, ['draft', 'returned', 'rejected'], true)
            || ($submission->status === 'submitted' && $submission->current_stage === 'BHW Head');
        if (!$cancellable) {
            return response()->json(['message' => 'This submission can no longer be deleted.'], 422);
        }

        \App\Models\Notification::where('submission_id', $submission->id)->delete();
        $submission->delete();
        return response()->json(['message' => 'Submission deleted.']);
    }

    public function transition(Request $request, Submission $submission) {
        $data = $request->validate(['action' => 'required|in:submit,return,approve,forward,receive,reject', 'remarks' => 'nullable|string']);
        $user = $request->user()->load('role');
        $from = $submission->status;
        $to = $from;
        $stage = $submission->current_stage;
        $role = $user->role->slug;

        // §9: each role may only act on batches that reached its own desk.
        // A BHW Head is the first reviewer (acts on 'submitted'), so RHM and
        // PHN are restricted to batches already forwarded to them — this is
        // what stops a PHN receiving work no supervisor ever validated.
        $atRhm = in_array($from, ['forwarded'], true)
            && in_array($stage, ['RHM'], true);
        $allowed = match ($data['action']) {
            // 'returned' and 'rejected' are both re-enterable: the BHW corrects
            // the records and resubmits (§3) rather than the batch dead-ending.
            // Only the collector originates or resubmits: the BHW owns the
            // batch from the collection flow through to submission. Reviewing
            // desks cannot push a batch into the chain on its behalf.
            'submit' => in_array($from, ['draft', 'returned', 'rejected'], true) && $role === 'bhw',
            // BHW Head may forward straight from 'submitted' — that IS their review.
            // There is deliberately no 'approve' step: it only parked a batch at
            // the same 'BHW Head' stage that 'forward' leaves from, so it added a
            // status without adding a decision.
            'forward' => ($from === 'submitted' && in_array($role, ['bhw-head', 'admin'], true))
                || ($from === 'approved' && in_array($role, ['bhw-head', 'admin'], true))
                || ($atRhm && in_array($role, ['rhm', 'rhm-head', 'admin'], true)),
            // Return is a correction: the batch goes back to the BHW, who fixes
            // it and resubmits. BHW Head is the first gate; an RHM validating a
            // batch the BHW Head already passed may bounce it too.
            'return' => ($from === 'submitted' && in_array($role, ['bhw-head', 'admin'], true))
                || ($atRhm && in_array($role, ['rhm', 'rhm-head', 'admin'], true)),
            // PHN receives only what reached the PHN stage.
            'receive' => $from === 'forwarded' && in_array($stage, ['PHN'], true)
                && in_array($role, ['phn', 'admin'], true),
            // Reject is no longer offered at any desk. It stays reachable here
            // only so an older 'rejected' row keeps a coherent status.
            'reject' => $from === 'submitted' && in_array($role, ['bhw-head', 'admin'], true),
            default => false,
        };
        if (!$allowed) return response()->json(['message' => "Action {$data['action']} not allowed for role $role from status $from at stage $stage"], 403);

        $to = match ($data['action']) {
            'submit' => 'submitted', 'return' => 'returned', 'approve' => 'approved',
            'forward' => 'forwarded', 'receive' => 'received', 'reject' => 'rejected',
        };
        $stage = match ($data['action']) {
            'submit', 'approve' => 'BHW Head',
            'forward' => $role === 'bhw-head' ? 'RHM' : 'PHN',
            // A rejection is its own outcome, not a completion.
            'reject' => 'Rejected',
            'receive' => 'Completed',
            'return' => 'BHW Head',
        };
        // Next-desk guard (plan T3): a batch may only travel to a desk that is
        // actually staffed. Refused here - after the destination stage is
        // computed, before it is applied - so a blocked hand-off writes
        // nothing at all.
        if (($refusal = $this->nextDeskRefusal($submission, $data['action'], $stage)) !== null) {
            return response()->json(['message' => $refusal], 422);
        }
        if ($data['action'] === 'submit'
            || ($data['action'] === 'return' && !\App\Services\SubmissionSnapshotService::has($submission))) {
            \App\Services\SubmissionSnapshotService::capture($submission);
        }
        $submission->update(['status' => $to, 'current_stage' => $stage,
            'submitted_at' => $data['action'] === 'submit' ? now() : $submission->submitted_at,
            'approved_at' => $data['action'] === 'approve' ? now() : $submission->approved_at,
            'received_at' => $data['action'] === 'receive' ? now() : $submission->received_at,
        ]);
        SubmissionAction::create(['submission_id' => $submission->id, 'user_id' => $user->id, 'action' => $data['action'], 'remarks' => $data['remarks'] ?? null, 'from_status' => $from, 'to_status' => $to]);
        \App\Services\NotificationService::broadcast($submission->fresh(), $data['action'], $user, $data['remarks'] ?? null);
        return response()->json(['data' => $submission->fresh()->load(['items', 'actions'])]);
    }

    // Next-desk guard (plan T3; rulings A2/A3/A4). A hand-off puts the batch
    // on another desk, and a desk nobody covers is a queue nobody can see -
    // the batch would strand there instead of travelling on. So the
    // destination desk has to be staffed before the batch is allowed to move.
    //
    // "Staffed" is covering-user semantics, the same ones the queue itself
    // scopes a desk with (ScopeService::userBarangayIds / userClusterIds):
    // an active bhw-head whose barangay assignments include the batch's
    // barangay, an active rhm whose clusters (direct or barangay-derived)
    // include the batch's cluster, or any active phn. A role that merely
    // exists is not a staffed desk - that would pass a role-level check and
    // still strand the batch (ruling A3), so the coverage is derived through
    // ScopeService rather than a hand-rolled join that could drift from
    // userClusterIds()'s barangay-derived clusters.
    //
    // Fail-closed: a missing, inactive or uncovered receiver refuses, and so
    // does an undeterminable coverage. The refusal is a 422 - the caller is
    // allowed to act, the world-state is what refuses - and it is raised
    // before any write, so a blocked hand-off leaves no status change, no
    // SubmissionAction and no broadcast behind (ruling A4).
    private function nextDeskRefusal(Submission $submission, string $action, string $destination): ?string {
        // Only the two hand-offs that move the batch to the next desk are
        // guarded; return (backward) and receive (terminal) carry no next desk.
        if (!in_array($action, ['submit', 'forward'], true)) return null;

        // The destination stage names the desk that has to be staffed.
        $desk = match ($destination) {
            'BHW Head' => ['role' => 'bhw-head', 'scope' => 'barangay',
                'missing' => 'no active BHW Head covers this barangay yet. Ask the admin to create the BHW Head account first.'],
            'RHM' => ['role' => 'rhm', 'scope' => 'cluster',
                'missing' => 'no active RHM covers this cluster yet. Ask the admin to create the RHM account first.'],
            'PHN' => ['role' => 'phn', 'scope' => 'any',
                'missing' => 'no active PHN account exists yet. Ask the admin to create the PHN account first.'],
            default => null,
        };
        // A destination that is not a known desk cannot be staffed-checked, so
        // it is refused rather than waved through (fail-closed).
        if ($desk === null) return "Cannot {$action}: the destination desk is unknown, so the batch cannot be handed off.";

        // The receiver has to be an active user of the receiving role whose
        // scope covers the batch's own address.
        $staffed = \App\Models\User::query()
            ->where('is_active', true)
            ->whereHas('role', fn($q) => $q->where('slug', $desk['role']))
            ->get()
            ->contains(function ($receiver) use ($submission, $desk) {
                return match ($desk['scope']) {
                    'barangay' => $submission->barangay_id !== null
                        && in_array((int) $submission->barangay_id, \App\Services\ScopeService::userBarangayIds($receiver), true),
                    'cluster' => $submission->cluster_id !== null
                        && in_array((int) $submission->cluster_id, \App\Services\ScopeService::userClusterIds($receiver), true),
                    // The PHN desk is unrestricted: any active PHN can receive.
                    default => true,
                };
            });
        if ($staffed) return null;

        return "Cannot {$action}: {$desk['missing']}";
    }
}
