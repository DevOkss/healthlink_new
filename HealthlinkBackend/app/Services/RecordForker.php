<?php

namespace App\Services;

use App\Models\Family;
use App\Models\Household;
use App\Models\Member;

/**
 * Forks a received (locked) record into the next calendar year's working copy.
 *
 * Household collection is annual: each January a BHW re-surveys the same
 * households, and the app models that as a parallel family -> household ->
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
    public const LEVELS = ['family', 'household', 'member'];

    /**
     * @return array{record_type:string, record_id:int, calendar_year:int, created:array<string,bool>}
     */
    public function fork(string $type, int $id, ?int $year = null): array
    {
        if (!in_array($type, self::LEVELS, true)) {
            throw new \InvalidArgumentException("Cannot fork record type [{$type}].");
        }

        $source = match ($type) {
            'family' => Family::with('sanitationTypes')->find($id),
            'household' => Household::with('family.sanitationTypes')->find($id),
            'member' => Member::with('household.family.sanitationTypes')->find($id),
        };

        if (!$source) {
            throw new \RuntimeException("Record [{$type} #{$id}] does not exist.");
        }

        $sourceFamily = match ($type) {
            'family' => $source,
            'household' => $source->family,
            'member' => $source->household->family,
        };

        $targetYear = $year ?: ($sourceFamily->calendar_year + 1);

        // Walk down from the family so each level has its new-year parent.
        $created = [];
        $newFamily = $this->familyFor($sourceFamily, $targetYear);
        $created['family'] = $newFamily->wasRecentlyCreated;

        if ($type === 'family') {
            return $this->result($type, $newFamily->id, $targetYear, $created, null);
        }

        $sourceHousehold = $type === 'household' ? $source : $source->household;
        $newHousehold = $this->householdFor($sourceHousehold, $newFamily);
        $created['household'] = $newHousehold->wasRecentlyCreated;

        if ($type === 'household') {
            return $this->result($type, $newHousehold->id, $targetYear, $created, $newFamily->id);
        }

        $newMember = $this->memberFor($source, $newHousehold);
        $created['member'] = $newMember->wasRecentlyCreated;

        return $this->result($type, $newMember->id, $targetYear, $created, $newHousehold->id);
    }

    private function result(string $type, int $id, int $year, array $created, ?int $parentId): array
    {
        return [
            'record_type' => $type,
            'record_id' => $id,
            // The new-year copy of the parent, so an offline device can re-point
            // its cached children (households under a family, members under a
            // household) at the fork instead of leaving them on the old year.
            'parent_id' => $parentId,
            'calendar_year' => $year,
            'created' => $created,
        ];
    }

    /**
     * Natural key matches FamilyController's create dedup: same barangay, purok,
     * family name and year is one family.
     */
    private function familyFor(Family $src, int $year): Family
    {
        $existing = Family::where('barangay_id', $src->barangay_id)
            ->where('purok', $src->purok)
            ->where('calendar_year', $year)
            ->where('family_name', $src->family_name)
            ->first();

        if ($existing) {
            return $existing;
        }

        $family = Family::create([
            'family_name' => $src->family_name,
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
            $family->sanitationTypes()->sync($ids);
        }

        return $family;
    }

    /**
     * Find-or-create the household copy under the new-year family. This is done
     * even when forking a member: the member's household may not have been
     * re-surveyed yet this January, and the fork still needs somewhere to put
     * the member.
     */
    private function householdFor(Household $src, Family $newFamily): Household
    {
        $existing = Household::where('family_id', $newFamily->id)
            ->where('household_no', $src->household_no)
            ->first();

        if ($existing) {
            return $existing;
        }

        return Household::create([
            'family_id' => $newFamily->id,
            'household_no' => $src->household_no,
            'household_name' => $src->household_name,
            'is_4ps' => $src->is_4ps,
        ]);
    }

    /** Natural key matches MemberController's dedup. */
    private function memberFor(Member $src, Household $newHousehold): Member
    {
        $existing = Member::where('household_id', $newHousehold->id)
            ->where('first_name', $src->first_name)
            ->where('last_name', $src->last_name)
            ->whereDate('birth_date', $src->birth_date)
            ->first();

        if ($existing) {
            return $existing;
        }

        return Member::create([
            'household_id' => $newHousehold->id,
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