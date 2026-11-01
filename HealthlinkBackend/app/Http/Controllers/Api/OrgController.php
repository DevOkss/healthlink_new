<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\Cluster;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OrgController extends Controller {
    // Stable reference data is cached (§21); flushed on every org write below.
    public function clusters() {
        // users = accounts assigned through the cluster pivot (RHM / RHM Head).
        // Without it the page could assign people but never show who was there.
        $data = Cache::remember('org:clusters', 3600, fn() => Cluster::with(['barangays', 'head', 'users.role'])->get());
        return response()->json(['data' => $data]);
    }
    public function storeCluster(Request $request) {
        $data = $request->validate(['name' => 'required|string', 'code' => 'nullable|string|unique:clusters,code']);
        $cluster = Cluster::create($data);
        Cache::forget('org:clusters');
        return response()->json(['data' => $cluster], 201);
    }
    public function updateCluster(Request $request, Cluster $cluster) {
        $data = $request->validate([
            'name' => 'sometimes|string',
            'code' => 'sometimes|nullable|string|unique:clusters,code,' . $cluster->id,
        ]);
        $cluster->fill($data);
        $cluster->save();
        Cache::forget('org:clusters');
        return response()->json(['data' => $cluster->load(['barangays', 'head'])]);
    }
    // Set a cluster's barangay membership exactly (checkbox UX).
    // IDs in the list join this cluster; current members omitted are unassigned.
    // Moving a barangay out of another cluster is a transfer — the UI confirms first.
    public function setClusterBarangays(Request $request, Cluster $cluster) {
        $data = $request->validate([
            'barangay_ids' => 'present|array',
            'barangay_ids.*' => 'exists:barangays,id',
        ]);
        $ids = array_values(array_unique($data['barangay_ids']));
        \Illuminate\Support\Facades\DB::transaction(function () use ($cluster, $ids) {
            Barangay::where('cluster_id', $cluster->id)->whereNotIn('id', $ids)->update(['cluster_id' => null]);
            Barangay::whereIn('id', $ids)->update(['cluster_id' => $cluster->id]);
        });
        Cache::flush();
        return response()->json(['data' => $cluster->fresh()->load(['barangays', 'head'])]);
    }
    public function barangays(Request $request) {
        $key = 'org:barangays' . ($request->cluster_id ? ":c{$request->cluster_id}" : ':all');
        $clusterId = $request->cluster_id;
        $data = Cache::remember($key, 3600, fn() => Barangay::with('cluster')
            ->when($clusterId, fn($w) => $w->where('cluster_id', $clusterId))
            ->orderBy('name')->get());
        return response()->json(['data' => $data]);
    }
    public function storeBarangay(Request $request) {
        $data = $request->validate(['name' => 'required|string', 'code' => 'nullable|string|unique:barangays,code', 'cluster_id' => 'nullable|exists:clusters,id']);
        $barangay = Barangay::create($data);
        Cache::flush();
        return response()->json(['data' => $barangay], 201);
    }
    // Assign a barangay to a cluster (admin)
    public function updateBarangay(Request $request, Barangay $barangay) {
        $data = $request->validate(['name' => 'sometimes|string', 'code' => 'sometimes|nullable|string|unique:barangays,code,' . $barangay->id, 'cluster_id' => 'sometimes|nullable|exists:clusters,id']);
        $barangay->fill($data);
        $barangay->save();
        Cache::flush();
        return response()->json(['data' => $barangay->load('cluster')]);
    }
    // Guarded hard delete (admin). Every FK to barangays cascades, so a bare
    // delete would take the barangay's families, households, members, service
    // records and submissions with it. Refuse while any dependent row exists;
    // only a barangay holding no health record is deleted.
    public function destroyBarangay(Request $request, Barangay $barangay) {
        $dependents = [
            'households' => $barangay->households()->count(),
            'submissions' => Submission::where('barangay_id', $barangay->id)->count(),
            'assignments' => $barangay->users()->count(),
        ];
        if (array_sum($dependents) > 0) {
            return response()->json([
                'message' => 'Cannot delete this barangay: it still holds health records. Remove or reassign them first.',
                'code' => 'has_dependents',
                'dependents' => $dependents,
            ], 409);
        }
        $barangay->delete();
        Cache::flush();
        return response()->noContent();
    }
    // Static lists (roles, sanitation types) for forms — cached (§21)
    public function reference() {
        $data = Cache::remember('org:reference', 3600, fn() => [
            'roles' => \App\Models\Role::all(),
            'sanitation_types' => \App\Models\EnvironmentalSanitationType::all(),
            'water_source_types' => \App\Models\WaterSourceType::orderBy('code')->get(),
        ]);
        return response()->json(['data' => $data]);
    }
    // Assign an RHM / RHM Head to a cluster (admin). Pass cluster_id = null to
    // detach an RHM Head entirely.
    // An RHM Head leads exactly one cluster and a cluster has exactly one RHM
    // Head — one to one. So this MOVES an RHM Head rather than adding a second
    // membership, and refuses to displace an incumbent: silently swapping a
    // cluster's leader is not something an assignment should do on its own.
    // Plain RHMs may cover several clusters, and a cluster may hold many.
    public function assignUserCluster(Request $request) {
        $data = $request->validate([
            'user_id' => 'required|exists:users,id',
            'cluster_id' => 'nullable|exists:clusters,id',
        ]);
        $user = User::with('role', 'clusters')->findOrFail($data['user_id']);
        if (!in_array($user->role?->slug, ['rhm', 'rhm-head'], true)) {
            return response()->json(['message' => 'Only RHM or RHM Head accounts can be assigned to clusters.'], 422);
        }
        $previous = $user->clusters->pluck('id')->all();

        if ($user->role->slug === 'rhm-head') {
            if (empty($data['cluster_id'])) {
                $user->clusters()->detach();
                $this->clearHeadEverywhere($user->id);
                Cache::forget('org:clusters');
                return response()->json(['data' => $user->fresh()->load('clusters'), 'moved_from' => $previous]);
            }
            if ($denied = $this->deniedByIncumbentHead($user, (int) $data['cluster_id'])) return $denied;

            $user->clusters()->sync([$data['cluster_id']]);
            $this->clearHeadElsewhere($user->id, $data['cluster_id']);
            // An RHM Head belongs to one cluster, so assigning them there also
            // makes them that cluster's head. Without this the cluster page
            // showed their name under "Assigned staff" while its Head badge
            // still read Unassigned, because head_user_id was left unset.
            $cluster = Cluster::findOrFail($data['cluster_id']);
            $cluster->head_user_id = $user->id;
            $cluster->save();
        } else {
            if (empty($data['cluster_id'])) {
                $user->clusters()->detach();
                Cache::forget('org:clusters');
                return response()->json(['data' => $user->fresh()->load('clusters'), 'moved_from' => $previous]);
            }
            $user->clusters()->syncWithoutDetaching([$data['cluster_id']]);
        }
        Cache::forget('org:clusters');

        return response()->json([
            'data' => $user->fresh()->load('clusters'),
            'moved_from' => array_values(array_diff($previous, [$data['cluster_id']])),
        ]);
    }

    // A cluster already led by a different RHM Head blocks the assignment.
    private function deniedByIncumbentHead(User $user, int $clusterId) {
        $incumbent = Cluster::findOrFail($clusterId)->users()
            ->where('users.id', '!=', $user->id)
            ->whereHas('role', fn($w) => $w->where('slug', 'rhm-head'))
            ->first();
        if (!$incumbent) return null;
        return response()->json([
            'message' => "This cluster already has RHM Head {$incumbent->name}. One RHM Head per cluster — remove them first.",
            'incumbent_id' => $incumbent->id,
        ], 422);
    }
    // Designate an RHM Head as cluster head (admin). They lead one cluster only,
    // so any previous headship is released rather than left dangling.
    public function assignClusterHead(Request $request) {
        $data = $request->validate(['cluster_id' => 'required|exists:clusters,id', 'user_id' => 'required|exists:users,id']);
        $user = User::with('role')->findOrFail($data['user_id']);
        if ($user->role?->slug !== 'rhm-head') {
            return response()->json(['message' => 'Cluster head must be an RHM Head account.'], 422);
        }
        $cluster = Cluster::findOrFail($data['cluster_id']);
        if ($denied = $this->deniedByIncumbentHead($user, (int) $cluster->id)) return $denied;
        $cluster->head_user_id = $user->id;
        $cluster->save();
        $user->clusters()->sync([$cluster->id]);
        $this->clearHeadElsewhere($user->id, $cluster->id);
        Cache::forget('org:clusters');
        return response()->json(['data' => $cluster->fresh()->load(['head', 'barangays', 'users.role'])]);
    }

    // Drop this user's headship of any cluster other than $keep.
    private function clearHeadElsewhere(int $userId, int $keep): void {
        Cluster::where('head_user_id', $userId)->where('id', '!=', $keep)->update(['head_user_id' => null]);
    }

    private function clearHeadEverywhere(int $userId): void {
        Cluster::where('head_user_id', $userId)->update(['head_user_id' => null]);
    }
}
