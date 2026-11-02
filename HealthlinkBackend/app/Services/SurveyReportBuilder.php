<?php
namespace App\Services;
use App\Models\Family;
use App\Models\Household;
use App\Models\Member;

// Builds the five survey datasets from officially received records (§11, §17).
// Each returns ['columns' => [[key, label], ...], 'rows' => [...], 'meta' => [...]]
// so the preview table, the Excel export and the PDF all read one shape.
class SurveyReportBuilder {
    public function __construct(private ReportScope $scope) {}

    public function build(string $report, array $f): array {
        $year = $f['calendar_year'];
        $received = $this->scope->received($year);

        return match ($report) {
            'household' => $this->householdSurvey($f, $received),
            'family_planning' => $this->familyPlanning($f, $received),
            'wra' => $this->wra($f),
            'masterlist' => $this->masterlist($f, $received),
            'deworming_vitamin_a' => $this->dewormingVitaminA($f, array_merge(
                $received,
                \App\Services\OfficialServiceRecords::receivedByType($year),
            )),
            'eligible_members' => $this->eligibleMembers($f),
            default => abort(404, 'Unknown report.'),
        };
    }

    /** Filters applied to the Household query by every household-level report. */
    private function householdQuery(array $f, array $received): \Illuminate\Database\Eloquent\Builder {
        $ids = $this->scope->allowedBarangayIds($f);
        return Household::with(['barangay', 'cluster', 'sanitationTypes', 'waterSource', 'families.members'])
            ->whereIn('id', $this->officialHouseholdIds($received))
            ->where('calendar_year', $f['calendar_year'])
            ->when(is_array($ids), fn($q) => $ids ? $q->whereIn('barangay_id', $ids) : $q->whereRaw('1=0'))
            ->when($f['purok'], fn($q) => $q->where('purok', $f['purok']))
            ->when($f['bhw_user_id'], fn($q) => $q->where('created_by', $f['bhw_user_id']))
            // Matches the Households page search: household number/name or
            // family name. Grouped so the OR cannot escape the scope clauses.
            ->when($f['search'], fn($q) => $q->where(fn($x) => $x
                ->where('household_no', 'like', "%{$f['search']}%")
                ->orWhere('household_name', 'like', "%{$f['search']}%")
                ->orWhereHas('families', fn($y) => $y->where('family_name', 'like', "%{$f['search']}%"))))
            ->orderBy('barangay_id')->orderBy('purok')->orderBy('household_no');
    }

    // Households made official by a received submission.
    // Submissions carry household and member items, not family items, so a
    // received family item is resolved up to its household.
    private function officialHouseholdIds(array $received): array {
        $ids = $received['household'] ?? [];
        $memberIds = $received['member'] ?? [];
        foreach ([
            ['deworming', \App\Models\DewormingRecord::class],
            ['vitamin_a', \App\Models\VitaminARecord::class],
            ['family_planning', \App\Models\FamilyPlanningRecord::class],
        ] as [$type, $class]) {
            if (!empty($received[$type])) {
                $memberIds = array_merge($memberIds, $class::whereIn('id', $received[$type])->pluck('member_id')->all());
            }
        }
        $familyIds = $received['family'] ?? [];
        if ($memberIds) {
            $familyIds = array_merge($familyIds, Member::whereIn('id', array_values(array_unique($memberIds)))->pluck('family_id')->all());
        }
        if ($familyIds) {
            $ids = array_merge($ids, Family::whereIn('id', array_values(array_unique($familyIds)))->pluck('household_id')->all());
        }
        return array_values(array_unique($ids));
    }

