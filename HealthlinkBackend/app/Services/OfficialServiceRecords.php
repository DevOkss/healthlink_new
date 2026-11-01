<?php
namespace App\Services;

use App\Models\DewormingRecord;
use App\Models\Member;
use App\Models\VitaminARecord;

// The PHN-received-only read rule for the two closed service-record types
// (Deworming and Vitamin A). Their data is derived from the household survey:
// once the PHN receives the household, every D/V record belonging to a member
// of that household is official. Nothing is submitted separately for these
// types, which is why the receipt gate resolves through the household rather
// than through submission items. This is the single predicate behind the list
// gate, the by-id reads and the record hydration, so those paths cannot drift.
class OfficialServiceRecords {
    public const TYPES = ['deworming', 'vitamin_a'];

    public static function isClosedType(string $type): bool {
        return in_array($type, self::TYPES, true);
    }

    // Official D/V record ids, per type, for one year (or every year when
    // $year is null). Derived from the households received in that year: all
    // their members' D/V rows become official together with the household.
    public static function receivedByType(?int $year = null): array {
        return self::forHouseholds(OfficialScope::householdIds($year));
    }

    // Same rule for an already-scoped household id list (the feed computes the
    // households inside the caller's unit/barangay scope first).
    public static function forHouseholds(array $householdIds): array {
        $out = array_fill_keys(self::TYPES, []);
        $householdIds = array_values(array_unique(array_filter(array_map('intval', $householdIds))));
        if (empty($householdIds)) return $out;

        $memberIds = Member::whereHas('family', fn($q) => $q->whereIn('household_id', $householdIds))
            ->pluck('id')->all();
        if (empty($memberIds)) return $out;

        $ids = fn(string $class) => $class::whereIn('member_id', $memberIds)
            ->pluck('id')->map(fn($id) => (int) $id)->values()->all();
        $out['deworming'] = $ids(DewormingRecord::class);
        $out['vitamin_a'] = $ids(VitaminARecord::class);
        return $out;
    }

    public static function isOfficial(string $type, int $id, ?int $year = null): bool {
        return in_array($id, self::receivedByType($year)[$type] ?? [], true);
    }
}
