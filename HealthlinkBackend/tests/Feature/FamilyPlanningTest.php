<?php
namespace Tests\Feature;
use App\Models\Barangay;
use App\Models\Family;
use App\Models\Household;
use App\Models\Member;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Family Planning is the one service still collected in the field. Every
// eligible woman (10–49) in a family carries her own annual survey, which stays
// editable until the PHN receives it — after that the record is locked exactly
// like a received household or member.
class FamilyPlanningTest extends TestCase {
    use RefreshDatabase;

    protected function setUp(): void {
        parent::setUp();
        $this->seed(\Database\Seeders\ReferenceSeeder::class);
        $this->seed(\Database\Seeders\OrgSeeder::class);
    }

    private function makeUser(string $role): User {
        $r = Role::where('slug', $role)->first();
        return User::factory()->create(['role_id' => $r->id]);
    }

    private function makeHousehold(Barangay $barangay, User $owner, string $no = 'HH-FP-1', string $year = '2026'): array {
        $household = Household::create([
            'household_no' => $no, 'household_name' => 'Plan ' . $no, 'purok' => 'Purok 1',
            'calendar_year' => (int) $year, 'water_sanitation' => 'Improved',
            'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $owner->id,
        ]);
        $family = Family::create(['household_id' => $household->id, 'family_name' => 'Plan Family']);
        return [$household, $family];
    }

    private function makeMember(Family $family, string $first, int $age, string $sex): Member {
        return Member::create([
            'family_id' => $family->id, 'first_name' => $first, 'last_name' => 'Plan',
            'birth_date' => now()->subYears($age)->toDateString(), 'sex' => $sex,
            'relationship' => 'Other', 'civil_status' => 'Single',
        ]);
    }

    private function receive(Barangay $barangay, User $bhw, array $items, array $chain, int $year = 2026): int {
        $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => $year, 'items' => $items,
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')
            ->postJson("/api/submissions/{$s['id']}/transition", ['action' => 'submit'])->assertOk();
        foreach ($chain as [$actor, $action]) {
            $this->actingAs($actor, 'sanctum')
                ->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
        }
        return (int) $s['id'];
    }

    public function test_each_eligible_member_has_an_editable_and_deletable_survey(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        [, $family] = $this->makeHousehold($barangay, $bhw);
        $mother = $this->makeMember($family, 'Maria', 30, 'Female');
        $daughter = $this->makeMember($family, 'Ana', 18, 'Female');
        $child = $this->makeMember($family, 'Liza', 12, 'Female');
        $ten = $this->makeMember($family, 'Tess', 10, 'Female');
        $tooYoung = $this->makeMember($family, 'Baby', 9, 'Female');
        $tooOld = $this->makeMember($family, 'Elena', 50, 'Female');
        $father = $this->makeMember($family, 'Jose', 35, 'Male');

        $create = fn(Member $m, array $over = []) => $this->actingAs($bhw, 'sanctum')
            ->postJson('/api/deworming?type=family_planning', array_merge([
                'member_id' => $m->id, 'calendar_year' => 2026, 'status' => 'User',
                'is_pregnant' => false, 'method_used' => 'Pills',
            ], $over));

        $create($mother)->assertCreated();
        $create($daughter, ['status' => 'Non-user', 'method_used' => null])->assertCreated();
        // Family planning follows the WRA window (10–49), and a member gets
        // one record a year.
        $create($child)->assertCreated();
        $create($ten)->assertCreated();
        $create($tooYoung)->assertStatus(422);
        $create($tooOld)->assertStatus(422);
        $create($father)->assertStatus(422);
        $create($mother)->assertStatus(422)->assertJsonPath('code', 'duplicate');

        $list = $this->actingAs($bhw, 'sanctum')
            ->getJson("/api/deworming?type=family_planning&family_id={$family->id}&calendar_year=2026")
            ->assertOk()->json('data');
        $this->assertCount(4, $list);
        $this->assertEqualsCanonicalizing(
            [$mother->id, $daughter->id, $child->id, $ten->id],
            collect($list)->pluck('member_id')->all(),
        );
        $this->assertFalse($list[0]['official']);
        $this->assertFalse($list[1]['official']);

        $motherRecord = collect($list)->firstWhere('member_id', $mother->id);
        $partner = $this->makeMember($family, 'Pedro', 36, 'Male');
        $this->actingAs($bhw, 'sanctum')->putJson("/api/deworming/{$motherRecord['id']}?type=family_planning", [
            'status' => 'Non-user', 'is_pregnant' => true, 'partner_member_id' => $partner->id,
            'number_of_children' => 3,
        ])->assertOk()
            ->assertJsonPath('data.status', 'Non-user')
            ->assertJsonPath('data.is_pregnant', true)
            ->assertJsonPath('data.partner_member_id', $partner->id);

        // The partner must come from the same family.
        [, $otherFamily] = $this->makeHousehold($barangay, $bhw, 'HH-FP-2');
        $stranger = $this->makeMember($otherFamily, 'Eve', 28, 'Female');
        $this->actingAs($bhw, 'sanctum')->putJson("/api/deworming/{$motherRecord['id']}?type=family_planning", [
            'partner_member_id' => $stranger->id,
        ])->assertStatus(422);

        $daughterRecord = collect($list)->firstWhere('member_id', $daughter->id);
        $this->actingAs($bhw, 'sanctum')
            ->deleteJson("/api/deworming/{$daughterRecord['id']}?type=family_planning")->assertOk();
        $this->assertDatabaseMissing('family_planning_records', ['id' => $daughterRecord['id']]);
    }

