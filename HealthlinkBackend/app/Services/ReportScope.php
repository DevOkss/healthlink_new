<?php
namespace App\Services;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Http\Request;

// Shared scoping for the survey reports (§13, §17).
// Every report is built from officially received records only (§11), and every
// report is limited to what the caller is entitled to see: barangay (+purok)
// for BHW / BHW Head, cluster for RHM / RHM Head, everything for PHN / admin.
// This lives in one place so a report cannot accidentally skip a scope check.
class ReportScope {
    public const REPORTS = [
        'household' => 'Household Survey',
        'family_planning' => 'Family Planning Survey',
        'wra' => 'WRA (Women of Reproductive Age)',
        'masterlist' => 'Household Masterlisting',
        'deworming_vitamin_a' => 'Deworming & Vitamin A',
        'eligible_members' => 'Deworming / Vitamin A Eligible Members',
    ];

    public function __construct(private User $user) {
        $user->loadMissing(['role', 'barangays', 'clusters']);
    }

    public static function make(Request $request): self {
        return new self($request->user());
    }

    public function slug(): string { return $this->user->role?->slug ?? ''; }

    // Filters requested by the report screen, normalised.
    public function filters(Request $request): array {
        return [
            'calendar_year' => $request->integer('calendar_year') ?: (int) date('Y'),
            'barangay_ids' => $this->intList($request->barangay_ids ?? $request->barangay_id),
            'cluster_id' => $request->cluster_id ? (int) $request->cluster_id : null,
            'purok' => $request->purok ?: null,
            'bhw_user_id' => $request->bhw_user_id ? (int) $request->bhw_user_id : null,
            // Narrows the combined Deworming & Vitamin A report when exporting
            // from just one of the two service pages.
            'service' => in_array($request->service, ['deworming', 'vitamin_a'], true) ? $request->service : null,
            // Deworming and Vitamin A run twice a year, so a batch is normally
            // one round of one year. 1 or 2, or null for every round.
            'round' => in_array($request->integer('round'), [1, 2], true) ? $request->integer('round') : null,
            // PHN receipt half-year (1 = Jan-Jun, 2 = Jul-Dec), used by the
            // eligible-member roster.
            'period' => in_array($request->integer('period'), [1, 2], true) ? $request->integer('period') : null,
            // Family planning User / Non-user, used by the FP and WRA reports.
            'status' => in_array($request->status, ['User', 'Non-user'], true) ? $request->status : null,
            'search' => trim((string) $request->search),
        ];
    }

    private function intList($raw): array {
        if (empty($raw)) return [];
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        return array_values(array_unique(array_filter(array_map('intval', $parts))));
    }

    // Records locked in received submissions the caller may see, by type.
    public function received(?int $year = null): array {
        $q = Submission::where('status', 'received');
        if ($year) $q->where('calendar_year', $year);
        $slug = $this->slug();
        if (in_array($slug, ['bhw', 'bhw-head'], true)) {
            $b = ScopeService::userBarangayIds($this->user);
            if (!empty($b)) $q->whereIn('barangay_id', $b);
        } elseif (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $c = ScopeService::userClusterIds($this->user);
            if (!empty($c)) $q->whereIn('cluster_id', $c);
        }
        $map = [];
        foreach ($q->with('items')->get() as $s) {
            foreach ($s->items as $it) $map[$it->record_type][] = $it->record_id;
        }
        foreach ($map as $k => $v) $map[$k] = array_values(array_unique($v));
        return $map;
    }

