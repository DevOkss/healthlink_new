<?php
namespace App\Services;
use App\Models\DewormingRecord;
use App\Models\Family;
use App\Models\FamilyPlanningRecord;
use App\Models\Household;
use App\Models\Member;
use App\Models\Submission;
use App\Models\VitaminARecord;

// PHN receipt is the official-record boundary (§11, §24). Official analytics,
// masterlist, and reports derive from received submissions only.
class OfficialScope {
    // record_type => [ids] locked in received submissions (optional year and
    // semester filter). A semester is the PHN receipt half-year: 1 = Jan-Jun,
    // 2 = Jul-Dec, judged on received_at.
    public static function receivedMap(?int $year = null, ?int $period = null): array {
        $subs = Submission::where('status', 'received')
            ->when($year, fn($w) => $w->where('calendar_year', $year))
            ->when($period === 1, fn($w) => $w->whereMonth('received_at', '>=', 1)->whereMonth('received_at', '<=', 6))
            ->when($period === 2, fn($w) => $w->whereMonth('received_at', '>=', 7)->whereMonth('received_at', '<=', 12))
            ->with('items')->get();
        $map = [];
        foreach ($subs as $s) {
            foreach ($s->items as $it) {
                $map[$it->record_type][] = $it->record_id;
            }
        }
        foreach ($map as $k => $v) $map[$k] = array_values(array_unique($v));
        return $map;
    }

    public static function isReceived(string $type, int $id): bool {
        return Submission::where('status', 'received')
            ->whereHas('items', fn($w) => $w->where('record_type', $type)->where('record_id', $id))
            ->exists();
    }

    // Households considered official: directly received OR reachable from a
    // received member/family record.
    public static function householdIds(?int $year = null, ?int $period = null): array {
        $map = self::receivedMap($year, $period);
        $ids = $map['household'] ?? [];
        $memberIds = $map['member'] ?? [];
        foreach (['deworming', 'vitamin_a', 'family_planning'] as $t) {
            $model = match ($t) {
                'deworming' => DewormingRecord::class,
                'vitamin_a' => VitaminARecord::class,
                'family_planning' => FamilyPlanningRecord::class,
            };
            if (!empty($map[$t])) {
                $memberIds = array_merge($memberIds, $model::whereIn('id', $map[$t])->pluck('member_id')->toArray());
            }
        }
        $familyIds = $map['family'] ?? [];
        if (!empty($memberIds)) {
            $familyIds = array_merge($familyIds, Member::whereIn('id', array_unique($memberIds))->pluck('family_id')->toArray());
        }
        if (!empty($familyIds)) {
            $ids = array_merge($ids, Family::whereIn('id', array_unique($familyIds))->pluck('household_id')->toArray());
        }
        return array_values(array_unique($ids));
    }

    public static function familyIds(?int $year = null, ?int $barangayId = null, ?int $clusterId = null, ?string $purok = null): array {
        $map = self::receivedMap($year);
        $ids = $map['family'] ?? [];
        $memberIds = $map['member'] ?? [];
        foreach (['deworming', 'vitamin_a', 'family_planning'] as $t) {
            $model = match ($t) {
                'deworming' => DewormingRecord::class,
                'vitamin_a' => VitaminARecord::class,
                'family_planning' => FamilyPlanningRecord::class,
            };
            if (!empty($map[$t])) {
                $memberIds = array_merge($memberIds, $model::whereIn('id', $map[$t])->pluck('member_id')->toArray());
            }
        }
        if (!empty($memberIds)) {
            $ids = array_merge($ids, Member::whereIn('id', array_unique($memberIds))->pluck('family_id')->toArray());
        }
        if (!empty($map['household'])) {
            $ids = array_merge($ids, Family::whereIn('household_id', $map['household'])->pluck('id')->toArray());
        }
        $q = Family::whereIn('id', array_unique($ids));
        if ($year || $barangayId || $clusterId || $purok) {
            $q->whereHas('household', function ($w) use ($year, $barangayId, $clusterId, $purok) {
                if ($year) $w->where('calendar_year', $year);
                if ($barangayId) $w->where('barangay_id', $barangayId);
                if ($clusterId) $w->where('cluster_id', $clusterId);
                if ($purok) $w->where('purok', $purok);
            });
        }
        return $q->pluck('id')->toArray();
    }
}
