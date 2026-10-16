<?php
namespace App\Services;
use App\Models\DewormingRecord;
use App\Models\Family;
use App\Models\FamilyPlanningRecord;
use App\Models\Household;
use App\Models\Member;
use App\Models\VitaminARecord;
use Illuminate\Support\Collection;

// Turns stored records into the flat, human-readable shape the UI renders.
// Shared by the All Records feed and the submission review modal so a reviewer
// sees the same field names in both places.
class RecordPresenter {
    public const TYPES = ['household', 'member', 'deworming', 'vitamin_a', 'family_planning'];

    public static function modelFor(string $type): ?string {
        return match ($type) {
            'household' => Household::class,
            'member' => Member::class,
            'deworming' => DewormingRecord::class,
            'vitamin_a' => VitaminARecord::class,
            'family_planning' => FamilyPlanningRecord::class,
            default => null,
        };
    }

    // Family/household context, resolved from a household, member, or service
    // record. Ids come along with the labels so the UI can nest records into a
    // household -> member tree without string-matching on display names.
    public static function contextFor($rec): array {
        // Three shapes reach here: the household itself, a member, or a service
        // record that hangs off a member. A Member has no `member` relation of
        // its own, so it must be matched explicitly.
        $household = match (true) {
            $rec instanceof Household => $rec,
            $rec instanceof Member => $rec->household,
            default => $rec->member?->household,
        };
        $family = $household?->family;
        return [
            'family' => $family?->family_name,
            'family_id' => $family?->id,
            'household' => $household
                ? trim(($household->household_no ? $household->household_no . ' · ' : '') . ($household->household_name ?? ''))
                : null,
            'household_id' => $household?->id,
            'barangay' => $family?->barangay?->name,
            'purok' => $family?->purok,
            'calendar_year' => $family?->calendar_year ?? $rec->calendar_year ?? null,
            // Household size, so the feed can answer "how many people" without
            // the reader having to open the record.
            'member_count' => $household && $household->relationLoaded('members')
                ? $household->members->count()
                : 0,
        ];
    }

    public static function memberName($rec): ?string {
        $m = $rec instanceof Member ? $rec : ($rec->member ?? null);
        return $m ? trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')) : null;
    }

    // The record's own date. Service records carry the real service date;
    // households/members have none, so their entry date stands in.
    public static function dateFor(string $type, $rec): ?string {
        return match ($type) {
            'deworming', 'vitamin_a' => $rec->date_given ? substr((string) $rec->date_given, 0, 10) : null,
            'family_planning' => optional($rec->created_at)->toDateString(),
            default => optional($rec->created_at)->toDateString(),
        };
    }

    public static function detail(string $type, $rec): array {
        return match ($type) {
            'household' => [
                'household_no' => $rec->household_no,
                'household_name' => $rec->household_name,
                'is_4ps' => (bool) $rec->is_4ps,
                'member_count' => $rec->relationLoaded('members') ? $rec->members->count() : null,
            ],
            'member' => [
                'first_name' => $rec->first_name, 'middle_name' => $rec->middle_name, 'last_name' => $rec->last_name,
                'birth_date' => $rec->birth_date ? substr((string) $rec->birth_date, 0, 10) : null,
                'sex' => $rec->sex, 'relationship' => $rec->relationship,
                'civil_status' => $rec->civil_status, 'philhealth_id' => $rec->philhealth_id,
                'is_head' => (bool) $rec->is_head,
            ],
            'deworming' => [
                'deworming_type' => $rec->deworming_type, 'quantity' => $rec->quantity, 'remarks' => $rec->remarks,
            ],
            'vitamin_a' => [
                'quantity' => $rec->quantity, 'remarks' => $rec->remarks,
            ],
            default => [
                'status' => $rec->status, 'is_pregnant' => (bool) $rec->is_pregnant,
                'method_used' => $rec->method_used, 'occupation' => $rec->occupation, 'education' => $rec->education,
                'number_of_children' => $rec->number_of_children, 'monthly_income' => $rec->monthly_income,
            ],
        };
    }

