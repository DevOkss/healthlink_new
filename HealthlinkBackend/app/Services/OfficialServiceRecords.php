<?php
namespace App\Services;

// The PHN-received-only read rule for the two closed service-record types
// (Deworming and Vitamin A). Their data is entered by the PHN and becomes
// readable only once a received submission carries it — for every role, with
// no parameter that can widen it. This is the single predicate behind the list
// gate, the two by-id reads and the submission hydration, so those paths
// cannot drift apart.
class OfficialServiceRecords {
    public const TYPES = ['deworming', 'vitamin_a'];

    public static function isClosedType(string $type): bool {
        return in_array($type, self::TYPES, true);
    }

    // Ids carried by received submissions, per closed type, for one year (or
    // every year when $year is null). Normalised to ints so a record model's
    // id and a stored submission-item id compare equal on any driver.
    public static function receivedByType(?int $year = null): array {
        $map = OfficialScope::receivedMap($year);
        $out = [];
        foreach (self::TYPES as $t) {
            $out[$t] = array_map('intval', $map[$t] ?? []);
        }
        return $out;
    }

    public static function isOfficial(string $type, int $id, ?int $year = null): bool {
        return in_array($id, self::receivedByType($year)[$type] ?? [], true);
    }
}
