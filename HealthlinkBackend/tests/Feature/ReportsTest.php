<?php
namespace Tests\Feature;
use App\Models\Barangay;
use App\Models\Cluster;
use App\Models\DewormingRecord;
use App\Models\Family;
use App\Models\FamilyPlanningRecord;
use App\Models\Household;
use App\Models\Member;
use App\Models\Role;
use App\Models\Submission;
use App\Models\User;
use App\Models\WaterSourceType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase {
    use RefreshDatabase;

    private $bhw; private $head; private $rhm; private $phn; private $barangay;
    private $family; private $household; private $wife; private $husband; private $child;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(\Database\Seeders\ReferenceSeeder::class);
        $this->seed(\Database\Seeders\OrgSeeder::class);

        $mk = fn($r) => User::factory()->create(['role_id' => Role::where('slug', $r)->first()->id]);
        $this->bhw = $mk('bhw');
        $this->head = $mk('bhw-head');
        $this->rhm = $mk('rhm');
        $this->phn = $mk('phn');

        $this->barangay = Barangay::first();
        $this->bhw->barangays()->attach($this->barangay->id, ['purok' => 'Purok 1']);
        $this->head->barangays()->attach($this->barangay->id, ['purok' => null]);
        $this->rhm->clusters()->attach($this->barangay->cluster_id);

        $source = WaterSourceType::where('code', '1')->first();
        $this->household = Household::create([
            'household_no' => 'HH-RP', 'household_name' => 'Report Family', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'water_source_id' => $source->id,
            'barangay_id' => $this->barangay->id, 'cluster_id' => $this->barangay->cluster_id,
            'created_by' => $this->bhw->id,
        ]);
        $veg = \App\Models\EnvironmentalSanitationType::where('slug', 'vegetable-garden')->first();
        $salt = \App\Models\EnvironmentalSanitationType::where('slug', 'iodized-salt')->first();
        $this->household->sanitationTypes()->attach([$veg->id, $salt->id]);

        $this->family = Family::create([
            'household_id' => $this->household->id, 'family_name' => 'Report HH', 'is_4ps' => true,
        ]);
        $mk2 = function ($name, $sex, $age, $rel, $head = false) {
            return Member::create([
                'family_id' => $this->family->id, 'first_name' => $name, 'last_name' => 'Report',
                'birth_date' => now()->subYears($age)->toDateString(), 'sex' => $sex,
                'relationship' => $rel, 'civil_status' => 'Married', 'philhealth_id' => 'PH-' . $name, 'is_head' => $head,
            ]);
        };
        $this->wife = $mk2('Ana', 'Female', 30, 'Head', true);
        $this->husband = $mk2('Ben', 'Male', 33, 'Husband');
        $this->child = $mk2('Cara', 'Female', 6, 'Daughter');

        FamilyPlanningRecord::create([
            'member_id' => $this->wife->id, 'calendar_year' => 2026, 'status' => 'User',
            'method_used' => 'Pills', 'occupation' => 'Farmer', 'education' => 'High school',
            'number_of_children' => 2, 'monthly_income' => 8500, 'barangay_id' => $this->barangay->id,
        ]);
        DewormingRecord::create([
            'member_id' => $this->child->id, 'date_given' => now()->toDateString(),
            'deworming_type' => 'Albendazole', 'quantity' => '1', 'calendar_year' => 2026,
            'barangay_id' => $this->barangay->id,
        ]);

        $this->makeOfficial();
    }

    // Everything created above becomes official, which is the only state the
    // reports can ever see. Service records need their household official first,
    // so this is two batches rather than one.
    private function makeOfficial(): void {
        $run = function (array $items) {
            $s = $this->actingAs($this->bhw, 'sanctum')->postJson('/api/submissions', [
                'barangay_id' => $this->barangay->id, 'calendar_year' => 2026, 'items' => $items,
            ])->assertCreated()->json('data');
            foreach ([[$this->bhw, 'submit'], [$this->head, 'forward'], [$this->rhm, 'forward'], [$this->phn, 'receive']] as [$actor, $action]) {
                $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
            }
        };
        $run([
            ['record_type' => 'household', 'record_id' => $this->household->id],
            ['record_type' => 'member', 'record_id' => $this->wife->id],
            ['record_type' => 'member', 'record_id' => $this->husband->id],
            ['record_type' => 'member', 'record_id' => $this->child->id],
        ]);
        // Family planning still needs its own batch; the deworming row became
        // official with the household receipt and is not submitted separately.
        $run([
            ['record_type' => 'family_planning', 'record_id' => (int) FamilyPlanningRecord::where('member_id', $this->wife->id)->value('id')],
        ]);
    }

    private function report(string $report, array $qs = [], ?User $as = null): \Illuminate\Testing\TestResponse {
        return $this->actingAs($as ?: $this->phn, 'sanctum')
            ->getJson("/api/reports/surveys/{$report}?" . http_build_query($qs));
    }

    private function col(\Illuminate\Testing\TestResponse $res, string $key) {
        $i = collect($res->json('columns'))->search(fn($c) => $c[0] === $key);
        return $i === false ? null : $i;
    }

    public function test_eligible_members_report_lists_the_official_dv_roster(): void {
        $dew = $this->report('eligible_members', ['calendar_year' => 2026, 'service' => 'deworming'])->assertOk();
        $this->assertTrue(collect($dew->json('data'))->contains(fn($r) => str_contains((string) $r['name'], 'Cara')));
        $vit = $this->report('eligible_members', ['calendar_year' => 2026, 'service' => 'vitamin_a'])->assertOk();
        // Cara is 6 years old, outside the 6-59 month Vitamin A window.
        $this->assertFalse(collect($vit->json('data'))->contains(fn($r) => str_contains((string) $r['name'], 'Cara')));
    }

    public function test_catalogue_lists_all_reports(): void {
        $data = $this->actingAs($this->phn, 'sanctum')->getJson('/api/reports/surveys')->assertOk()->json('data');
        $this->assertCount(6, $data);
        $this->assertEqualsCanonicalizing(
            ['household', 'family_planning', 'wra', 'masterlist', 'deworming_vitamin_a', 'eligible_members'],
            collect($data)->pluck('key')->all()
        );
    }

    public function test_household_survey_columns_and_values(): void {
        $res = $this->report('household', ['calendar_year' => 2026])->assertOk();
        $rows = $res->json('data');
        $this->assertCount(1, $rows);
        $row = $rows[0];

        // "Name of the Household Head" is the person flagged is_head, not the family name.
        $this->assertSame('Ana Report', $row['head']);
        $this->assertSame(1, $row['male']);
        $this->assertSame(2, $row['female']);
        $this->assertSame(3, $row['total_members']);
        $this->assertSame(1, $row['families']);
        // "With or without" across all eight features.
        $this->assertSame('With', $row['vegetable-garden']);
        $this->assertSame('With', $row['iodized-salt']);
        $this->assertSame('Without', $row['herbal-garden']);
        $this->assertSame('Without', $row['compost']);
        $this->assertStringStartsWith('1 -', $row['water_source']);

        foreach (['purok', 'vegetable-garden', 'herbal-garden', 'flower-garden',
            'blind-drainage', 'compost', 'trash-can', 'sanitary-toilet', 'iodized-salt', 'water_source'] as $k) {
            $this->assertNotNull($this->col($res, $k), "missing column {$k}");
        }
        // Barangay and midwife live in the header, not as per-row columns.
        $this->assertNull($this->col($res, 'barangay'));
        $this->assertNull($this->col($res, 'midwife'));
    }

    public function test_family_planning_survey_links_husband_by_relationship(): void {
        $res = $this->report('family_planning', ['calendar_year' => 2026])->assertOk();
        $this->assertCount(1, $res->json('data'));
        $row = $res->json('data.0');
        $this->assertSame('Ana Report', $row['name']);
        $this->assertSame(30, $row['age']);
        $this->assertSame('Pills', $row['method_used']);
        $this->assertSame(2, $row['children']);
        $this->assertEquals(8500, $row['monthly_income']);
        // Husband found as the male member whose relationship says so.
        $this->assertSame('Ben Report', $row['husband_name']);
        $this->assertSame(33, $row['husband_age']);
        // Husband education is no longer part of the survey export.
        $this->assertNull($this->col($res, 'husband_education'));
    }

    public function test_wra_survey_lists_women_10_to_49_with_fp_status(): void {
        $res = $this->report('wra', ['calendar_year' => 2026])->assertOk();
        $rows = collect($res->json('data'))->keyBy('name');
        $this->assertTrue($rows->has('Ana Report'));
        $this->assertFalse($rows->has('Cara Report'), '6-year-old is outside the cohort');
        $this->assertFalse($rows->has('Ben Report'), 'male');

        $ana = $rows->get('Ana Report');
        $this->assertSame(1, $ana['no']);
        $this->assertSame('Married', $ana['civil_status']);
        $this->assertStringContainsString('User', $ana['fp_status']);
        $this->assertStringContainsString('Pills', $ana['fp_status']);
        $this->assertSame('No', $ana['pregnant']);
    }

    // The household receipt is the gate. A WRA-aged member appears even when
    // she has no Family Planning record, and her FP columns stay blank.
    public function test_wra_report_does_not_require_a_received_family_planning_record(): void {
        Member::create([
            'family_id' => $this->family->id, 'first_name' => 'Dana', 'last_name' => 'Report',
            'birth_date' => now()->subYears(22)->toDateString(), 'sex' => 'Female',
            'relationship' => 'Daughter', 'civil_status' => 'Single', 'philhealth_id' => 'PH-Dana',
        ]);

        $res = $this->report('wra', ['calendar_year' => 2026])->assertOk();
        $rows = collect($res->json('data'))->keyBy('name');
        $this->assertTrue($rows->has('Dana Report'));
        $dana = $rows->get('Dana Report');
        $this->assertSame('', $dana['fp_status']);
        $this->assertNull($dana['method']);
        $this->assertNull($dana['year']);

        // Ana still carries her received FP survey.
        $ana = $rows->get('Ana Report');
        $this->assertSame('User - Pills', $ana['fp_status']);

        // The same roster is used for both export formats.
        $this->actingAs($this->phn, 'sanctum')
            ->get('/api/reports/surveys/wra/excel?calendar_year=2026')->assertOk();
        $this->actingAs($this->phn, 'sanctum')
            ->get('/api/reports/surveys/wra/pdf?calendar_year=2026')->assertOk();
    }

    // The page's User / Non-user filter carries through to its export.
    public function test_family_planning_and_wra_reports_filter_by_user_status(): void {
        $this->assertCount(1, $this->report('family_planning', ['calendar_year' => 2026, 'status' => 'User'])->assertOk()->json('data'));
        $this->assertCount(0, $this->report('family_planning', ['calendar_year' => 2026, 'status' => 'Non-user'])->assertOk()->json('data'));
        $this->assertCount(1, $this->report('wra', ['calendar_year' => 2026, 'status' => 'User'])->assertOk()->json('data'));
        $this->assertCount(0, $this->report('wra', ['calendar_year' => 2026, 'status' => 'Non-user'])->assertOk()->json('data'));
        // Only the two real survey answers are accepted.
        $this->report('family_planning', ['calendar_year' => 2026, 'status' => 'Whatever'])->assertStatus(422);
    }

    public function test_masterlist_lists_every_member_of_the_family(): void {
        $res = $this->report('masterlist', ['calendar_year' => 2026])->assertOk();
        $rows = collect($res->json('data'))->keyBy('name');
        // One row per member: the head, the husband and the child.
        $this->assertCount(3, $rows);

        $ana = $rows->get('Ana Report');
        $this->assertSame('Purok 1', $ana['purok']);
        $this->assertSame('HH-RP', $ana['household_no']);
        $this->assertSame('Report HH', $ana['family']);
        $this->assertSame(now()->subYears(30)->toDateString(), $ana['birthdate']);
        $this->assertSame(30, $ana['age']);
        $this->assertSame('Female', $ana['sex']);
        $this->assertSame('Head', $ana['relationship']);
        $this->assertSame('PH-Ana', $ana['philhealth']);
        $this->assertSame('Married', $ana['civil_status']);
        $this->assertSame('Pills', $ana['fp']);
        $this->assertSame('Yes', $ana['is_4ps']);

        // Members without a received family-planning survey still get a row,
        // with the family planning method left blank.
        $ben = $rows->get('Ben Report');
        $this->assertSame('PH-Ben', $ben['philhealth']);
        $this->assertSame(33, $ben['age']);
        $this->assertSame('Husband', $ben['relationship']);
        $this->assertSame('', $ben['fp']);

        $cara = $rows->get('Cara Report');
        $this->assertSame(6, $cara['age']);
        $this->assertSame('Daughter', $cara['relationship']);
        $this->assertSame('', $cara['fp']);

        // Barangay, BHW, midwife and year stay in the header. Purok and
        // household number are now per-row columns.
        foreach (['barangay', 'bhw', 'midwife', 'year'] as $k) {
            $this->assertNull($this->col($res, $k), "column {$k} should be in the header");
        }
        foreach (['purok', 'household_no', 'family', 'name', 'birthdate', 'age', 'sex',
            'relationship', 'philhealth', 'civil_status', 'fp', 'is_4ps'] as $k) {
            $this->assertNotNull($this->col($res, $k), "missing column {$k}");
        }
        $meta = $res->json('meta');
        $this->assertSame('All (city-wide)', $meta['barangay']);
        $this->assertSame('All', $meta['purok']);
        $this->assertArrayHasKey('midwife', $meta);
    }

    public function test_deworming_and_vitamin_a_report(): void {
        $res = $this->report('deworming_vitamin_a', ['calendar_year' => 2026])->assertOk();
        $rows = collect($res->json('data'));
        $this->assertCount(1, $rows);
        $this->assertSame('Deworming', $rows->first()['service']);
        $this->assertSame('Cara Report', $rows->first()['name']);
        $this->assertSame(6, $rows->first()['age']);
        $this->assertSame('Female', $rows->first()['sex']);
    }

    // Exporting from /deworming must not hand over Vitamin A rows as well.
    public function test_deworming_report_can_be_narrowed_to_one_service(): void {
        \App\Models\VitaminARecord::create([
            'member_id' => $this->child->id, 'date_given' => now()->toDateString(),
            'quantity' => '1', 'calendar_year' => 2026, 'barangay_id' => $this->barangay->id,
        ]);
        // The household is already PHN-received in setUp, so the Vitamin A row
        // is official without a separate service submission.

        $both = collect($this->report('deworming_vitamin_a', ['calendar_year' => 2026])->json('data'));
        $this->assertEqualsCanonicalizing(['Deworming', 'Vitamin A'], $both->pluck('service')->all());

        $onlyDew = collect($this->report('deworming_vitamin_a', ['calendar_year' => 2026, 'service' => 'deworming'])->json('data'));
        $this->assertSame(['Deworming'], $onlyDew->pluck('service')->all());

        $onlyVit = collect($this->report('deworming_vitamin_a', ['calendar_year' => 2026, 'service' => 'vitamin_a'])->json('data'));
        $this->assertSame(['Vitamin A'], $onlyVit->pluck('service')->all());

        // An unknown service is rejected outright rather than silently ignored,
        // so a caller never gets a combined file when it asked for one service.
        $this->report('deworming_vitamin_a', ['calendar_year' => 2026, 'service' => 'nope'])->assertStatus(422);
    }

    // A non-official year must yield nothing, however it is asked for.
    public function test_reports_only_include_officially_received_records(): void {
        $this->assertCount(0, $this->report('household', ['calendar_year' => 2025])->assertOk()->json('data'));
        $this->assertCount(0, $this->report('masterlist', ['calendar_year' => 2025])->assertOk()->json('data'));
    }

    public function test_reports_are_scoped_to_the_caller(): void {
        // A second barangay's household, in the same cluster but nobody's assignment.
        $other = Barangay::where('id', '!=', $this->barangay->id)->first();
        $otherBhw = User::factory()->create(['role_id' => Role::where('slug', 'bhw')->first()->id]);
        $otherBhw->barangays()->attach($other->id, ['purok' => 'P2']);
        $this->head->barangays()->attach($other->id, ['purok' => null]);
        $of = Household::create([
            'household_no' => 'HH-EL', 'household_name' => 'Elsewhere', 'purok' => 'P2', 'calendar_year' => 2026,
            'water_sanitation' => 'Natural', 'barangay_id' => $other->id,
            'cluster_id' => $other->cluster_id, 'created_by' => $this->bhw->id,
        ]);
        $oh = Family::create(['household_id' => $of->id, 'family_name' => 'Elsewhere HH']);
        $om = Member::create([
            'family_id' => $oh->id, 'first_name' => 'Else', 'last_name' => 'Where',
            'birth_date' => now()->subYears(30)->toDateString(), 'sex' => 'Female',
            'relationship' => 'Head', 'civil_status' => 'Single',
        ]);
        $s = $this->actingAs($otherBhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $other->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $of->id], ['record_type' => 'member', 'record_id' => $om->id]],
        ])->assertCreated()->json('data');
        foreach ([[$otherBhw, 'submit'], [$this->head, 'forward'], [$this->rhm, 'forward'], [$this->phn, 'receive']] as [$actor, $action]) {
            $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
        }

        // PHN sees both; the BHW sees only their own barangay.
        $this->assertCount(2, $this->report('household', ['calendar_year' => 2026], $this->phn)->json('data'));
        $bhwRows = collect($this->report('household', ['calendar_year' => 2026], $this->bhw)->json('data'));
        $this->assertCount(1, $bhwRows);
        $this->assertSame('Purok 1', $bhwRows->first()['purok']);

        // Asking for the other barangay explicitly must not widen the BHW's scope.
        $still = collect($this->report('household', ['calendar_year' => 2026, 'barangay_ids' => $other->id], $this->bhw)->json('data'));
        $this->assertCount(0, $still, 'A BHW must not read another barangay by naming it.');

        // PHN and RHM exports follow the barangay selected on the page instead
        // of merging every barangay in scope.
        $phnOne = collect($this->report('household', ['calendar_year' => 2026, 'barangay_ids' => $other->id], $this->phn)->json('data'));
        $this->assertCount(1, $phnOne);
        $this->assertSame($other->name, $phnOne->first()['barangay']);
        $rhmOne = collect($this->report('household', ['calendar_year' => 2026, 'barangay_ids' => $this->barangay->id], $this->rhm)->json('data'));
        $this->assertCount(1, $rhmOne);
        $this->assertSame('Purok 1', $rhmOne->first()['purok']);
        $this->assertCount(1, $this->report('masterlist', ['calendar_year' => 2026, 'barangay_ids' => $other->id], $this->phn)->json('data'));

        // Two selected barangays become two sheets, never one merged table.
        $this->actingAs($this->phn, 'sanctum');
        $both = "barangay_ids={$this->barangay->id},{$other->id}";
        $xlsx = $this->get("/api/reports/surveys/household/excel?calendar_year=2026&{$both}")->assertOk();
        $base = $xlsx->baseResponse;
        $content = $base instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
            ? (string) file_get_contents($base->getFile()->getPathname())
            : (string) $base->getContent();
        $tmp = tempnam(sys_get_temp_dir(), 'hlx') . '.xlsx';
        file_put_contents($tmp, $content);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp) === true, 'Exported workbook is not a valid zip');
        $sheets = 0;
        while ($zip->locateName('xl/worksheets/sheet' . ($sheets + 1) . '.xml') !== false) $sheets++;
        $zip->close();
        @unlink($tmp);
        $this->assertSame(2, $sheets);
        $this->get("/api/reports/surveys/household/pdf?calendar_year=2026&{$both}")->assertOk();
    }

    // The header must describe the scope actually applied. Telling a BHW that
    // their own barangay/purok is "All" is misleading, and naming the right BHW
    // matters because a BHW's report is by definition their own collection.
    public function test_report_header_describes_the_real_scope(): void {
        $bhwMeta = $this->report('household', ['calendar_year' => 2026], $this->bhw)->json('meta');
        $this->assertSame($this->barangay->name, $bhwMeta['barangay']);
        $this->assertSame('Purok 1', $bhwMeta['purok']);
        $this->assertSame($this->bhw->name, $bhwMeta['bhw']);
        $this->assertSame($this->rhm->name, $bhwMeta['midwife']);

        $headRes = $this->report('household', ['calendar_year' => 2026], $this->head);
        $this->assertSame(200, $headRes->status(), 'BHW Head report failed: ' . $headRes->getContent());
        $headMeta = $headRes->json('meta');
        $this->assertSame($this->barangay->name, $headMeta['barangay']);
        $this->assertSame('All', $headMeta['bhw'], 'A BHW Head does not collect, so the BHW filter stays open.');

        // RHM is bounded by their whole cluster, PHN is city-wide.
        $rhmMeta = $this->report('household', ['calendar_year' => 2026], $this->rhm)->json('meta');
        $clusterSize = Barangay::where('cluster_id', $this->barangay->cluster_id)->count();
        $this->assertSame("{$clusterSize} barangays", $rhmMeta['barangay']);
        // Narrowing to one barangay names it.
        $rhmOne = $this->report('household', ['calendar_year' => 2026, 'barangay_ids' => $this->barangay->id], $this->rhm)->json('meta');
        $this->assertSame($this->barangay->name, $rhmOne['barangay']);
        $this->assertSame($this->rhm->name, $rhmOne['midwife']);

        $phnMeta = $this->report('household', ['calendar_year' => 2026], $this->phn)->json('meta');
        $this->assertSame('All (city-wide)', $phnMeta['barangay']);
        $this->assertSame('All', $phnMeta['bhw']);
        $this->assertSame('All', $phnMeta['midwife']);

        // An explicit filter wins and is named.
        $narrowRes = $this->report('household', ['calendar_year' => 2026, 'purok' => 'Purok 1'], $this->phn);
        $this->assertSame(200, $narrowRes->status(), 'Purok-filtered report failed: ' . substr((string) $narrowRes->getContent(), 0, 300));
        $this->assertSame('Purok 1', $narrowRes->json('meta.purok'));
    }

    // Folio landscape. Asserted on a genuinely rendered PDF rather than on the
    // constant, because DomPDF swaps a custom paper box for landscape and it is
    // easy to declare the dimensions in the wrong order and get a portrait page.
    public function test_pdf_is_folio_landscape(): void {
        $this->actingAs($this->phn, 'sanctum');
        $res = $this->get('/api/reports/surveys/household/pdf?calendar_year=2026')->assertOk();
        $pdf = (string) $res->getContent();

        $this->assertSame([0, 0, 13 * 72, 8.5 * 72], \App\Http\Controllers\Api\ReportController::pageBox());
        $this->assertMatchesRegularExpression('/MediaBox/', $pdf);

        preg_match('/MediaBox\s*\[\s*([\d.\-]+)\s+([\d.\-]+)\s+([\d.\-]+)\s+([\d.\-]+)/', $pdf, $m);
        $this->assertNotEmpty($m, 'Rendered PDF has no MediaBox');
        $this->assertSame(13.0, round(($m[3] - $m[1]) / 72, 2), 'PDF width should be 13 in');
        $this->assertSame(8.5, round(($m[4] - $m[2]) / 72, 2), 'PDF height should be 8.5 in');
    }

    // Excel print setup is written into the file, so it is asserted on the
    // generated workbook. Laravel Excel applies config('excel.worksheet
    // .page_setup') after the Sheet event, which is easy to get wrong and
    // leaves a silently portrait sheet.
    public function test_excel_is_configured_for_landscape_printing(): void {
        $this->actingAs($this->phn, 'sanctum');
        $res = $this->get('/api/reports/surveys/household/excel?calendar_year=2026')->assertOk();

        // Excel::download returns a BinaryFileResponse, so there may be no
        // in-memory content to read.
        $base = $res->baseResponse;
        $content = '';
        if ($base instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            $content = (string) file_get_contents($base->getFile()->getPathname());
        } else {
            $content = (string) $base->getContent();
        }
        $this->assertNotSame('', $content, 'No workbook returned (' . $base::class . ')');

        $tmp = tempnam(sys_get_temp_dir(), 'hlx') . '.xlsx';
        file_put_contents($tmp, $content);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp) === true, 'Exported workbook is not a valid zip');
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertMatchesRegularExpression('/orientation="landscape"/', $xml);
        $this->assertMatchesRegularExpression('/fitToWidth="1"/', $xml);
        $this->assertMatchesRegularExpression('/fitToHeight="0"/', $xml);
        $this->assertMatchesRegularExpression('/paperSize="8"/', $xml);
    }

    public function test_exports_are_produced_for_both_formats(): void {
        $xlsx = $this->actingAs($this->phn, 'sanctum')
            ->get("/api/reports/surveys/household/excel?calendar_year=2026");
        $xlsx->assertOk();
        $this->assertStringContainsString('spreadsheet', (string) $xlsx->headers->get('content-type'));
        // The client reads the filename from here to name the saved file.
        $this->assertStringContainsString('attachment', (string) $xlsx->headers->get('content-disposition'));
        $this->assertStringContainsString('healthlink-household-2026', (string) $xlsx->headers->get('content-disposition'));

        $pdf = $this->actingAs($this->phn, 'sanctum')
            ->get("/api/reports/surveys/household/pdf?calendar_year=2026");
        $pdf->assertOk();
        $this->assertStringContainsString('pdf', (string) $pdf->headers->get('content-type'));
        $this->assertStringContainsString('attachment', (string) $pdf->headers->get('content-disposition'));

        // The combined report narrows to one service, and rejects a bad value.
        $this->actingAs($this->phn, 'sanctum')
            ->get('/api/reports/surveys/deworming_vitamin_a?calendar_year=2026&service=deworming')
            ->assertOk();
    }

    // The API must never try to redirect: this app has no `login` route, so a
    // redirect on an unauthenticated or invalid request fataled with
    // "Route [login] not defined" instead of returning a usable status.
    public function test_api_failures_do_not_redirect_to_login(): void {
        // No token at all, asked for as a browser download would be. The guard still
        // holds the acting user from setUp, so clear it first.
        $this->app['auth']->forgetGuards();
        $this->get('/api/reports/surveys/household/excel?calendar_year=2026')
            ->assertStatus(401);
        $this->assertStringNotContainsString(
            'login',
            (string) $this->get('/api/reports/surveys/household/pdf')->headers->get('location')
        );

        // A validation failure without Accept: application/json.
        $this->actingAs($this->phn, 'sanctum')
            ->get('/api/reports/surveys/deworming_vitamin_a?service=bogus')
            ->assertStatus(422);
    }

    public function test_unknown_report_is_rejected(): void {
        $this->report('nonsense')->assertStatus(404);
    }
}