    // Year-over-year view of one household's official record.
    // Official records are locked (a PHN-received record 409s on update), so
    // "what did this look like before" cannot come from a change log — each
    // calendar year produces its own copy of the household, and the story is
    // told by lining those up.
    // A household is matched across years by its natural key: same barangay,
    // same household number, same family name. Returns one entry per calendar
    // year, newest first, with that year's members and service counts.
    public static function householdHistory($rec, int $limitYears = 6): array {
        $household = $rec instanceof Household ? $rec : ($rec->member?->household ?? null);
        $family = $household?->family;
        if (!$household || !$family || !$household->household_no) {
            return ['years' => [], 'matched_by' => null];
        }

        // Same-named family, any year, in the same barangay.
        $familyIds = Family::where('barangay_id', $family->barangay_id)
            ->whereRaw('LOWER(family_name) = ?', [mb_strtolower((string) $family->family_name)])
            ->orderByDesc('calendar_year')
            ->limit($limitYears)
            ->pluck('id');

        $households = Household::whereIn('family_id', $familyIds)
            ->where('household_no', $household->household_no)
            ->with(['family', 'members'])
            ->get()
            ->keyBy('family.calendar_year');

        // L4 gate for the two closed types: a history count must exclude
        // un-received D/V rows. The received set is fetched once (year-agnostic)
        // and each row is judged against its own calendar_year by id membership,
        // so a 2025 count never absorbs a 2026 row and vice versa. The
        // family_planning count is deliberately ungated.
        // (An empty id list compiles to `0 = 1` in the query builder, i.e.
        // "match nothing" - never "no constraint".)
        $received = OfficialServiceRecords::receivedByType(null);

        $years = [];
        foreach ($households as $year => $h) {
            $memberIds = $h->members->pluck('id')->all();
            $years[] = [
                'calendar_year' => $year,
                'household_id' => $h->id,
                'household_no' => $h->household_no,
                'household_name' => $h->household_name,
                'is_4ps' => (bool) $h->is_4ps,
                'current' => $h->id === $household->id,
                'members' => $h->members->map(fn($m) => [
                    'id' => $m->id,
                    'name' => trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')),
                    'relationship' => $m->relationship,
                    'sex' => $m->sex,
                    'age_years' => $m->ageYears(),
                    'is_head' => (bool) $m->is_head,
                ])->values()->all(),
                'services' => $memberIds ? [
                    'deworming' => DewormingRecord::whereIn('member_id', $memberIds)
                        ->whereIn('id', $received['deworming'])->count(),
                    'vitamin_a' => VitaminARecord::whereIn('member_id', $memberIds)
                        ->whereIn('id', $received['vitamin_a'])->count(),
                    'family_planning' => FamilyPlanningRecord::whereIn('member_id', $memberIds)->count(),
                ] : ['deworming' => 0, 'vitamin_a' => 0, 'family_planning' => 0],
            ];
        }
        usort($years, fn($a, $b) => $b['calendar_year'] <=> $a['calendar_year']);

        return [
            'years' => $years,
            'matched_by' => 'barangay + household number + family name',
            'barangay' => $family->barangay?->name,
        ];
    }

