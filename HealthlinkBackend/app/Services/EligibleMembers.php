<?php
namespace App\Services;

use App\Models\Family;
use App\Models\Household;
use App\Models\Member;
use App\Models\Submission;
use Carbon\Carbon;
use Illuminate\Support\Collection;

// The D/V eligible rosters are generated from received households. Year and
// semester form an "as of" view: the household must already be received by the
// end of the selected period, and each person's age is judged at that same
// reference date (so a child stays eligible in later years until they age out).
class EligibleMembers {
    // End of the selected period (inclusive). No year means "as of now".
    public static function referenceDate(?int $year = null, ?int $period = null): Carbon {
        if (!$year) return now();
        return $period === 1
            ? Carbon::create($year, 6, 30, 23, 59, 59)
            : Carbon::create($year, 12, 31, 23, 59, 59);
    }

    // household_id => receipt date for households received on or before the
    // reference date. Annual household copies share a natural key, so only the
    // most recently received copy per barangay/purok/household number is kept.
    public static function receivedHouseholds(?int $year = null, ?int $period = null): array {
        $asOf = self::referenceDate($year, $period);
        $subs = Submission::where('status', 'received')
            ->where('received_at', '<=', $asOf)
            ->with('items')->orderBy('received_at')->get();

        $dates = [];
        foreach ($subs as $s) {
            $at = $s->received_at ?: $s->updated_at;
            if (!$at) continue;
            $householdIds = $memberIds = $familyIds = [];
            foreach ($s->items as $it) {
                if ($it->record_type === 'household') $householdIds[] = (int) $it->record_id;
                elseif ($it->record_type === 'member') $memberIds[] = (int) $it->record_id;
                elseif ($it->record_type === 'family') $familyIds[] = (int) $it->record_id;
            }
            if ($memberIds) {
                $familyIds = array_merge($familyIds, Member::whereIn('id', $memberIds)->pluck('family_id')->all());
            }
            if ($familyIds) {
                $householdIds = array_merge($householdIds,
                    Family::whereIn('id', array_values(array_unique($familyIds)))->pluck('household_id')->all());
            }
            foreach (array_unique($householdIds) as $id) {
                if (!isset($dates[(int) $id])) $dates[(int) $id] = $at;
            }
        }
        if (empty($dates)) return [];

        // Collapse the yearly copies onto the latest received one.
        $latest = [];
        foreach (Household::whereIn('id', array_keys($dates))->get(['id', 'barangay_id', 'purok', 'household_no']) as $h) {
            $key = $h->barangay_id . '|' . $h->purok . '|' . $h->household_no;
            if (!isset($latest[$key]) || $dates[$h->id] > $dates[$latest[$key]]) $latest[$key] = $h->id;
        }
        return array_intersect_key($dates, array_flip(array_values($latest)));
    }

    public static function isEligible(string $type, Member $m, $at): bool {
        if (!$m->birth_date) return false;
        $at = $at ?: now();
        return $type === 'deworming'
            ? ($m->ageYears($at) >= 1 && $m->ageYears($at) <= 19)
            : ($m->ageMonths($at) >= 6 && $m->ageMonths($at) <= 59);
    }

    // Eligible members of the given households, with every age judged at the
    // reference date. The caller narrows $householdDates for scope.
    public static function members(string $type, array $householdDates, ?string $search, $at): Collection {
        $ids = array_keys($householdDates);
        if (empty($ids)) return collect();
        return Member::with(['family.household.barangay'])
            ->whereHas('family', fn($q) => $q->whereIn('household_id', $ids))
            ->when($search, fn($q) => $q->where(fn($x) => $x
                ->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")))
            ->get()
            ->filter(fn($m) => self::isEligible($type, $m, $at))
            ->values();
    }
}
