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
            'wra' => $this->wra($f, $received),
            'masterlist' => $this->masterlist($f, $received),
            'deworming_vitamin_a' => $this->dewormingVitaminA($f, $received),
            default => abort(404, 'Unknown report.'),
        };
    }

    /** Filters applied to the Family query by every family-level report. */
    private function familyQuery(array $f, array $received): \Illuminate\Database\Eloquent\Builder {
        $ids = $this->scope->allowedBarangayIds($f);
        return Family::with(['barangay', 'cluster', 'sanitationTypes', 'waterSource', 'households.members'])
            ->whereIn('id', $this->officialFamilyIds($received))
            ->where('calendar_year', $f['calendar_year'])
            ->when(is_array($ids), fn($q) => $ids ? $q->whereIn('barangay_id', $ids) : $q->whereRaw('1=0'))
            ->when($f['purok'], fn($q) => $q->where('purok', $f['purok']))
            ->when($f['bhw_user_id'], fn($q) => $q->where('created_by', $f['bhw_user_id']))
            ->orderBy('barangay_id')->orderBy('purok')->orderBy('family_name');
    }

    // Families made official by a received submission.
    // Submissions carry household and member items, not family items, so the
    // family rows have to be derived from whatever the batch actually contains —
    // filtering on received['family'] alone returned nothing at all in practice.
    private function officialFamilyIds(array $received): array {
        $ids = $received['family'] ?? [];
        if (empty($ids)) {
            if (!empty($received['household'])) {
                $ids = Household::whereIn('id', $received['household'])->pluck('family_id')->all();
            }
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
            if ($memberIds) {
                $hhIds = Member::whereIn('id', array_values(array_unique($memberIds)))->pluck('household_id')->all();
                $ids = array_merge($ids, Household::whereIn('id', $hhIds)->pluck('family_id')->all());
            }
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

        $columns = [
            ['barangay', 'Barangay'],
            ['midwife', 'Name of Midwife'],
            ['purok', 'Purok'],
            ['head', 'Name of Household Head'],
            ['male', 'Total Male'],
            ['female', 'Total Female'],
            ['total_members', 'Total Members'],
            ['households', 'Households'],
        ];
        foreach ($sanCols as $slug => $label) $columns[] = [$slug, $label];
        $columns[] = ['water_source', 'Water Source'];

        $rows = $this->familyQuery($f, $received)->get()->map(function ($fam) use ($types, $sanCols) {
            $members = $fam->households->flatMap(fn($h) => $h->members);
            $held = $types->keys()->filter(fn($tid) => $fam->sanitationTypes->contains('id', $tid))->map(fn($tid) => $types[$tid]);
            $row = [
                'barangay' => $fam->barangay?->name,
                'midwife' => $this->scope->rhmNameForFamily($fam),
                'purok' => $fam->purok,
                'head' => $this->headName($members),
                'male' => $members->where('sex', 'Male')->count(),
                'female' => $members->where('sex', 'Female')->count(),
                'total_members' => $members->count(),
                'households' => $fam->households->count(),
            ];
            // "With or without" — a family either has the feature or does not.
            foreach (array_keys($sanCols) as $slug) $row[$slug] = $held->contains($slug) ? 'With' : 'Without';
            $row['water_source'] = $fam->waterSource?->code ? $fam->waterSource->code . ' - ' . $fam->waterSource->label : '';
            return $row;
        })->all();

        return ['columns' => $columns, 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    // ------------------------------------------------------------------
    // 2. Family Planning survey
    // ------------------------------------------------------------------
    private function familyPlanning(array $f, array $received): array {
        $recIds = $received['family_planning'] ?? [];
        $q = \App\Models\FamilyPlanningRecord::with(['member.household.family.barangay', 'partner'])
            ->whereIn('id', $recIds)
            ->where('calendar_year', $f['calendar_year']);
        $rows = $this->applyMemberScope($q, $f)->get()->map(function ($r) {
            $m = $r->member;
            $husband = $this->husbandOf($m);
            return [
                'bhw' => $m?->household?->family?->created_by ? $this->scope->bhwName($m->household->family->created_by) : null,
                'rhm' => $m?->household?->family ? $this->scope->rhmNameForFamily($m->household->family) : null,
                'purok' => $m?->household?->family?->purok,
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
            ['husband_education', 'Husband Education'],
            ['children', 'No. of Children'],
            ['monthly_income', 'Monthly Income'],
        ], 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    // A woman's husband is the male member of her household recorded as such,
    // not the partner_member_id pointer. Matched case-insensitively because
    // relationship is free text typed by the BHW.
    private function husbandOf(?Member $member): ?Member {
        if (!$member?->household_id) return null;
        return Member::where('household_id', $member->household_id)
            ->where('sex', 'Male')
            ->whereRaw('LOWER(relationship) IN (?, ?)', ['husband', 'spouse'])
            ->orderByDesc('is_head')->orderBy('id')->first();
    }

    // ------------------------------------------------------------------
    // 3. WRA
    // ------------------------------------------------------------------
    private function wra(array $f, array $received): array {
        $memberIds = $received['member'] ?? [];
        if (!empty($received['household'])) {
            $memberIds = array_merge($memberIds, Member::whereIn('household_id', $received['household'])->pluck('id')->all());
        }
        $memberIds = array_values(array_unique($memberIds));
        if (empty($memberIds)) return ['columns' => $this->wraColumns(), 'rows' => [], 'meta' => $this->meta($f)];

        // The canonical WRA window (contracts/wra.yaml → x-wra-window-rule):
        // age 10–49, so birth_date <= now-10y (in on her 10th birthday) and
        // birth_date > now-50y (out on her 50th birthday).
        $upper = now()->subYears(10)->toDateString();
        $lower = now()->subYears(50)->toDateString();
        $q = Member::with(['household.family.barangay'])
            ->whereIn('id', $memberIds)
            ->where('sex', 'Female')
            ->whereNotNull('birth_date')
            ->whereDate('birth_date', '<=', $upper)
            ->whereDate('birth_date', '>', $lower);

        // Family-planning status comes from the received FP record for the year.
        $fpByMember = [];
        if (!empty($received['family_planning'])) {
            foreach (\App\Models\FamilyPlanningRecord::whereIn('id', $received['family_planning'])->get() as $rec) {
                $fpByMember[$rec->member_id] = $rec;
            }
        }

        $n = 0;
        // The WRA query root already is Member, so `search` matches at the root
        // (no whereHas on a relation this model does not have).
        $rows = $this->applyMemberScope($q, $f, 'household.family', null)->get()->map(function ($m) use ($fpByMember, &$n) {
            $fp = $fpByMember[$m->id] ?? null;
            $status = 'Non-user';
            if ($fp?->status === 'User') {
                $status = 'User' . ($fp->method_used ? " - {$fp->method_used}" : '');
            }
            return [
                'no' => ++$n,
                'name' => trim($m->first_name . ' ' . $m->last_name),
                'birthdate' => $m->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                'age' => $m->ageYears(),
                'civil_status' => $m->civil_status,
                'fp_status' => $status,
                'pregnant' => $fp?->is_pregnant ? 'Yes' : 'No',
            ];
        })->all();

        return ['columns' => $this->wraColumns(), 'rows' => $rows, 'meta' => $this->meta($f)];
    }

    private function wraColumns(): array {
        return [
            ['no', 'No.'], ['name', 'Name'], ['birthdate', 'Birthdate'], ['age', 'Age'],
            ['civil_status', 'Civil Status'], ['fp_status', 'Family Planning'], ['pregnant', 'Pregnant'],
        ];
    }

    // ------------------------------------------------------------------
    // 4. Household masterlisting
    // ------------------------------------------------------------------
    private function masterlist(array $f, array $received): array {
        // Built once, not per family — this used to re-query every FP record
        // inside the family loop.
        $fpByMember = [];
        if (!empty($received['family_planning'])) {
            foreach (\App\Models\FamilyPlanningRecord::whereIn('id', $received['family_planning'])->get() as $rec) {
                $fpByMember[$rec->member_id] = $rec;
            }
        }
        $rows = $this->familyQuery($f, $received)->get()->flatMap(function ($fam) use ($fpByMember) {
            return $fam->households->flatMap(function ($hh) use ($fam, $fpByMember) {
                return $hh->members->map(function ($m) use ($fam, $hh, $fpByMember) {
                    $fp = $fpByMember[$m->id] ?? null;
                    return [
                        'barangay' => $fam->barangay?->name,
                        'purok' => $fam->purok,
                        'bhw' => $fam->created_by ? \App\Models\User::find($fam->created_by)?->name : null,
                        'midwife' => $this->scope->rhmNameForFamily($fam),
                        'year' => $fam->calendar_year,
                        'philhealth' => $m->philhealth_id,
                        'household' => $hh->household_name ?: $hh->household_no,
                        'head_name' => $this->headName($hh->members),
                        'birthdate' => $m->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                        'age' => $m->ageYears(),
                        'sex' => $m->sex,
                        'relationship' => $m->relationship,
                        'status' => $m->civil_status,
                        'fp' => $fp?->status ?? 'Non-user',
                        'is_4ps' => $hh->is_4ps ? 'Yes' : 'No',
                    ];
                });
            });
        })->values()->all();

        return ['columns' => [
            ['barangay', 'Barangay'], ['purok', 'Purok'], ['bhw', 'Name of BHW'],
            ['midwife', 'Name of Midwife'], ['year', 'Calendar Year'],
            ['philhealth', 'Philhealth #'], ['household', 'Name of Household'],
            ['birthdate', 'Birthdate (Head)'], ['age', 'Age'], ['sex', 'Sex'],
            ['relationship', 'Relationship'], ['status', 'Status'],
            ['fp', 'Family Planning'], ['is_4ps', '4Ps'],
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
            $q = $model::with(['member.household.family.barangay'])
                ->whereIn('id', $received[$type] ?? [])
                ->where('calendar_year', $f['calendar_year'])
                ->when($f['round'], fn($x) => $x->where('round', $f['round']));
            foreach ($this->applyMemberScope($q, $f)->get() as $r) {
                $m = $r->member;
                $rows[] = [
                    'service' => $label,
                    // Deworming and Vitamin A are semiannual, so a child given
                    // both rounds in one year appears twice. Without the round
                    // and the date the two rows are indistinguishable.
                    'round' => ($r->round ?? 1) == 2 ? '2nd Round' : '1st Round',
                    'date_given' => $r->date_given ? substr((string) $r->date_given, 0, 10) : null,
                    'barangay' => $m?->household?->family?->barangay?->name,
                    'purok' => $m?->household?->family?->purok,
                    'bhw' => $m?->household?->family?->created_by ? $this->scope->bhwName($m->household->family->created_by) : null,
                    'midwife' => $m?->household?->family ? $this->scope->rhmNameForFamily($m->household->family) : null,
                    'year' => $m?->household?->family?->calendar_year,
                    'name' => $m ? trim($m->first_name . ' ' . $m->last_name) : null,
                    'birthdate' => $m?->birth_date ? substr((string) $m->birth_date, 0, 10) : null,
                    'age' => $m->ageYears(),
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
    private function applyMemberScope($q, array $f, string $familyPath = 'member.household.family', ?string $memberPath = 'member') {
        $ids = $this->scope->allowedBarangayIds($f);
        return $q
            ->when(is_array($ids), fn($x) => $ids ? $x->whereHas($familyPath, fn($y) => $y->whereIn('barangay_id', $ids)) : $x->whereRaw('1=0'))
            ->when($f['purok'], fn($x) => $x->whereHas($familyPath, fn($y) => $y->where('purok', $f['purok'])))
            ->when($f['bhw_user_id'], fn($x) => $x->whereHas($familyPath, fn($y) => $y->where('created_by', $f['bhw_user_id'])))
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