    // The household behind any record, with every member's full detail and the
    // service records given to them. This is what makes a Household record
    // browsable: open the batch, expand a person, read their data.
    // Scoping is implicit — these rows hang off a record the caller already
    // passed the scope check on.
    public static function householdDetail($rec, int $perService = 20): ?array {
        $household = $rec instanceof Household ? $rec : ($rec->member?->household ?? null);
        if (!$household) return null;
        $household->loadMissing('family.barangay', 'members');

        $ids = $household->members->pluck('id')->all();
        // L4 gate for the two closed types. The received set is applied inside
        // the query so an un-received dose never reaches a member's array — and
        // it is applied BEFORE the per-service limit: filtering after truncation
        // would let un-received rows crowd official ones out of the kept set.
        // A null $receivedIds means "not gated" (family_planning).
        $received = OfficialServiceRecords::receivedByType(null);
        $group = function (string $class, string $order, ?array $receivedIds = null) use ($ids, $perService) {
            if (!$ids) return collect();
            $q = $class::whereIn('member_id', $ids);
            if ($receivedIds !== null) {
                // No received row of this type means no match at all, not "no
                // constraint" — so skip the query rather than lean on the ORM.
                if (!$receivedIds) return collect();
                $q->whereIn('id', $receivedIds);
            }
            return $q->orderByDesc($order)->limit($perService * max(1, count($ids)))->get();
        };
        $byMember = [
            'deworming' => $group(DewormingRecord::class, 'date_given', $received['deworming'])->groupBy('member_id'),
            'vitamin_a' => $group(VitaminARecord::class, 'date_given', $received['vitamin_a'])->groupBy('member_id'),
            'family_planning' => $group(FamilyPlanningRecord::class, 'created_at')->groupBy('member_id'),
        ];

        $servicesFor = function ($memberId) use ($byMember, $perService) {
            $out = [];
            foreach ($byMember as $type => $grouped) {
                $out[$type] = $grouped->get($memberId, collect())->take($perService)
                    ->map(fn($r) => self::detail($type, $r) + ['date' => self::dateFor($type, $r)])
                    ->values()->all();
            }
            return $out;
        };

        return [
            'id' => $household->id,
            'household_no' => $household->household_no,
            'household_name' => $household->household_name,
            'is_4ps' => (bool) $household->is_4ps,
            'family' => $household->family?->family_name,
            'purok' => $household->family?->purok,
            'barangay' => $household->family?->barangay?->name,
            'members' => $household->members->map(function ($m) use ($servicesFor) {
                return [
                    'id' => $m->id,
                    'name' => trim(($m->first_name ?? '') . ' ' . ($m->last_name ?? '')),
                    'detail' => self::detail('member', $m),
                    'age_years' => $m->ageYears(),
                    'is_head' => (bool) $m->is_head,
                    'services' => $servicesFor($m->id),
                ];
            })->values()->all(),
        ];
    }

    public static function row(string $type, $rec): array {
        $ctx = self::contextFor($rec);
        return [
            'record_type' => $type,
            'record_id' => $rec->id,
            // Owning member, so service rows can nest under their person.
            'member_id' => $rec instanceof Member ? $rec->id : ($rec->member_id ?? null),
            'date' => self::dateFor($type, $rec),
            'member' => self::memberName($rec),
            'detail' => self::detail($type, $rec),
        ] + $ctx;
    }

    // Expand a submission's stored (record_type, record_id) pairs into readable
    // rows. Records that no longer resolve are returned as tombstones rather
    // than dropped, so a reviewer can see something was removed from the batch.
    public static function hydrateItems(Collection $items): array {
        $byType = [];
        foreach ($items as $it) $byType[$it->record_type][] = $it->record_id;

        $models = [];
        foreach ($byType as $type => $ids) {
            $class = self::modelFor($type);
            if (!$class) continue;
            $q = $class::query();
            if ($type === 'household') $q->with(['family.barangay', 'members']);
            elseif ($type === 'member') $q->with(['household.family.barangay']);
            else $q->with(['member.household.family.barangay']);
            foreach ($q->whereIn('id', $ids)->get() as $m) $models[$type][$m->id] = $m;
        }

        $rows = [];
        foreach ($items as $it) {
            $rec = $models[$it->record_type][$it->record_id] ?? null;
            if (!$rec) {
                $rows[] = [
                    'record_type' => $it->record_type, 'record_id' => $it->record_id,
                    'member_id' => null, 'missing' => true,
                    'date' => null, 'member' => null, 'detail' => [],
                    'family' => null, 'family_id' => null, 'household' => null, 'household_id' => null,
                    'barangay' => null, 'purok' => null, 'calendar_year' => null,
                ];
                continue;
            }
            $rows[] = self::row($it->record_type, $rec);
        }
        return $rows;
    }
}
