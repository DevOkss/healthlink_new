<?php

namespace App\Services;

use App\Models\Family;
use App\Models\Household;
use App\Models\Member;

/**
 * Forks a received (locked) record into the next calendar year's working copy.
 *
 * Household collection is annual: each January a BHW re-surveys the same
 * households, and the app models that as a parallel household -> family ->
 * member tree rather than an in-place update, because an officially received
 * record must never be mutated (see OfficialScope).
 *
 * When a BHW edits a locked record offline and syncs, the queued update cannot
 * be applied. Rather than stranding the edit, the client asks for a fork: the
 * chain up to the edited record is recreated under the new year and the update
 * is replayed against the new ID.
 *
 * Every level is find-or-create by natural key, so forking twice is harmless and
 * forking into a year that already has the household reuses that copy instead of
 * duplicating it.
 */
class RecordForker
{
    public const LEVELS = ['household', 'family', 'member'];

    /**
     * @return array{record_type:string, record_id:int, calendar_year:int, created:array<string,bool>}
     */
    public function fork(string $type, int $id, ?int $year = null): array
    {
        if (!in_array($type, self::LEVELS, true)) {
            throw new \InvalidArgumentException("Cannot fork record type [{$type}].");
        }

        $source = match ($type) {
            'household' => Household::with('sanitationTypes')->find($id),
            'family' => Family::with('household.sanitationTypes')->find($id),
            'member' => Member::with('family.household.sanitationTypes')->find($id),
        };

        if (!$source) {
            throw new \RuntimeException("Record [{$type} #{$id}] does not exist.");
        }

        $sourceHousehold = match ($type) {
            'household' => $source,
            'family' => $source->household,
            'member' => $source->family->household,
        };

        $targetYear = $year ?: ($sourceHousehold->calendar_year + 1);

        // Walk down from the household so each level has its new-year parent.
        $created = [];
        $newHousehold = $this->householdFor($sourceHousehold, $targetYear);
        $created['household'] = $newHousehold->wasRecentlyCreated;

        if ($type === 'household') {
            return $this->result($type, $newHousehold->id, $targetYear, $created, null);
        }

        $sourceFamily = $type === 'family' ? $source : $source->family;
        $newFamily = $this->familyFor($sourceFamily, $newHousehold);
        $created['family'] = $newFamily->wasRecentlyCreated;

        if ($type === 'family') {
            return $this->result($type, $newFamily->id, $targetYear, $created, $newHousehold->id);
        }

        $newMember = $this->memberFor($source, $newFamily);
        $created['member'] = $newMember->wasRecentlyCreated;

        return $this->result($type, $newMember->id, $targetYear, $created, $newFamily->id);
    }

    private function result(string $type, int $id, int $year, array $created, ?int $parentId): array
    {
        return [
            'record_type' => $type,
            'record_id' => $id,
            // The new-year copy of the parent, so an offline device can re-point
            // its cached children (families under a household, members under a
            // family) at the fork instead of leaving them on the old year.
            'parent_id' => $parentId,
            'calendar_year' => $year,
            'created' => $created,
        ];
    }

    /**
     * Natural key matches HouseholdController's create dedup: same barangay,
     * purok, household number and year is one household.
     */
    private function householdFor(Household $src, int $year): Household
    {
        $existing = Household::where('barangay_id', $src->barangay_id)
            ->where('purok', $src->purok)
            ->where('calendar_year', $year)
            ->where('household_no', $src->household_no)
            ->first();

        if ($existing) {
            return $existing;
        }

        $household = Household::create([
            'household_no' => $src->household_no,
            'household_name' => $src->household_name,
            'purok' => $src->purok,
            'calendar_year' => $year,
            'water_sanitation' => $src->water_sanitation,
            'water_source_id' => $src->water_source_id,
            'barangay_id' => $src->barangay_id,
            'cluster_id' => $src->cluster_id,
            'created_by' => $src->created_by,
        ]);

        $ids = $src->sanitationTypes->pluck('id')->all();
        if ($ids) {
            $household->sanitationTypes()->sync($ids);
        }

        return $household;
    }

    /**
     * Find-or-create the family copy under the new-year household. This is done
     * even when forking a member: the member's family may not have been
     * re-surveyed yet this January, and the fork still needs somewhere to put
     * the member.
     */
    private function familyFor(Family $src, Household $newHousehold): Family
    {
        $existing = Family::where('household_id', $newHousehold->id)
            ->where('family_name', $src->family_name)
            ->first();

        if ($existing) {
            return $existing;
        }

        return Family::create([
            'household_id' => $newHousehold->id,
            'family_name' => $src->family_name,
            'is_4ps' => $src->is_4ps,
        ]);
    }

    /** Natural key matches MemberController's dedup. */
    private function memberFor(Member $src, Family $newFamily): Member
    {
        $existing = Member::where('family_id', $newFamily->id)
            ->where('first_name', $src->first_name)
            ->where('last_name', $src->last_name)
            ->whereDate('birth_date', $src->birth_date)
            ->first();

        if ($existing) {
            return $existing;
        }

        return Member::create([
            'family_id' => $newFamily->id,
            'first_name' => $src->first_name,
            'middle_name' => $src->middle_name,
            'last_name' => $src->last_name,
            'birth_date' => $src->birth_date,
            'sex' => $src->sex,
            'relationship' => $src->relationship,
            'civil_status' => $src->civil_status,
            'philhealth_id' => $src->philhealth_id,
            'is_head' => $src->is_head,
        ]);
    }
}