    // The barangays a report may cover, clipped to what the caller may see.
    // Never widens scope: an out-of-scope id is dropped rather than honoured.
    // Returns null for PHN/admin meaning "no barangay restriction".
    public function allowedBarangayIds(array $f): ?array {
        $slug = $this->slug();
        $unitScoped = in_array($slug, ['bhw', 'bhw-head'], true);
        $clusterScoped = in_array($slug, ['rhm', 'rhm-head'], true);

        // What the caller is entitled to, before any explicit filter.
        $visible = null;
        if ($unitScoped) {
            $visible = ScopeService::userBarangayIds($this->user);
        } elseif ($clusterScoped) {
            $clusters = ScopeService::userClusterIds($this->user);
            $visible = empty($clusters) ? [] : \App\Models\Barangay::whereIn('cluster_id', $clusters)->pluck('id')->all();
        }

        // An explicit cluster filter narrows whatever is visible.
        if ($f['cluster_id']) {
            $inCluster = \App\Models\Barangay::where('cluster_id', $f['cluster_id'])->pluck('id')->all();
            $visible = $visible === null ? $inCluster : array_values(array_intersect($visible, $inCluster));
        }

        // An explicit barangay filter narrows further, never widens.
        if ($f['barangay_ids']) {
            $visible = $visible === null
                ? $f['barangay_ids']
                : array_values(array_intersect($visible, $f['barangay_ids']));
        }

        // Unit-scoped roles with no assignment see nothing rather than everything.
        if ($visible !== null && empty($visible)) return [];
        return $visible;
    }

    // BHWs assigned to a family: recorded by created_by, falling back to a
    // member collected by them, since not every household sets created_by.
    public function bhwIdForFamily($family): ?int {
        return $family->created_by ?: null;
    }

    // RHM (Rural Health Midwife) covering the family's cluster. Reports ask for
    // a "Name of Midwife" alongside the BHW; that is the RHM of the unit.
    public function rhmNameForFamily($family): ?string {
        $clusterId = $family->cluster_id ?: $family->barangay?->cluster_id;
        if (!$clusterId) return null;
        return $this->midwifeForCluster((int) $clusterId);
    }

    private function midwifeForCluster(int $clusterId): ?string {
        $head = \App\Models\User::whereHas('role', fn($q) => $q->where('slug', 'rhm-head'))
            ->whereHas('clusters', fn($q) => $q->where('clusters.id', $clusterId))->first();
        if ($head) return $head->name;
        $rhm = \App\Models\User::whereHas('role', fn($q) => $q->where('slug', 'rhm'))
            ->whereHas('clusters', fn($q) => $q->where('clusters.id', $clusterId))->first();
        return $rhm?->name;
    }

    public function bhwName(int $userId): ?string {
        return $userId ? \App\Models\User::find($userId)?->name : null;
    }

    public function isUnrestricted(): bool {
        return in_array($this->slug(), ['admin', 'phn'], true);
    }

    // The report header must describe the scope that was actually applied.
    // Saying "All" to a BHW who only ever sees one barangay and one purok is
    // wrong on its face, so unresolved filters fall back to the caller's real
    // unit rather than to the word "All".
    public function describe(array $f): array {
        $ids = $this->allowedBarangayIds($f);
        $names = is_array($ids)
            ? \App\Models\Barangay::whereIn('id', $ids)->orderBy('name')->pluck('name')
            : collect();

        $barangay = match (true) {
            $names->count() === 1 => $names->first(),
            $names->count() > 1 => $names->count() . ' barangays',
            $this->isUnrestricted() => 'All (city-wide)',
            default => 'None in scope',
        };

        // A BHW is locked to their assigned purok(s) even without asking for one.
        $puroks = array_values(array_filter((array) ($f['purok'] ?: ($this->slug() === 'bhw' ? ScopeService::userPuroks($this->user) : []))));
        $purok = $puroks ? implode(', ', $puroks) : 'All';

        // A BHW generating a report is reporting on their own collection.
        $bhw = $f['bhw_user_id']
            ? ($this->bhwName($f['bhw_user_id']) ?? '—')
            : ($this->slug() === 'bhw' ? $this->user->name : 'All');

        // The midwife answers for the barangays actually in scope, so the
        // report header is true for a single selected barangay as well as a
        // whole cluster.
        $midwives = [];
        if (is_array($ids)) {
            $clusterIds = \App\Models\Barangay::whereIn('id', $ids)
                ->pluck('cluster_id')->filter()->unique();
            foreach ($clusterIds as $clusterId) {
                $name = $this->midwifeForCluster((int) $clusterId);
                if ($name) $midwives[] = $name;
            }
        }
        $midwife = $midwives
            ? implode(', ', array_values(array_unique($midwives)))
            : (is_array($ids) ? 'None in scope' : 'All');

        return compact('barangay', 'purok', 'bhw', 'midwife');
    }
}