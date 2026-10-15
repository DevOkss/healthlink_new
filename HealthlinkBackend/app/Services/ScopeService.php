<?php
namespace App\Services;
use App\Models\User;
use Illuminate\Http\Request;

class ScopeService {
    // BHW: restricted to assigned barangay + purok. RHM: restricted to cluster.
    public static function userBarangayIds(User $user): array {
        return $user->barangays()->pluck('barangays.id')->toArray();
    }
    public static function userPuroks(User $user): array {
        return $user->barangays()->pluck('user_barangays.purok')->filter()->values()->toArray();
    }
    public static function userClusterIds(User $user): array {
        $ids = $user->clusters()->pluck('clusters.id')->toArray();
        // derive clusters from barangays too
        foreach ($user->barangays()->with('cluster')->get() as $b) {
            if ($b->cluster_id) $ids[] = $b->cluster_id;
        }
        return array_values(array_unique($ids));
    }
    public static function canAccessBarangay(User $user, int $barangayId, ?string $purok = null): bool {
        $user->loadMissing('role');
        $slug = $user->role?->slug;
        if (in_array($slug, ['admin', 'phn'], true)) return true;
        if (in_array($slug, ['bhw-head'], true)) {
            // BHW Head: any barangay they manage (for MVP: any barangay in their clusters? simplify: assigned barangays)
            return in_array($barangayId, self::userBarangayIds($user), true) || empty(self::userBarangayIds($user));
        }
        if (in_array($slug, ['bhw'], true)) {
            $rows = $user->barangays()->where('barangays.id', $barangayId)->get();
            if ($rows->isEmpty()) return false;
            if ($purok) {
                $puroks = $rows->pluck('pivot.purok')->filter()->values()->toArray();
                if (!empty($puroks) && !in_array($purok, $puroks, true)) return false;
            }
            return true;
        }
        if (in_array($slug, ['rhm', 'rhm-head'], true)) {
            // must belong to cluster containing barangay
            $clusterIds = self::userClusterIds($user);
            $barangay = \App\Models\Barangay::find($barangayId);
            if (!$barangay) return false;
            if (empty($clusterIds)) return true; // fallback for seeded admins
            return in_array($barangay->cluster_id, $clusterIds, true);
        }
        return false;
    }

    // Scope check for update/destroy on an existing record.
    //
    // store() validates against the payload's own barangay/purok, but
    // update/destroy address the record by ID, so the row itself has to be
    // resolved back to its family before canAccessBarangay() can judge it.
    // Without this, any authenticated user could PUT or DELETE another
    // barangay's records simply by knowing the ID.
    public static function canAccessRecord(User $user, string $type, int $id): bool {
        $family = match ($type) {
            'family' => \App\Models\Family::find($id),
            'household' => \App\Models\Household::find($id)?->family,
            'member' => \App\Models\Member::find($id)?->household?->family,
            'deworming' => \App\Models\DewormingRecord::find($id)?->member?->household?->family,
            'vitamin_a' => \App\Models\VitaminARecord::find($id)?->member?->household?->family,
            'family_planning' => \App\Models\FamilyPlanningRecord::find($id)?->member?->household?->family,
            default => null,
        };
        if (!$family) return false;
        return self::canAccessBarangay($user, $family->barangay_id, $family->purok);
    }

    public static function assertCanAccessRecord(Request $request, string $type, int $id): void {
        abort_unless(self::canAccessRecord($request->user(), $type, $id), 403, 'You cannot modify records outside your scope.');
    }
}