    // ------------------------------------------------------------------
    // 1. Household survey
    // ------------------------------------------------------------------
    private function householdSurvey(array $f, array $received): array {
        $types = \App\Models\EnvironmentalSanitationType::pluck('slug', 'id');
        // Report column order, keyed by the sanitation slug the survey asks for.
        $sanCols = [
            'vegetable-garden' => 'Vegetable Garden',
            'herbal-garden' => 'Herbal Garden',
            'flower-garden' => 'Flower Garden',
            'blind-drainage' => 'Blind Drainage',
            'compost' => 'Compost Pit',
            'trash-can' => 'Trash Can',
            'sanitary-toilet' => 'Sanitary Toilet',
            'iodized-salt' => 'Iodized Salt',
        ];

        // Barangay and midwife are printed once in the report header, not
        // repeated on every row.
        $columns = [
            ['purok', 'Purok'],
            ['head', 'Name of Household Head'],
            ['male', 'Total Male'],
            ['female', 'Total Female'],
            ['total_members', 'Total Family Members'],
            ['families', 'Families'],
        ];
        foreach ($sanCols as $slug => $label) $columns[] = [$slug, $label];
        $columns[] = ['water_source', 'Water Source'];

        $rows = $this->householdQuery($f, $received)->get()->map(function ($hh) use ($types, $sanCols) {
            $members = $hh->families->flatMap(fn($fam) => $fam->members);
            $held = $types->keys()->filter(fn($tid) => $hh->sanitationTypes->contains('id', $tid))->map(fn($tid) => $types[$tid]);
            $row = [
                'barangay' => $hh->barangay?->name,
                'midwife' => $this->scope->rhmNameForFamily($hh),
                'purok' => $hh->purok,
                'head' => $this->headName($members),
                'male' => $members->where('sex', 'Male')->count(),
                'female' => $members->where('sex', 'Female')->count(),
                'total_members' => $members->count(),
                'families' => $hh->families->count(),
            ];
            // "With or without" — a household either has the feature or does not.
            foreach (array_keys($sanCols) as $slug) $row[$slug] = $held->contains($slug) ? 'With' : 'Without';
            $row['water_source'] = $hh->waterSource?->code ? $hh->waterSource->code . ' - ' . $hh->waterSource->label : '';
            return $row;
        })->all();

        return ['columns' => $columns, 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    // ------------------------------------------------------------------
    // 2. Family Planning survey
    // ------------------------------------------------------------------
    private function familyPlanning(array $f, array $received): array {
        $recIds = $received['family_planning'] ?? [];
        $q = \App\Models\FamilyPlanningRecord::with(['member.family.household.barangay', 'partner'])
            ->whereIn('id', $recIds)
            ->where('calendar_year', $f['calendar_year'])
            ->when($f['status'], fn($q) => $q->where('status', $f['status']));
        $rows = $this->applyMemberScope($q, $f)->get()->map(function ($r) {
            $m = $r->member;
            $household = $m?->family?->household;
            $husband = $this->husbandOf($m);
            return [
                'bhw' => $household?->created_by ? $this->scope->bhwName($household->created_by) : null,
                'rhm' => $household ? $this->scope->rhmNameForFamily($household) : null,
                'purok' => $household?->purok,
                'name' => $m ? trim($m->first_name . ' ' . $m->last_name) : null,
                'age' => $m?->ageYears(),
                'birthdate' => $m?->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                'occupation' => $r->occupation,
                'method_used' => $r->method_used,
                'education' => $r->education,
                'husband_name' => $husband ? trim($husband->first_name . ' ' . $husband->last_name) : null,
                'husband_age' => $husband?->ageYears(),
                'husband_birthdate' => $husband?->birth_date ? substr((string) $husband->birth_date, 0, 10) : null,
                'husband_education' => $husband?->education,
                'children' => $r->number_of_children,
                'monthly_income' => $r->monthly_income,
            ];
        })->all();

        return ['columns' => [
            ['bhw', 'Name of BHW'],
            ['rhm', 'Name of Midwife'],
            ['purok', 'Purok'],
            ['name', 'Name'],
            ['age', 'Age'],
            ['birthdate', 'Date of Birth'],
            ['occupation', 'Occupation'],
            ['method_used', 'Method Used'],
            ['education', 'Education'],
            ['husband_name', 'Name of Husband'],
            ['husband_age', 'Husband Age'],
            ['husband_birthdate', 'Husband Date of Birth'],
            ['children', 'No. of Children'],
            ['monthly_income', 'Monthly Income'],
        ], 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    // A woman's husband is the male member of her family recorded as such,
    // not the partner_member_id pointer. Matched case-insensitively because
    // relationship is free text typed by the BHW.
    private function husbandOf(?Member $member): ?Member {
        if (!$member?->family_id) return null;
        return Member::where('family_id', $member->family_id)
            ->where('sex', 'Male')
            ->whereRaw('LOWER(relationship) IN (?, ?)', ['husband', 'spouse'])
            ->orderByDesc('is_head')->orderBy('id')->first();
    }

    // ------------------------------------------------------------------
    // 3. WRA
    // ------------------------------------------------------------------
    private function wra(array $f): array {
        // The roster is the WRA cohort itself, not the Family Planning queue:
        // a received household is enough, even when no FP survey exists yet.
        // Any FP record (received or still working) supplies the optional
        // status/method detail on the row.
        $year = $f['calendar_year'];
        $householdIds = \App\Services\OfficialScope::householdIds($year);
        if (empty($householdIds)) {
            return ['columns' => $this->wraColumns(), 'rows' => [], 'meta' => $this->meta($f)];
        }

        // The canonical WRA window (age 10–49).
        $upper = now()->subYears(10)->toDateString();
        $lower = now()->subYears(50)->toDateString();
        $q = Member::with([
                'family.household.barangay',
                'familyPlanningRecords' => fn($w) => $w->where('calendar_year', $year)
                    ->orderByDesc('id'),
            ])
            ->whereHas('family.household', fn($w) => $w->whereIn('id', $householdIds)
                ->where('calendar_year', $year))
            ->where('sex', 'Female')
            ->whereNotNull('birth_date')
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower)
            ->when($f['status'], fn($w) => $w->whereHas('familyPlanningRecords',
                fn($x) => $x->where('calendar_year', $year)->where('status', $f['status'])));

        $n = 0;
        $rows = $this->applyMemberScope($q, $f, 'family.household', null)
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->get()
            ->map(function ($m) use (&$n) {
                $fp = $m->familyPlanningRecords->first();
                return [
                    'no' => ++$n,
                    'name' => trim(preg_replace('/\s+/', ' ', "{$m->first_name} {$m->middle_name} {$m->last_name}")),
                    'birthdate' => $m->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                    'age' => $m->ageYears(),
                    'civil_status' => $m->civil_status,
                    'fp_status' => $fp ? $fp->status . ($fp->method_used ? " - {$fp->method_used}" : '') : '',
                    'pregnant' => $fp ? ($fp->is_pregnant ? 'Yes' : 'No') : '',
                    'method' => $fp?->method_used,
                    'year' => $fp?->calendar_year,
                ];
            })->all();

        return ['columns' => $this->wraColumns(), 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    private function wraColumns(): array {
        return [
            ['no', 'No.'], ['name', 'Name'], ['birthdate', 'Birthdate'], ['age', 'Age'],
            ['civil_status', 'Civil Status'], ['fp_status', 'Family Planning'], ['pregnant', 'Pregnant'],
            ['method', 'Method'], ['year', 'Year'],
        ];
    }

    // Eligible member roster behind the Deworming and Vitamin A pages. The same
    // receipt-date eligibility and scope as EligibleMembersController, exported
    // as-is.
    private function eligibleMembers(array $f): array {
        $types = !empty($f['service']) ? [$f['service']] : ['deworming', 'vitamin_a'];
        $dates = \App\Services\EligibleMembers::receivedHouseholds($f['calendar_year'], $f['period'] ?? null);
        if (empty($dates)) {
            return ['columns' => $this->eligibleColumns(), 'rows' => [], 'meta' => $this->meta($f)];
        }
        $reference = \App\Services\EligibleMembers::referenceDate($f['calendar_year'], $f['period'] ?? null);

        // Scope the receipt map to the caller's barangays/purok/BHW before
        // querying members, so an out-of-scope household never contributes.
        $allowed = $this->scope->allowedBarangayIds($f);
        $scopedIds = Household::whereIn('id', array_keys($dates))
            ->when(is_array($allowed), fn($q) => $allowed ? $q->whereIn('barangay_id', $allowed) : $q->whereRaw('1 = 0'))
            ->when($f['purok'], fn($q) => $q->where('purok', $f['purok']))
            ->when($f['bhw_user_id'], fn($q) => $q->where('created_by', $f['bhw_user_id']))
            ->pluck('id')->all();
        $dates = array_intersect_key($dates, array_flip($scopedIds));

        $rows = [];
        $n = 0;
        foreach ($types as $type) {
            $members = \App\Services\EligibleMembers::members($type, $dates, $f['search'] ?? null, $reference)
                ->sortBy(fn($m) => (string) $m->birth_date);
            foreach ($members as $m) {
                $h = $m->family?->household;
                $rows[] = [
                    'no' => ++$n,
                    'service' => $type === 'deworming' ? 'Deworming' : 'Vitamin A',
                    'name' => trim($m->first_name . ' ' . $m->last_name),
                    'birthdate' => $m->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                    'age' => $type === 'deworming' ? $m->ageYears($reference) . ' years' : $m->ageMonths($reference) . ' months',
                    'sex' => $m->sex,
                    'barangay' => $h?->barangay?->name,
                    'purok' => $h?->purok,
                    'household' => $h?->household_name,
                    'family' => $m->family?->family_name,
                ];
            }
        }
        return ['columns' => $this->eligibleColumns(), 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    private function eligibleColumns(): array {
        return [
            ['no', 'No.'], ['service', 'Service'], ['name', 'Name'], ['birthdate', 'Birthdate'],
            ['age', 'Age'], ['sex', 'Sex'], ['barangay', 'Barangay'], ['purok', 'Purok'],
            ['household', 'Household'], ['family', 'Family'],
        ];
    }

    // ------------------------------------------------------------------
    // 4. Household masterlisting
    // ------------------------------------------------------------------
    private function masterlist(array $f, array $received): array {
        // Built once, not per household — this used to re-query every FP record
        // inside the loop.
        $fpByMember = [];
        if (!empty($received['family_planning'])) {
            foreach (\App\Models\FamilyPlanningRecord::whereIn('id', $received['family_planning'])->get() as $rec) {
                $fpByMember[$rec->member_id] = $rec;
            }
        }
        // One row per member, because the masterlist is a household roster used
        // for field follow-up. The family name identifies the family group;
        // PhilHealth, civil status and family planning are member-level answers.
        $rows = $this->householdQuery($f, $received)->get()->flatMap(function ($hh) use ($fpByMember) {
            return $hh->families->flatMap(function ($fam) use ($hh, $fpByMember) {
                return $fam->members->map(function ($m) use ($hh, $fam, $fpByMember) {
                    $name = trim(preg_replace('/\s+/', ' ', "{$m->first_name} {$m->middle_name} {$m->last_name}"));
                    return [
                        'purok' => $hh->purok,
                        'household_no' => $hh->household_no,
                        'family' => $fam->family_name,
                        'name' => $name,
                        'birthdate' => $m->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                        'age' => $m->birth_date ? $m->ageYears() : null,
                        'sex' => $m->sex,
                        'relationship' => $m->relationship,
                        'philhealth' => $m->philhealth_id,
                        'civil_status' => $m->civil_status,
                        'fp' => $fpByMember[$m->id]->method_used ?? '',
                        'is_4ps' => $fam->is_4ps ? 'Yes' : 'No',
                    ];
                });
            });
        })->values()->all();

        // Barangay, BHW, midwife and year stay in the report header. Purok and
        // household number are now columns because each row is one member.
        return ['columns' => [
            ['purok', 'Purok'], ['household_no', 'HH no.'], ['family', 'Family Group'],
            ['name', 'Member Name'], ['birthdate', 'Birthdate'], ['age', 'Age'], ['sex', 'Sex'],
            ['relationship', 'Relationship to Head'], ['philhealth', 'Philhealth No.'],
            ['civil_status', 'Civil Status'], ['fp', 'Family Planning'], ['is_4ps', '4ps'],
        ], 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    // ------------------------------------------------------------------
    // 5. Deworming & Vitamin A
    // ------------------------------------------------------------------
    private function dewormingVitaminA(array $f, array $received): array {
        $rows = [];
        // The combined report is one dataset, but exporting from /deworming
        // should not hand you Vitamin A rows too.
        $services = ['deworming' => 'Deworming', 'vitamin_a' => 'Vitamin A'];
        if ($f['service'] ?? null) $services = [$f['service'] => $services[$f['service']]];

        foreach ($services as $type => $label) {
            $model = $type === 'deworming' ? \App\Models\DewormingRecord::class : \App\Models\VitaminARecord::class;
            $q = $model::with(['member.family.household.barangay'])
                ->whereIn('id', $received[$type] ?? [])
                ->where('calendar_year', $f['calendar_year'])
                ->when($f['round'], fn($x) => $x->where('round', $f['round']));
            foreach ($this->applyMemberScope($q, $f)->get() as $r) {
                $m = $r->member;
                $household = $m?->family?->household;
                $rows[] = [
                    'service' => $label,
                    // Deworming and Vitamin A are semiannual, so a child given
                    // both rounds in one year appears twice. Without the round
                    // and the date the two rows are indistinguishable.
                    'round' => ($r->round ?? 1) == 2 ? '2nd Round' : '1st Round',
                    'date_given' => $r->date_given ? substr((string) $r->date_given, 0, 10) : null,
                    'barangay' => $household?->barangay?->name,
                    'purok' => $household?->purok,
                    'bhw' => $household?->created_by ? $this->scope->bhwName($household->created_by) : null,
                    'midwife' => $household ? $this->scope->rhmNameForFamily($household) : null,
                    'year' => $household?->calendar_year,
                    'name' => $m ? trim($m->first_name . ' ' . $m->last_name) : null,
                    'birthdate' => $m?->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                    'age' => $m?->ageYears(),
                    'sex' => $m?->sex,
                ];
            }
        }

        return ['columns' => [
            ['service', 'Service'], ['round', 'Round'], ['date_given', 'Date Given'],
            ['barangay', 'Barangay'], ['purok', 'Purok'],
            ['bhw', 'Name of BHW'], ['midwife', 'Name of Midwife'], ['year', 'Calendar Year'],
            ['name', 'Name'], ['birthdate', 'Birthdate'], ['age', 'Age'], ['sex', 'Sex'],
        ], 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    // ------------------------------------------------------------------
    private function headName($members): ?string {
        $head = $members->firstWhere('is_head', true) ?: $members->first();
        return $head ? trim($head->first_name . ' ' . $head->last_name) : null;
    }

    // Applies barangay / purok / cluster filters to a member-scoped query.
    // $memberPath is the relation path from the query root to the member:
    // service-record reports pass the default 'member', while the WRA report's
    // query root already is Member and passes null so the name match applies
    // directly instead of through a relation that does not exist there.
    private function applyMemberScope($q, array $f, string $householdPath = 'member.family.household', ?string $memberPath = 'member') {
        $ids = $this->scope->allowedBarangayIds($f);
        return $q
            ->when(is_array($ids), fn($x) => $ids ? $x->whereHas($householdPath, fn($y) => $y->whereIn('barangay_id', $ids)) : $x->whereRaw('1=0'))
            ->when($f['purok'], fn($x) => $x->whereHas($householdPath, fn($y) => $y->where('purok', $f['purok'])))
            ->when($f['bhw_user_id'], fn($x) => $x->whereHas($householdPath, fn($y) => $y->where('created_by', $f['bhw_user_id'])))
            ->when($f['search'], function ($x) use ($f, $memberPath) {
                $name = fn($y) => $y
                    ->where('first_name', 'like', "%{$f['search']}%")
                    ->orWhere('last_name', 'like', "%{$f['search']}%");
                return $memberPath ? $x->whereHas($memberPath, $name) : $x->where($name);
            });
    }

    private function meta(array $f): array {
        // Describes the scope that was really applied, not just the filters
        // that happened to be set — see ReportScope::describe().
        return array_merge([
            'calendar_year' => $f['calendar_year'],
            'generated_at' => now()->toDateTimeString(),
            'official_only' => true,
        ], $this->scope->describe($f));
    }
}