    public function test_received_survey_is_locked_while_unofficial_siblings_stay_editable(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $rhm = $this->makeUser('rhm');
        $rhm->clusters()->attach($barangay->cluster_id);
        $phn = $this->makeUser('phn');
        [$household, $family] = $this->makeHousehold($barangay, $bhw);
        $mother = $this->makeMember($family, 'Maria', 30, 'Female');
        $daughter = $this->makeMember($family, 'Ana', 18, 'Female');

        // The household has to be official before any service record may be submitted.
        $this->receive($barangay, $bhw, [
            ['record_type' => 'household', 'record_id' => $household->id],
            ['record_type' => 'member', 'record_id' => $mother->id],
            ['record_type' => 'member', 'record_id' => $daughter->id],
        ], [[$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']]);

        $create = fn(Member $m) => $this->actingAs($bhw, 'sanctum')->postJson('/api/deworming?type=family_planning', [
            'member_id' => $m->id, 'calendar_year' => 2026, 'status' => 'User',
        ])->assertCreated()->json('data');
        $official = $create($mother);
        $editable = $create($daughter);

        $this->receive($barangay, $bhw, [
            ['record_type' => 'family_planning', 'record_id' => $official['id']],
        ], [[$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']]);

        // The received survey is immutable...
        $this->actingAs($bhw, 'sanctum')->putJson("/api/deworming/{$official['id']}?type=family_planning", [
            'status' => 'Non-user',
        ])->assertStatus(409)->assertJsonPath('code', 'locked');
        $this->actingAs($bhw, 'sanctum')
            ->deleteJson("/api/deworming/{$official['id']}?type=family_planning")
            ->assertStatus(409)->assertJsonPath('code', 'locked');

        // ...while the sibling that was never submitted can still be corrected.
        $this->actingAs($bhw, 'sanctum')->putJson("/api/deworming/{$editable['id']}?type=family_planning", [
            'method_used' => 'Condom',
        ])->assertOk()->assertJsonPath('data.method_used', 'Condom');
        $this->actingAs($bhw, 'sanctum')
            ->deleteJson("/api/deworming/{$editable['id']}?type=family_planning")->assertOk();

        $list = $this->actingAs($bhw, 'sanctum')
            ->getJson("/api/deworming?type=family_planning&family_id={$family->id}&calendar_year=2026")
            ->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame($official['id'], $list[0]['id']);
        $this->assertTrue($list[0]['official']);
    }

    public function test_reviewing_roles_only_see_received_family_planning(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $rhm = $this->makeUser('rhm');
        $rhm->clusters()->attach($barangay->cluster_id);
        $phn = $this->makeUser('phn');
        [$household, $family] = $this->makeHousehold($barangay, $bhw);
        $mother = $this->makeMember($family, 'Maria', 30, 'Female');

        $fp = $this->actingAs($bhw, 'sanctum')->postJson('/api/deworming?type=family_planning', [
            'member_id' => $mother->id, 'calendar_year' => 2026, 'status' => 'User',
        ])->assertCreated()->json('data');

        // The BHW owns the working record; reviewers do not see it until the
        // PHN receives the FP submission.
        $this->actingAs($bhw, 'sanctum')
            ->getJson('/api/deworming?type=family_planning&calendar_year=2026')
            ->assertOk()->assertJsonCount(1, 'data');
        // The BHW's Received by PHN tab asks for ?official=1 and stays empty
        // until the PHN actually receives the survey.
        $this->actingAs($bhw, 'sanctum')
            ->getJson('/api/deworming?type=family_planning&calendar_year=2026&official=1')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($head, 'sanctum')
            ->getJson('/api/deworming?type=family_planning&calendar_year=2026')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->receive($barangay, $bhw, [
            ['record_type' => 'household', 'record_id' => $household->id],
            ['record_type' => 'member', 'record_id' => $mother->id],
        ], [[$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']]);
        $this->receive($barangay, $bhw, [
            ['record_type' => 'family_planning', 'record_id' => $fp['id']],
        ], [[$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']]);

        $this->actingAs($head, 'sanctum')
            ->getJson('/api/deworming?type=family_planning&calendar_year=2026')
            ->assertOk()->assertJsonCount(1, 'data');
        // After receipt the BHW's Received by PHN tab shows the locked survey.
        $this->actingAs($bhw, 'sanctum')
            ->getJson('/api/deworming?type=family_planning&calendar_year=2026&official=1')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.official', true);
    }

    public function test_submission_queue_summary_includes_family_planning_details(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $rhm = $this->makeUser('rhm');
        $rhm->clusters()->attach($barangay->cluster_id);
        $phn = $this->makeUser('phn');
        [$household, $family] = $this->makeHousehold($barangay, $bhw);
        $mother = $this->makeMember($family, 'Maria', 30, 'Female');

        $this->receive($barangay, $bhw, [
            ['record_type' => 'household', 'record_id' => $household->id],
            ['record_type' => 'member', 'record_id' => $mother->id],
        ], [[$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']]);

        $fp = $this->actingAs($bhw, 'sanctum')->postJson('/api/deworming?type=family_planning', [
            'member_id' => $mother->id, 'calendar_year' => 2026, 'status' => 'User',
            'method_used' => 'Pills',
        ])->assertCreated()->json('data');

        $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'family_planning', 'record_id' => $fp['id']]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')
            ->postJson("/api/submissions/{$s['id']}/transition", ['action' => 'submit'])->assertOk();

        $rows = $this->actingAs($bhw, 'sanctum')
            ->getJson('/api/submissions?submission_type=family_planning&per_page=10')
            ->assertOk()->json('data');
        $row = collect($rows)->first(fn($r) => collect($r['summary']['family_planning'] ?? [])
            ->contains(fn($f) => $f['id'] === $fp['id']));
        $this->assertNotNull($row);
        $detail = collect($row['summary']['family_planning'])->firstWhere('id', $fp['id']);
        $this->assertSame('Maria Plan', $detail['member']);
        $this->assertSame('User', $detail['status']);
        $this->assertSame('Pills', $detail['method_used']);
        $this->assertFalse($detail['is_pregnant']);
        $this->assertSame(2026, $detail['calendar_year']);
    }
}
