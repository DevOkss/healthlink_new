<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\Cluster;
use App\Models\Family;
use App\Models\Household;
use App\Models\Member;
use App\Models\Submission;
use App\Models\User;
use App\Services\ScopeService;
use Illuminate\Http\Request;

class DashboardController extends Controller {
    public function __invoke(Request $request) {
        $year = $request->integer('calendar_year', (int) date('Y'));
        $user = $request->user()->load(['role', 'barangays', 'clusters']);
        $slug = $user->role->slug;

        $base = ['calendarYear' => $year, 'role' => $slug];

        if ($slug === 'admin') {
            $count = fn($s) => User::whereHas('role', fn($w) => $w->where('slug', $s))->count();
            return response()->json(['data' => $base + [
                'totals' => [
                    'bhw' => $count('bhw'), 'bhwHead' => $count('bhw-head'),
                    'rhm' => $count('rhm'), 'rhmHead' => $count('rhm-head'), 'phn' => $count('phn'),
                    'users' => User::count(),
                ],
                'clusters' => Cluster::count(),
                'barangays' => Barangay::count(),
                'pendingSubmissions' => Submission::whereIn('status', ['submitted', 'forwarded'])->count(),
                'receivedSubmissions' => Submission::where('status', 'received')->count(),
            ]]);
        }

        if ($slug === 'bhw') {
            $barangayIds = ScopeService::userBarangayIds($user);
            $puroks = ScopeService::userPuroks($user);
            $hhQ = Household::where('calendar_year', $year)
                // A6 (ledger 11): an unassigned unit-scoped caller's aggregates
                // scope to the empty set - zero counts, never city-wide.
                ->when(!empty($barangayIds), fn($w) => $w->whereIn('barangay_id', $barangayIds), fn($w) => $w->whereRaw('1 = 0'));
            $hhIds = (clone $hhQ)->pluck('id');
            $mySubs = Submission::where('submitted_by', $user->id)->where('calendar_year', $year);
            $byStatus = (clone $mySubs)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
            return response()->json(['data' => $base + [
                'assignment' => [
                    'barangays' => $user->barangays()->with('cluster')->get(),
                    'puroks' => $puroks,
                ],
                'households' => Household::whereIn('id', $hhIds)->count(),
                'families' => Family::whereIn('household_id', $hhIds)->count(),
                'members' => Member::whereHas('family', fn($w) => $w->whereIn('household_id', $hhIds))->count(),
                'records' => [
                    'draft' => $byStatus['draft'] ?? 0, 'submitted' => $byStatus['submitted'] ?? 0,
                    'returned' => $byStatus['returned'] ?? 0, 'approved' => $byStatus['approved'] ?? 0,
                ],
            ]]);
        }

        if ($slug === 'bhw-head') {
            // BHW Head sees its own barangay only (data visibility and management alike).
            $barangayIds = ScopeService::userBarangayIds($user);
            $bhws = User::with(['barangays'])->whereHas('role', fn($w) => $w->where('slug', 'bhw'))
                ->when(!empty($barangayIds), fn($w) => $w->whereHas('barangays', fn($x) => $x->whereIn('barangays.id', $barangayIds)), fn($w) => $w->whereRaw('1 = 0'))->get();
            $subQ = Submission::where('calendar_year', $year)
                ->when(!empty($barangayIds), fn($w) => $w->whereIn('barangay_id', $barangayIds), fn($w) => $w->whereRaw('1 = 0'));
            $byStatus = (clone $subQ)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
            $barangayStats = Barangay::whereIn('id', $barangayIds)->withCount([
                'households as households_count' => fn($w) => $w->where('calendar_year', $year),
            ])->get();
            return response()->json(['data' => $base + [
                'bhwMembers' => $bhws,
                'submissions' => [
                    'pending' => ($byStatus['submitted'] ?? 0), 'returned' => ($byStatus['returned'] ?? 0),
                    'approved' => ($byStatus['approved'] ?? 0), 'forwarded' => ($byStatus['forwarded'] ?? 0),
                ],
                'barangayStats' => $barangayStats,
            ]]);
        }

        if (in_array($slug, ['rhm', 'rhm-head'], true)) {
            $clusterIds = ScopeService::userClusterIds($user);
            $subQ = Submission::where('calendar_year', $year)
                ->when(!empty($clusterIds), fn($w) => $w->whereIn('cluster_id', $clusterIds), fn($w) => $w->whereRaw('1 = 0'));
            $byStatus = (clone $subQ)->selectRaw('status, COUNT(*) c')->groupBy('status')->pluck('c', 'status');
            $clusterStats = Cluster::when(!empty($clusterIds), fn($w) => $w->whereIn('id', $clusterIds), fn($w) => $w->whereRaw('1 = 0'))
                ->withCount('barangays')->get();
            $payload = [
                'pendingHeadSubmissions' => ($byStatus['submitted'] ?? 0) + ($byStatus['approved'] ?? 0),
                'returned' => ($byStatus['returned'] ?? 0), 'approved' => ($byStatus['approved'] ?? 0),
                'forwardedToPhn' => ($byStatus['forwarded'] ?? 0),
                'clusterStats' => $clusterStats,
            ];
            if ($slug === 'rhm-head') {
                $payload['rhmMembers'] = User::with('clusters')->whereHas('role', fn($w) => $w->where('slug', 'rhm'))
                    ->when(!empty($clusterIds), fn($w) => $w->whereHas('clusters', fn($x) => $x->whereIn('clusters.id', $clusterIds)), fn($w) => $w->whereRaw('1 = 0'))->get();
            }
            return response()->json(['data' => $base + $payload]);
        }

        // phn
        $received = Submission::where('status', 'received')->where('calendar_year', $year);
        $officialMembers = \App\Models\Submission::where('status', 'received')->where('calendar_year', $year)
            ->with('items')->get()->flatMap(fn($s) => $s->items->where('record_type', 'member')->pluck('record_id'))->unique()->count();
        return response()->json(['data' => $base + [
            'receivedSubmissions' => (clone $received)->count(),
            'receivedByType' => (clone $received)->selectRaw('submission_type, COUNT(*) c')
                ->groupBy('submission_type')->pluck('c', 'submission_type'),
            'recentReceived' => (clone $received)->with(['submitter', 'items'])->orderByDesc('received_at')->limit(5)->get(),
            'officialMembers' => $officialMembers,
        ]]);
    }
}
