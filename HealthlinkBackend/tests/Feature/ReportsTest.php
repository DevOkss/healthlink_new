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
        $this->family = Family::create([
            'family_name' => 'Report Family', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'water_source_id' => $source->id,
            'barangay_id' => $this->barangay->id, 'cluster_id' => $this->barangay->cluster_id,
            'created_by' => $this->bhw->id,
        ]);
        $veg = \App\Models\EnvironmentalSanitationType::where('slug', 'vegetable-garden')->first();
        $salt = \App\Models\EnvironmentalSanitationType::where('slug', 'iodized-salt')->first();
        $this->family->sanitationTypes()->attach([$veg->id, $salt->id]);

        $this->household = Household::create([
            'family_id' => $this->family->id, 'household_no' => 'HH-RP', 'household_name' => 'Report HH', 'is_4ps' => true,
        ]);
        $mk2 = function ($name, $sex, $age, $rel, $head = false) {
            return Member::create([
                'household_id' => $this->household->id, 'first_name' => $name, 'last_name' => 'Report',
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
        $run([
            ['record_type' => 'family_planning', 'record_id' => (int) FamilyPlanningRecord::where('member_id', $this->wife->id)->value('id')],
            ['record_type' => 'deworming', 'record_id' => (int) DewormingRecord::where('member_id', $this->child->id)->value('id')],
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

    public function test_catalogue_lists_all_five_reports(): void {
        $data = $this->actingAs($this->phn, 'sanctum')->getJson('/api/reports/surveys')->assertOk()->json('data');
        $this->assertCount(5, $data);
        $this->assertEqualsCanonicalizing(
            ['household', 'family_planning', 'wra', 'masterlist', 'deworming_vitamin_a'],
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
        $this->assertSame(1, $row['households']);
        // "With or without" across all eight features.
        $this->assertSame('With', $row['vegetable-garden']);
        $this->assertSame('With', $row['iodized-salt']);
        $this->assertSame('Without', $row['herbal-garden']);
        $this->assertSame('Without', $row['compost']);
        $this->assertStringStartsWith('1 -', $row['water_source']);

        foreach (['barangay', 'midwife', 'purok', 'vegetable-garden', 'herbal-garden', 'flower-garden',
            'blind-drainage', 'compost', 'trash-can', 'sanitary-toilet', 'iodized-salt', 'water_source'] as $k) {
            $this->assertNotNull($this->col($res, $k), "missing column {$k}");
        }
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
        // Members carry no education column, so the husband's is blank until
        // one is added — the column is kept because the survey asks for it.
        $this->assertNull($row['husband_education']);
    }

    public function test_wra_survey_lists_women_15_to_49_with_fp_status(): void {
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

    public function test_masterlist_reports_every_official_member(): void {
        $res = $this->report('masterlist', ['calendar_year' => 2026])->assertOk();
        $rows = collect($res->json('data'));
        $this->assertCount(3, $rows);
        $this->assertSame('PH-Ana', $rows->first()['philhealth']);
        $this->assertSame('Report HH', $rows->first()['household']);
        $this->assertSame('Yes', $rows->first()['is_4ps']);
        $this->assertSame('Ana Report', $rows->first()['head_name']);
        $this->assertSame(2026, $rows->first()['year']);
        $this->assertNotNull($rows->firstWhere('fp', 'User'));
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
        $vitId = (int) \App\Models\VitaminARecord::create([
            'member_id' => $this->child->id, 'date_given' => now()->toDateString(),
            'quantity' => '1', 'calendar_year' => 2026, 'barangay_id' => $this->barangay->id,
        ])->id;
        // A service record only counts once it is inside a received batch.
        $s = $this->actingAs($this->bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $this->barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'vitamin_a', 'record_id' => $vitId]],
        ])->assertCreated()->json('data');
        foreach ([[$this->bhw, 'submit'], [$this->head, 'forward'], [$this->rhm, 'forward'], [$this->phn, 'receive']] as [$actor, $action]) {
            $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
        }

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
        // A second barangay's family, in the same cluster but nobody's assignment.
        $other = Barangay::where('id', '!=', $this->barangay->id)->first();
        $of = Family::create([
            'family_name' => 'Elsewhere', 'purok' => 'P2', 'calendar_year' => 2026,
            'water_sanitation' => 'Natural', 'barangay_id' => $other->id,
            'cluster_id' => $other->cluster_id, 'created_by' => $this->bhw->id,
        ]);
        $oh = Household::create(['family_id' => $of->id, 'household_no' => 'HH-EL', 'household_name' => 'Elsewhere HH']);
        $om = Member::create([
            'household_id' => $oh->id, 'first_name' => 'Else', 'last_name' => 'Where',
            'birth_date' => now()->subYears(30)->toDateString(), 'sex' => 'Female',
            'relationship' => 'Head', 'civil_status' => 'Single',
        ]);
        $s = $this->actingAs($this->bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $other->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $oh->id], ['record_type' => 'member', 'record_id' => $om->id]],
        ])->assertCreated()->json('data');
        foreach ([[$this->bhw, 'submit'], [$this->head, 'forward'], [$this->rhm, 'forward'], [$this->phn, 'receive']] as [$actor, $action]) {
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
    }

    // The header must describe the scope actually applied. Telling a BHW that
    // their own barangay/purok is "All" is misleading, and naming the right BHW
    // matters because a BHW's report is by definition their own collection.
    public function test_report_header_describes_the_real_scope(): void {
        $bhwMeta = $this->report('household', ['calendar_year' => 2026], $this->bhw)->json('meta');
        $this->assertSame($this->barangay->name, $bhwMeta['barangay']);
        $this->assertSame('Purok 1', $bhwMeta['purok']);
        $this->assertSame($this->bhw->name, $bhwMeta['bhw']);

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

        $phnMeta = $this->report('household', ['calendar_year' => 2026], $this->phn)->json('meta');
        $this->assertSame('All (city-wide)', $phnMeta['barangay']);
        $this->assertSame('All', $phnMeta['bhw']);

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