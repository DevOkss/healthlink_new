<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\ScopeService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller {
    // Who may create whom:
    // admin -> bhw-head, rhm-head, phn only; bhw-head -> bhw; rhm-head -> rhm (own cluster)
    public function index(Request $request) {
        $actor = $request->user()->load('role');
        $q = User::with(['role', 'barangays', 'clusters']);
        if ($request->role) $q->whereHas('role', fn($w) => $w->where('slug', $request->role));
        if ($request->search) $q->where(fn($w) => $w->where('name', 'like', "%{$request->search}%")->orWhere('username', 'like', "%{$request->search}%"));
        if ($request->filled('status')) {
            $q->where('is_active', $request->status === 'active');
        }
        // Scope non-admin listings to own unit
        if ($actor->role->slug === 'bhw-head') {
            $ids = ScopeService::userBarangayIds($actor);
            $q->whereHas('role', fn($w) => $w->where('slug', 'bhw'))
              ->whereHas('barangays', fn($w) => $w->whereIn('barangays.id', $ids));
        } elseif ($actor->role->slug === 'rhm-head') {
            $ids = ScopeService::userClusterIds($actor);
            $q->whereHas('role', fn($w) => $w->where('slug', 'rhm'))
              ->whereHas('clusters', fn($w) => $w->whereIn('clusters.id', $ids));
        }
        return response()->json($q->orderByDesc('id')->paginate($request->integer('per_page', 15)));
    }

    public function store(Request $request) {
        $actor = $request->user()->load(['role', 'barangays', 'clusters']);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:50|alpha_dash|unique:users,username',
            'password' => 'required|string|min:8',
            'role_slug' => ['required', Rule::in(['bhw-head', 'bhw', 'rhm-head', 'rhm', 'phn'])],
            'barangay_id' => 'nullable|exists:barangays,id',
            'purok' => 'nullable|string|max:255',
            'cluster_id' => 'nullable|exists:clusters,id',
        ]);

        $roleSlug = $data['role_slug'];
        $actorSlug = $actor->role->slug;

        if ($actorSlug === 'admin' && !in_array($roleSlug, ['bhw-head', 'rhm-head', 'phn'], true)) {
            return response()->json(['message' => 'Admin may only add BHW Head, RHM Head, or PHN.'], 403);
        }
        if ($actorSlug === 'bhw-head') {
            if ($roleSlug !== 'bhw') return response()->json(['message' => 'BHW Head may only create BHW accounts.'], 403);
            if (empty($data['barangay_id'])) return response()->json(['message' => 'barangay_id is required to create a BHW.'], 422);
            $ownBarangays = ScopeService::userBarangayIds($actor);
            if (empty($ownBarangays) || !in_array((int) $data['barangay_id'], $ownBarangays, true)) {
                return response()->json(['message' => 'BHW Head may only create BHWs within own barangay.'], 403);
            }
            if (empty($data['purok'])) return response()->json(['message' => 'purok is required to create a BHW.'], 422);
        }
        if ($actorSlug === 'rhm-head') {
            if ($roleSlug !== 'rhm') return response()->json(['message' => 'RHM Head may only create RHM accounts.'], 403);
            if (empty($data['cluster_id'])) return response()->json(['message' => 'cluster_id is required to create an RHM.'], 422);
            $ownClusters = ScopeService::userClusterIds($actor);
            if (empty($ownClusters) || !in_array((int) $data['cluster_id'], $ownClusters, true)) {
                return response()->json(['message' => 'RHM Head may only create RHMs within own cluster.'], 403);
            }
        }
        if (!in_array($actorSlug, ['admin', 'bhw-head', 'rhm-head'], true)) {
            return response()->json(['message' => 'Forbidden to create users.'], 403);
        }

        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $email = $data['username'] . '@healthlink.local';
        for ($i = 1; User::where('email', $email)->exists(); $i++) {
            $email = $data['username'] . $i . '@healthlink.local';
        }
        $user = User::create([
            'name' => $data['name'], 'username' => $data['username'],
            'email' => $email,
            'password' => $data['password'],
            'role_id' => $role->id, 'created_by' => $actor->id,
        ]);
        if (!empty($data['barangay_id'])) {
            $user->barangays()->attach($data['barangay_id'], ['purok' => $data['purok'] ?? null]);
        }
        if (!empty($data['cluster_id'])) {
            $user->clusters()->attach($data['cluster_id']);
        }
        return response()->json(['data' => $user->load(['role','barangays','clusters'])], 201);
    }

    // A roster row is visible only to the desk that owns it: admin sees all,
    // a BHW Head sees BHWs in its barangay, an RHM Head sees RHMs in its
    // cluster. index() enforces this by filtering; show() must enforce the same
    // rule or a scoped head can read any account by guessing its id.
    protected function visibleTo(User $actor, User $target): bool {
        $actor->loadMissing(['role', 'barangays', 'clusters']);
        $target->loadMissing(['role', 'barangays', 'clusters']);
        $actorSlug = $actor->role?->slug;
        if ($actorSlug === 'admin') return true;
        if ($actorSlug === 'bhw-head') {
            return $target->role?->slug === 'bhw'
                && !empty(array_intersect(ScopeService::userBarangayIds($actor), $target->barangays->pluck('id')->all()));
        }
        if ($actorSlug === 'rhm-head') {
            return $target->role?->slug === 'rhm'
                && !empty(array_intersect(ScopeService::userClusterIds($actor), $target->clusters->pluck('id')->all()));
        }
        return false;
    }

    public function show(Request $request, User $user) {
        abort_unless($this->visibleTo($request->user(), $user), 403, 'You cannot view users outside your scope.');
        return response()->json(['data' => $user->load(['role','barangays','clusters'])]);
    }

    // Row-level management (update info, password, activate/deactivate):
    // - admin manages BHW Head, RHM Head, and PHN accounts;
    // - a BHW Head manages BHW accounts within its own barangay.
    protected function ensureManageable(User $actor, User $target): ?\Illuminate\Http\JsonResponse {
        $actor->loadMissing(['role', 'barangays', 'clusters']);
        $target->loadMissing(['role', 'barangays', 'clusters']);
        $actorSlug = $actor->role?->slug;
        $targetSlug = $target->role?->slug;
        if ($actorSlug === 'admin' && in_array($targetSlug, ['bhw-head', 'rhm-head', 'phn'], true)) {
            return null;
        }
        if ($actorSlug === 'bhw-head' && $targetSlug === 'bhw') {
            $own = ScopeService::userBarangayIds($actor);
            $their = $target->barangays->pluck('id')->toArray();
            if (!empty($own) && !empty(array_intersect($own, $their))) {
                return null;
            }
            return response()->json(['message' => 'BHW Head may only manage BHWs within its own barangay.'], 403);
        }
        if ($actorSlug === 'rhm-head' && $targetSlug === 'rhm') {
            $own = ScopeService::userClusterIds($actor);
            $their = $target->clusters->pluck('id')->toArray();
            if (!empty($own) && !empty(array_intersect($own, $their))) {
                return null;
            }
            return response()->json(['message' => 'RHM Head may only manage RHMs within its own cluster.'], 403);
        }
        return response()->json(['message' => 'Only subordinate accounts in your scope can be managed here.'], 403);
    }

    public function update(Request $request, User $user) {
        if ($denied = $this->ensureManageable($request->user(), $user)) return $denied;
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'username' => 'sometimes|string|max:50|alpha_dash|unique:users,username,' . $user->id,
            'is_active' => 'sometimes|boolean',
            'purok' => 'nullable|string|max:255',
            'barangay_id' => 'nullable|exists:barangays,id',
            'cluster_id' => 'nullable|exists:clusters,id',
        ]);
        if (isset($data['is_active']) && !$data['is_active'] && $user->id === $request->user()->id) {
            return response()->json(['message' => 'You cannot deactivate your own account.'], 403);
        }
        // R1-R4 (contracts/users.yaml). R2/R3 run before any scalar write so a
        // denied mixed request persists nothing (ledger 19).
        if ($request->exists('barangay_id')) {
            // R2 (admin-only): refuse before any write, scalar or pivot.
            $actorSlug = $request->user()->loadMissing('role')->role?->slug;
            if ($actorSlug !== 'admin') {
                return response()->json(['message' => 'Only admins may change barangay assignments.'], 403);
            }
            // R3 (target-role): only bhw / bhw-head targets carry an assignment.
            $targetSlug = $user->loadMissing('role')->role?->slug;
            if (!in_array($targetSlug, ['bhw', 'bhw-head'], true)) {
                return response()->json(['message' => 'Only BHW and BHW Head accounts carry a barangay assignment.', 'errors' => ['barangay_id' => ['Only BHW and BHW Head accounts carry a barangay assignment.']]], 422);
            }
        }
        if (isset($data['name'])) $user->name = $data['name'];
        if (isset($data['username'])) $user->username = $data['username'];
        if (isset($data['is_active'])) $user->is_active = $data['is_active'];
        $user->save();
        // R1 (replace): non-empty value swaps the whole set to one row.
        // R4 (explicit-empty): null/empty leaves assignments unchanged.
        if ($request->exists('barangay_id') && !empty($data['barangay_id'])) {
            $user->barangays()->sync([$data['barangay_id'] => ['purok' => $data['purok'] ?? null]]);
        }
        if (!empty($data['cluster_id'])) $user->clusters()->syncWithoutDetaching([$data['cluster_id']]);
        return response()->json(['data' => $user->load(['role','barangays','clusters'])]);
    }

    public function password(Request $request, User $user) {
        if ($denied = $this->ensureManageable($request->user(), $user)) return $denied;
        $data = $request->validate([
            'password' => 'required|string|min:8|confirmed',
        ]);
        $user->password = $data['password'];
        $user->save();
        return response()->json(['data' => $user->load(['role','barangays','clusters'])]);
    }
}
