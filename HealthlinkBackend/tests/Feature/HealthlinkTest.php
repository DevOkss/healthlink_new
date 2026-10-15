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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HealthlinkTest extends TestCase {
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

    // Walk a submission through the full §9 chain after the BHW has submitted:
    // BHW Head checks and forwards -> RHM validates and forwards -> PHN receives.
    // Each desk must act in turn; a role cannot skip ahead, which is what
    // driveToReceived() protects the fixtures from accidentally doing.
    private function driveToReceived(int $submissionId): void {
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$submissionId}/transition", ['action' => 'forward'])->assertOk();
        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$submissionId}/transition", ['action' => 'forward'])->assertOk();
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$submissionId}/transition", ['action' => 'receive'])->assertOk();
    }

    public function test_login_and_me(): void {
        $admin = $this->makeUser('admin');
        $res = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password']);
        $res->assertOk()->assertJsonStructure(['token', 'user']);
        $token = $res->json('token');
        $this->withToken($token)->getJson('/api/me')->assertOk();
    }

    public function test_family_household_member_flow_with_eligibility(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $token = $bhw->createToken('t')->plainTextToken;
        $h = ['Authorization' => "Bearer $token"];

        $fam = $this->withHeaders($h)->postJson('/api/families', [
            'family_name' => 'Dela Cruz', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
        ])->assertCreated()->json('data');

        $hh = $this->withHeaders($h)->postJson('/api/households', [
            'family_id' => $fam['id'], 'household_no' => 'HH-001', 'household_name' => 'Dela Cruz HH', 'is_4ps' => false,
        ])->assertCreated()->json('data');

        // Child 5 years old -> deworming eligible, vitamin A not eligible
        $child = $this->withHeaders($h)->postJson('/api/members', [
            'household_id' => $hh['id'], 'first_name' => 'Juan', 'last_name' => 'Dela Cruz',
            'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male',
            'relationship' => 'Son', 'civil_status' => 'Single',
        ])->assertCreated()->json('data');

        $show = $this->withHeaders($h)->getJson('/api/members/'.$child['id'])->assertOk()->json('data');
        $this->assertTrue($show['eligibility']['deworming']);
        $this->assertFalse($show['eligibility']['vitamin_a']);

        // Deworming record should succeed
        $this->withHeaders($h)->postJson('/api/deworming?type=deworming', [
            'member_id' => $child['id'], 'date_given' => now()->toDateString(),
            'deworming_type' => 'Albendazole', 'quantity' => '1 tab', 'calendar_year' => 2026,
        ])->assertCreated();

        // Vitamin A should fail eligibility
        $this->withHeaders($h)->postJson('/api/deworming?type=vitamin_a', [
            'member_id' => $child['id'], 'date_given' => now()->toDateString(),
            'quantity' => '1 cap', 'calendar_year' => 2026,
        ])->assertStatus(422);
    }

    public function test_admin_may_only_add_heads_and_phn(): void {
        $admin = $this->makeUser('admin');
        $login = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password']);
        $login->assertOk();
        $tok = $login->json('token');
        // allowed
        $r = $this->withToken($tok)->postJson('/api/users', [
            'name' => 'Head One', 'username' => 'head1', 'password' => 'password123', 'role_slug' => 'bhw-head',
        ]);
        $r->assertCreated();
        // forbidden: plain BHW / RHM
        foreach (['bhw', 'rhm'] as $slug) {
            $this->withToken($tok)->postJson('/api/users', [
                'name' => 'Nope', 'username' => "nope_{$slug}", 'password' => 'password123', 'role_slug' => $slug,
            ])->assertForbidden();
        }
        // 'admin' role_slug is not creatable at all -> validation 422
        $this->withToken($tok)->postJson('/api/users', [
            'name' => 'Nope', 'username' => 'nope_admin', 'password' => 'password123', 'role_slug' => 'admin',
        ])->assertStatus(422);
    }

    public function test_bhw_head_creates_bhw(): void {
        // NOTE: one authenticated user per test — the sanctum guard caches the
        // user per app instance, so switching tokens mid-test resolves stale users.
        $barangay = Barangay::first();
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $headTok = $this->postJson('/api/login', ['username' => $head->username, 'password' => 'password'])->assertOk()->json('token');
        $this->withToken($headTok)->postJson('/api/users', [
            'name' => 'BHW One', 'username' => 'bhw1', 'password' => 'password123',
            'role_slug' => 'bhw', 'barangay_id' => $barangay->id, 'purok' => 'Purok 1',
        ])->assertCreated();
        // BHW Head may not create RHM
        $this->withToken($headTok)->postJson('/api/users', [
            'name' => 'RHM Nope', 'username' => 'rhm_nope', 'password' => 'password123', 'role_slug' => 'rhm',
        ])->assertForbidden();
    }

    public function test_rhm_head_creates_rhm_in_own_cluster(): void {
        $cluster = Cluster::first();
        $rhmHead = $this->makeUser('rhm-head');
        $rhmHead->clusters()->attach($cluster->id);
        $rhmHeadTok = $this->postJson('/api/login', ['username' => $rhmHead->username, 'password' => 'password'])->assertOk()->json('token');
        $this->withToken($rhmHeadTok)->postJson('/api/users', [
            'name' => 'RHM One', 'username' => 'rhm1', 'password' => 'password123',
            'role_slug' => 'rhm', 'cluster_id' => $cluster->id,
        ])->assertCreated();
        // RHM Head may not create outside own cluster
        $other = Cluster::where('id', '!=', $cluster->id)->first();
        $this->withToken($rhmHeadTok)->postJson('/api/users', [
            'name' => 'RHM Far', 'username' => 'rhmfar', 'password' => 'password123',
            'role_slug' => 'rhm', 'cluster_id' => $other->id,
        ])->assertForbidden();
    }

    public function test_transition_fires_notifications(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'Notif', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'family', 'record_id' => $fam->id]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->assertDatabaseHas('notifications', ['user_id' => $head->id, 'submission_id' => $sub['id']]);
        $list = $this->actingAs($head, 'sanctum')->getJson('/api/notifications')->assertOk()->json();
        $this->assertGreaterThanOrEqual(1, $list['meta']['unread']);
    }

    public function test_received_records_are_locked_with_409(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'Locked', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-L', 'household_name' => 'Locked HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'L', 'last_name' => 'Locked', 'birth_date' => now()->subYears(10)->toDateString(), 'sex' => 'Male', 'relationship' => 'Son', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->driveToReceived((int) $sub['id']);
        // Locked now: edits must 409, not silently overwrite
        $this->actingAs($bhw, 'sanctum')->putJson("/api/members/{$mem->id}", ['first_name' => 'Changed'])->assertStatus(409);
        $this->actingAs($bhw, 'sanctum')->deleteJson("/api/members/{$mem->id}")->assertStatus(409);
    }

    public function test_submission_index_is_scoped_by_role(): void {
        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $bhw1 = $this->makeUser('bhw');
        $bhw1->barangays()->attach($b1->id, ['purok' => 'P1']);
        $bhw2 = $this->makeUser('bhw');
        $bhw2->barangays()->attach($b2->id, ['purok' => 'P2']);
        $mk = function ($bhw, $barangay) {
            $fam = Family::create(['family_name' => 'S'.$bhw->id, 'purok' => 'P', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
            return $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
                'barangay_id' => $barangay->id, 'calendar_year' => 2026,
                'items' => [['record_type' => 'family', 'record_id' => $fam->id]],
            ])->assertCreated()->json('data');
        };
        $mk($bhw1, $b1);
        $mk($bhw2, $b2);
        $list1 = $this->actingAs($bhw1, 'sanctum')->getJson('/api/submissions')->assertOk()->json();
        $this->assertCount(1, $list1['data']);
        $this->assertEquals($bhw1->id, $list1['data'][0]['submitted_by']);
    }

    public function test_analytics_default_to_official_only(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        Family::create(['family_name' => 'Draft Fam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $official = $this->actingAs($bhw, 'sanctum')->getJson('/api/analytics/summary?calendar_year=2026')->assertOk()->json('data');
        $this->assertEquals(0, $official['families']);
        $this->assertTrue($official['official_only']);
        $all = $this->actingAs($bhw, 'sanctum')->getJson('/api/analytics/summary?calendar_year=2026&official=0')->assertOk()->json('data');
        $this->assertEquals(1, $all['families']);
    }

    public function test_users_status_filter_and_newest_first(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $this->withToken($tok)->postJson('/api/users', [
            'name' => 'Deactiv Guy', 'username' => 'deactiv_guy', 'password' => 'password123', 'role_slug' => 'phn',
        ])->assertCreated();
        $inactive = User::where('username', 'deactiv_guy')->first();
        $this->withToken($tok)->putJson("/api/users/{$inactive->id}", ['is_active' => false])->assertOk();
        $active = $this->withToken($tok)->getJson('/api/users?status=active')->assertOk()->json('data');
        $this->assertNotEmpty($active);
        foreach ($active as $u) $this->assertTrue((bool) $u['is_active']);
        $inact = $this->withToken($tok)->getJson('/api/users?status=inactive')->assertOk()->json('data');
        $this->assertNotEmpty($inact);
        foreach ($inact as $u) $this->assertFalse((bool) $u['is_active']);
        // newest first: most recently created user is on top
        $this->assertEquals('deactiv_guy', $this->withToken($tok)->getJson('/api/users')->assertOk()->json('data.0.username'));
    }

    public function test_notifications_can_be_deleted(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'Del', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'family', 'record_id' => $fam->id]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $nid = $this->actingAs($head, 'sanctum')->getJson('/api/notifications')->assertOk()->json('data.0.id');
        // another user's notification cannot be deleted
        $this->actingAs($bhw, 'sanctum')->deleteJson("/api/notifications/{$nid}")->assertForbidden();
        $this->actingAs($head, 'sanctum')->deleteJson("/api/notifications/{$nid}")->assertOk();
        $this->assertDatabaseMissing('notifications', ['id' => $nid]);
    }

    public function test_admin_row_actions_limited_to_heads_and_phn(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        $headId = $this->withHeaders($h)->postJson('/api/users', [
            'name' => 'Act Head', 'username' => 'act_head', 'password' => 'password123', 'role_slug' => 'bhw-head',
        ])->assertCreated()->json('data.id');

        // Change password works for a head, then new password logs in
        $this->withHeaders($h)->putJson("/api/users/{$headId}/password", [
            'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertOk();
        $this->postJson('/api/login', ['username' => 'act_head', 'password' => 'newpass123'])->assertOk();

        // Update info works for a head
        $this->withHeaders($h)->putJson("/api/users/{$headId}", ['name' => 'Act Head Renamed'])->assertOk();

        // BHW accounts cannot be managed here, even by admin
        $bhw = $this->makeUser('bhw');
        $this->withHeaders($h)->putJson("/api/users/{$bhw->id}", ['name' => 'Nope'])->assertForbidden();
        $this->withHeaders($h)->putJson("/api/users/{$bhw->id}/password", [
            'password' => 'newpass123', 'password_confirmation' => 'newpass123',
        ])->assertForbidden();

        // Admin cannot deactivate self
        $this->withHeaders($h)->putJson("/api/users/{$admin->id}", ['is_active' => false])->assertForbidden();
    }

    public function test_bhw_head_manages_own_bhw_members(): void {
        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $head->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        $ownId = $this->withHeaders($h)->postJson('/api/users', [
            'name' => 'Own BHW', 'username' => 'own_bhw', 'password' => 'password123',
            'role_slug' => 'bhw', 'barangay_id' => $b1->id, 'purok' => 'Purok 1',
        ])->assertCreated()->json('data.id');

        // Update info, password, deactivate all allowed within own barangay
        $this->withHeaders($h)->putJson("/api/users/{$ownId}", ['name' => 'Own BHW Renamed'])->assertOk();
        $this->withHeaders($h)->putJson("/api/users/{$ownId}/password", [
            'password' => 'changed123', 'password_confirmation' => 'changed123',
        ])->assertOk();
        $this->postJson('/api/login', ['username' => 'own_bhw', 'password' => 'changed123'])->assertOk();
        $this->withHeaders($h)->putJson("/api/users/{$ownId}", ['is_active' => false])->assertOk();

        // Another barangay's BHW is off-limits
        $other = $this->makeUser('bhw');
        $other->barangays()->attach($b2->id, ['purok' => 'P2']);
        $this->withHeaders($h)->putJson("/api/users/{$other->id}", ['name' => 'Nope'])->assertForbidden();
        $this->withHeaders($h)->putJson("/api/users/{$other->id}/password", [
            'password' => 'changed123', 'password_confirmation' => 'changed123',
        ])->assertForbidden();
    }

    public function test_household_member_lists_and_creates_are_scoped(): void {
        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        $mkFam = function ($barangay, $name, $purok) {
            return Family::create(['family_name' => $name, 'purok' => $purok, 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => 1]);
        };
        $f1 = $mkFam($b1, 'Own Fam', 'Purok 1');
        $f2 = $mkFam($b2, 'Other Fam', 'Purok 2');
        $h1 = Household::create(['family_id' => $f1->id, 'household_no' => 'HH-O', 'household_name' => 'Own HH']);
        $h2 = Household::create(['family_id' => $f2->id, 'household_no' => 'HH-X', 'household_name' => 'Other HH']);

        $hhs = $this->withHeaders($h)->getJson('/api/households')->assertOk()->json('data');
        $this->assertCount(1, $hhs);
        $this->assertEquals($h1->id, $hhs[0]['id']);

        // Member creation into another barangay's household is forbidden
        $this->withHeaders($h)->postJson('/api/members', [
            'household_id' => $h2->id, 'first_name' => 'Nope', 'last_name' => 'Nope',
            'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male',
            'relationship' => 'Son', 'civil_status' => 'Single',
        ])->assertForbidden();

        // ...but fine in own household
        $memId = $this->withHeaders($h)->postJson('/api/members', [
            'household_id' => $h1->id, 'first_name' => 'Yep', 'last_name' => 'Yep',
            'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male',
            'relationship' => 'Son', 'civil_status' => 'Single',
        ])->assertCreated()->json('data.id');
        $mems = $this->withHeaders($h)->getJson('/api/members')->assertOk()->json('data');
        $this->assertCount(1, $mems);
        $this->assertEquals($memId, $mems[0]['id']);
    }

    public function test_bhw_cannot_manage_user_accounts(): void {
        $bhw = $this->makeUser('bhw');
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        // No listing, no creation, no updates, no password changes
        $this->withHeaders($h)->getJson('/api/users')->assertForbidden();
        $this->withHeaders($h)->postJson('/api/users', [
            'name' => 'Sneaky', 'username' => 'sneaky_bhw', 'password' => 'password123',
            'role_slug' => 'bhw', 'barangay_id' => Barangay::first()->id, 'purok' => 'Purok 1',
        ])->assertForbidden();
        $this->withHeaders($h)->putJson("/api/users/{$bhw->id}", ['name' => 'Nope'])->assertForbidden();
        $this->withHeaders($h)->putJson("/api/users/{$bhw->id}/password", [
            'password' => 'changed123', 'password_confirmation' => 'changed123',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'sneaky_bhw']);
    }

    public function test_masterlist_is_official_and_scoped(): void {
        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $phn = $this->makeUser('phn');

        $mkReceived = function ($barangay, $name) use ($bhw, $phn) {
            $fam = Family::create(['family_name' => $name, 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
            $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-' . $name, 'household_name' => $name]);
            $mem = Member::create(['household_id' => $hh->id, 'first_name' => $name, 'last_name' => 'M', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
            $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
                'barangay_id' => $barangay->id, 'calendar_year' => 2026,
                'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
            ])->assertCreated()->json('data');
            $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
            $this->driveToReceived((int) $sub['id']);
            return $mem;
        };
        $m1 = $mkReceived($b1, 'Own');
        $m2 = $mkReceived($b2, 'Other');
        // Draft member never appears
        $fam = Family::create(['family_name' => 'Draft', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-D', 'household_name' => 'Draft']);
        Member::create(['household_id' => $hh->id, 'first_name' => 'Drafty', 'last_name' => 'M', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);

        // BHW sees only own barangay's received members
        $list = $this->actingAs($bhw, 'sanctum')->getJson('/api/masterlist?calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertEquals($m1->id, $list[0]['id']);

        // PHN sees all received
        $all = $this->actingAs($phn, 'sanctum')->getJson('/api/masterlist?calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(2, $all);
    }

    public function test_bhw_sees_only_own_barangay(): void {
        // NOTE: one login per test — the sanctum guard caches the user per app instance.
        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        Family::create(['family_name' => 'F1', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        Family::create(['family_name' => 'F2', 'purok' => 'Purok 2', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b2->id, 'cluster_id' => $b2->cluster_id, 'created_by' => $bhw->id]);

        $btok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $own = $this->withToken($btok)->getJson('/api/families?calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $own);
        $this->assertEquals($b1->id, $own[0]['barangay_id']);
        $ownSubs = $this->withToken($btok)->getJson('/api/submissions')->assertOk()->json('data');
        $this->assertCount(0, $ownSubs);
    }

    public function test_bhw_head_sees_only_own_barangay(): void {
        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $head = $this->makeUser('bhw-head');
        $head->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $bhw = $this->makeUser('bhw');
        Family::create(['family_name' => 'F1', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        Family::create(['family_name' => 'F2', 'purok' => 'Purok 2', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b2->id, 'cluster_id' => $b2->cluster_id, 'created_by' => $bhw->id]);

        $htok = $this->postJson('/api/login', ['username' => $head->username, 'password' => 'password'])->assertOk()->json('token');
        $all = $this->withToken($htok)->getJson('/api/families?calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $all);
        $this->assertEquals($b1->id, $all[0]['barangay_id']);
        $dash = $this->withToken($htok)->getJson('/api/dashboard?calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $dash['barangayStats']);
    }

    public function test_families_searchable_by_household_number_or_name(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'SearchFam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        Household::create(['family_id' => $fam->id, 'household_no' => 'HH-SEARCH-9', 'household_name' => 'Search House']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $byNo = $this->withToken($tok)->getJson('/api/families?household=SEARCH-9')->assertOk()->json('data');
        $this->assertCount(1, $byNo);
        $byName = $this->withToken($tok)->getJson('/api/families?household=Search House')->assertOk()->json('data');
        $this->assertCount(1, $byName);
        $miss = $this->withToken($tok)->getJson('/api/families?household=ZZZ-NOMATCH')->assertOk()->json('data');
        $this->assertCount(0, $miss);
    }

    // update/destroy address records by ID, so they must resolve the record back
    // to its barangay before checking scope. Otherwise any authenticated user
    // could edit or delete another barangay's data by guessing the ID.
    public function test_update_and_destroy_are_scope_checked(): void {
        $mine = Barangay::first();
        $theirs = Barangay::where('id', '!=', $mine->id)->first();

        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($mine->id, ['purok' => 'Purok 1']);

        $fam = Family::create([
            'family_name' => 'Rival Family', 'purok' => 'Purok 9', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $theirs->id,
            'cluster_id' => $theirs->cluster_id, 'created_by' => $bhw->id,
        ]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-X', 'household_name' => 'Rival HH']);
        $mem = Member::create([
            'household_id' => $hh->id, 'first_name' => 'Rival', 'last_name' => 'Person',
            'birth_date' => '1990-01-01', 'sex' => 'Male', 'relationship' => 'Father',
            'civil_status' => 'Married',
        ]);
        $dose = DewormingRecord::create([
            'member_id' => $mem->id, 'date_given' => '2026-06-01', 'deworming_type' => 'Albendazole',
            'quantity' => '1 tab', 'calendar_year' => 2026,
            'barangay_id' => $theirs->id, 'cluster_id' => $theirs->cluster_id, 'created_by' => $bhw->id,
        ]);

        $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];
        $w = fn($method, $url) => $this->withHeaders($h)->json($method, $url);

        // Every write against a record outside the BHW's barangay must be
        // refused as out of scope, not applied.
        $w('PUT', "/api/families/{$fam->id}")->assertStatus(403);
        $w('DELETE', "/api/families/{$fam->id}")->assertStatus(403);
        $w('PUT', "/api/households/{$hh->id}")->assertStatus(403);
        $w('DELETE', "/api/households/{$hh->id}")->assertStatus(403);
        $w('PUT', "/api/members/{$mem->id}")->assertStatus(403);
        $w('DELETE', "/api/members/{$mem->id}")->assertStatus(403);
        $w('PUT', "/api/deworming/{$dose->id}?type=deworming")->assertStatus(403);
        $w('DELETE', "/api/deworming/{$dose->id}?type=deworming")->assertStatus(403);

        // And nothing was actually mutated or removed.
        $this->assertDatabaseHas('families', ['id' => $fam->id, 'family_name' => 'Rival Family']);
        $this->assertDatabaseHas('households', ['id' => $hh->id]);
        $this->assertDatabaseHas('members', ['id' => $mem->id]);
        $this->assertDatabaseHas('deworming_records', ['id' => $dose->id]);

        // The BHW's own records in their own barangay still work.
        $okFam = Family::create([
            'family_name' => 'My Family', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $mine->id,
            'cluster_id' => $mine->cluster_id, 'created_by' => $bhw->id,
        ]);
        $w('PUT', "/api/families/{$okFam->id}")->assertStatus(200)
            ->assertJsonPath('data.family_name', 'My Family');
    }

    // An offline edit to a locked record is carried into the next year's copy
    // rather than being stranded. The whole chain is recreated and the client
    // replays its update against the new ID.
    public function test_locked_records_fork_into_the_next_calendar_year(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

        $fam = Family::create([
            'family_name' => 'Cruz', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
            'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id,
        ]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-1', 'household_name' => 'Cruz HH']);
        $mem = Member::create([
            'household_id' => $hh->id, 'first_name' => 'Ana', 'last_name' => 'Cruz',
            'birth_date' => '1990-05-05', 'sex' => 'Female', 'relationship' => 'Mother', 'civil_status' => 'Married',
        ]);

        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [
                ['record_type' => 'family', 'record_id' => $fam->id],
                ['record_type' => 'household', 'record_id' => $hh->id],
                ['record_type' => 'member', 'record_id' => $mem->id],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->driveToReceived((int) $sub['id']);

        $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];

        // The lock is now reported with a machine-readable code, not just prose.
        $locked = $this->withHeaders($h)->putJson("/api/members/{$mem->id}", ['first_name' => 'Ana Maria'])
            ->assertStatus(409)->assertJsonPath('code', 'locked');
        $this->assertNotEmpty($locked->json('code'));

        // Forking the member recreates family + household + member under 2027.
        $fork = $this->withHeaders($h)->postJson('/api/fork', [
            'record_type' => 'member', 'record_id' => $mem->id,
        ])->assertCreated()->json('data');

        $this->assertSame('member', $fork['record_type']);
        $this->assertSame(2027, $fork['calendar_year']);
        $this->assertNotSame($mem->id, $fork['record_id']);

        $newMem = Member::find($fork['record_id']);
        $this->assertSame('Ana', $newMem->first_name);
        $this->assertSame(2027, $newMem->household->family->calendar_year);
        // The device needs the new household id to re-point its cached members.
        $this->assertSame($newMem->household_id, $fork['parent_id']);

        // The 2026 original is untouched — the fork is a copy, not a move.
        $this->assertDatabaseHas('members', ['id' => $mem->id, 'first_name' => 'Ana']);

        // And the update now lands on the new year's copy.
        $this->withHeaders($h)->putJson("/api/members/{$fork['record_id']}", ['first_name' => 'Ana Maria'])
            ->assertOk()
            ->assertJsonPath('data.first_name', 'Ana Maria');
    }

    // Forking is find-or-create at every level, so a retry (or a sync replayed
    // twice on a flaky connection) must not produce duplicate 2027 rows.
    public function test_forking_twice_does_not_duplicate(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

        $fam = Family::create([
            'family_name' => 'Reyes', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id,
            'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id,
        ]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-2', 'household_name' => 'Reyes HH']);
        $mem = Member::create([
            'household_id' => $hh->id, 'first_name' => 'Ben', 'last_name' => 'Reyes',
            'birth_date' => '1988-02-02', 'sex' => 'Male', 'relationship' => 'Father', 'civil_status' => 'Married',
        ]);

        $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];
        $body = ['record_type' => 'member', 'record_id' => $mem->id];

        $a = $this->withHeaders($h)->postJson('/api/fork', $body)->assertCreated()->json('data');
        $b = $this->withHeaders($h)->postJson('/api/fork', $body)->assertCreated()->json('data');

        $this->assertSame($a['record_id'], $b['record_id']);
        // Exactly one 2027 family / household / member was added, and the 2026
        // originals still stand.
        $this->assertSame(1, Family::where('family_name', 'Reyes')->where('calendar_year', 2027)->count());
        $this->assertSame(2, Household::where('household_no', 'HH-2')->count(), '2026 + 2027 copies only');
        $this->assertSame(2, Member::where('first_name', 'Ben')->count(), '2026 + 2027 copies only');
        $this->assertSame(2, Family::where('family_name', 'Reyes')->count(), '2026 + 2027 copies only');
    }

    // A natural-key duplicate is a *different* 409 from a lock, and the client
    // must be able to tell them apart.
    public function test_duplicate_and_lock_conflicts_are_distinguishable(): void {
        $barangay = Barangay::first();
        $bhw = $this->makeUser('bhw');
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

        $payload = [
            'family_name' => 'Santos', 'purok' => 'Purok 1', 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
        ];
        $id = $this->withHeaders($h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken])
            ->postJson('/api/families', $payload)->assertCreated()->json('data.id');

        $dup = $this->withHeaders($h)->postJson('/api/families', $payload)->assertStatus(409);
        $this->assertSame('duplicate', $dup->json('code'));
        $this->assertNotSame('locked', $dup->json('code'));

        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'family', 'record_id' => $id]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->driveToReceived((int) $sub['id']);

        $this->withHeaders($h)->putJson("/api/families/{$id}", ['family_name' => 'Santos Jr'])
            ->assertStatus(409)->assertJsonPath('code', 'locked');
    }

    // Deworming and Vitamin A are semiannual: two rounds per calendar year. A
// member may be given twice in one year, but not twice in the same round.
public function test_deworming_and_vitamin_a_allow_two_rounds_per_year(): void {
    $barangay = Barangay::first();
    $bhw = $this->makeUser('bhw');
    $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

    $fam = Family::create([
        'family_name' => 'Dela Cruz', 'purok' => 'Purok 1', 'calendar_year' => 2026,
        'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
        'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id,
    ]);
    $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-D', 'household_name' => 'Dela Cruz']);
    // Deworming is for 1-19 year olds.
    $mem = Member::create([
        'household_id' => $hh->id, 'first_name' => 'Junior', 'last_name' => 'Dela Cruz',
        'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male',
        'relationship' => 'Son', 'civil_status' => 'Single',
    ]);

    $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];
    $dose = fn(array $over = []) => array_merge([
        'member_id' => $mem->id, 'deworming_type' => 'Albendazole', 'quantity' => '1 tab',
        'calendar_year' => 2026,
    ], $over);

    // Round is derived from the date when not stated.
    $r1 = $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose(['date_given' => '2026-06-15']))
        ->assertCreated()->json('data');
    $this->assertSame(1, $r1['round']);

    $r2 = $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose(['date_given' => '2026-12-10']))
        ->assertCreated()->json('data');
    $this->assertSame(2, $r2['round'], 'A dose given in December is round 2');

    // Same round again is a duplicate, even on a different date.
    $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose(['date_given' => '2026-06-20']))
        ->assertStatus(409)->assertJsonPath('code', 'duplicate');
    $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose(['date_given' => '2026-12-20']))
        ->assertStatus(409)->assertJsonPath('code', 'duplicate');

    // An explicit round is honoured.
    $explicit = $this->withHeaders($h)->postJson('/api/deworming?type=deworming',
        $dose(['date_given' => '2027-01-15', 'calendar_year' => 2027, 'round' => 1]))->assertCreated()->json('data');
    $this->assertSame(1, $explicit['round']);
    $this->withHeaders($h)->postJson('/api/deworming?type=deworming',
        $dose(['date_given' => '2027-01-20', 'calendar_year' => 2027, 'round' => 1]))->assertStatus(409);

    // Both rounds persisted as distinct rows for the same member and year.
    $this->assertSame(2, DewormingRecord::where('member_id', $mem->id)->where('calendar_year', 2026)->count());

    // Vitamin A: eligible ages are 6-59 months, so the same shape applies.
    $baby = Member::create([
        'household_id' => $hh->id, 'first_name' => 'Baby', 'last_name' => 'Dela Cruz',
        'birth_date' => now()->subMonths(12)->toDateString(), 'sex' => 'Female',
        'relationship' => 'Daughter', 'civil_status' => 'Single',
    ]);
    $vit = fn(array $over = []) => array_merge([
        'member_id' => $baby->id, 'quantity' => '200,000 IU', 'calendar_year' => 2026,
    ], $over);
    $this->withHeaders($h)->postJson('/api/deworming?type=vitamin_a', $vit(['date_given' => '2026-06-01']))->assertCreated();
    $this->withHeaders($h)->postJson('/api/deworming?type=vitamin_a', $vit(['date_given' => '2026-12-01']))->assertCreated();
    $this->withHeaders($h)->postJson('/api/deworming?type=vitamin_a', $vit(['date_given' => '2026-12-05']))->assertStatus(409);
    $this->assertSame(2, \App\Models\VitaminARecord::where('member_id', $baby->id)->count());
}

    // Deworming and Vitamin A are submitted as one batch per round, so the service
// list has to be able to show a single round. A bad round filter must not
// quietly return the other round instead.
public function test_service_list_can_filter_to_a_single_round(): void {
    $barangay = Barangay::first();
    $bhw = $this->makeUser('bhw');
    $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

    $fam = Family::create([
        'family_name' => 'Reyes', 'purok' => 'Purok 1', 'calendar_year' => 2026,
        'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
        'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id,
    ]);
    $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-R', 'household_name' => 'Reyes HH']);
    $mem = Member::create([
        'household_id' => $hh->id, 'first_name' => 'Kid', 'last_name' => 'Reyes',
        'birth_date' => now()->subYears(6)->toDateString(), 'sex' => 'Male',
        'relationship' => 'Son', 'civil_status' => 'Single',
    ]);

    $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];
    $dose = fn(array $over = []) => array_merge([
        'member_id' => $mem->id, 'deworming_type' => 'Albendazole', 'quantity' => '1 tab',
        'calendar_year' => 2026,
    ], $over);

    $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose(['date_given' => '2026-03-01']))->assertCreated();
    $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose(['date_given' => '2026-10-01']))->assertCreated();

    $list = fn($p) => $this->withHeaders($h)->getJson('/api/deworming?type=deworming&calendar_year=2026&per_page=50' . $p);
    $rows = fn($p) => $list($p)->assertOk()->json('data');

    $all = $rows('');
    $this->assertCount(2, $all);

    $r1 = $rows('&round=1');
    $this->assertCount(1, $r1);
    $this->assertSame(1, $r1[0]['round']);
    $this->assertStringStartsWith('2026-03', substr((string) $r1[0]['date_given'], 0, 7));

    $r2 = $rows('&round=2');
    $this->assertCount(1, $r2);
    $this->assertSame(2, $r2[0]['round']);

    // Nonsense values fall back to "every round" rather than returning nothing.
    $this->assertCount(2, $rows('&round=7'));
    $this->assertCount(2, $rows('&round=abc'));

    // Family planning has no round, so the filter is ignored rather than
    // emptying the list.
    $mother = Member::create([
        'household_id' => $hh->id, 'first_name' => 'Nanay', 'last_name' => 'Reyes',
        'birth_date' => now()->subYears(30)->toDateString(), 'sex' => 'Female',
        'relationship' => 'Mother', 'civil_status' => 'Married',
    ]);
    $this->withHeaders($h)->postJson('/api/deworming?type=family_planning', [
        'member_id' => $mother->id, 'calendar_year' => 2026, 'status' => 'Non-user',
    ])->assertCreated();
    $fp = $this->withHeaders($h)->getJson('/api/deworming?type=family_planning&calendar_year=2026&round=1&per_page=50')->json('data');
    $this->assertCount(1, $fp);
}

// Search must not widen the caller's scope. An ungrouped `orWhere` in the
// search clause used to escape the barangay filter, because AND binds tighter
// than OR — letting a BHW find (and download) another barangay's household by
// name.
public function test_household_and_member_search_cannot_escape_scope(): void {
    $mine = Barangay::first();
    $theirs = Barangay::where('id', '!=', $mine->id)->first();

    $bhw = $this->makeUser('bhw');
    $bhw->barangays()->attach($mine->id, ['purok' => 'Purok 1']);

    $mkFamily = function ($barangay, $purok, $name) {
        $f = Family::create([
            'family_name' => $name, 'purok' => $purok, 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
            'cluster_id' => $barangay->cluster_id, 'created_by' => null,
        ]);
        return Household::create(['family_id' => $f->id, 'household_no' => 'HH-1', 'household_name' => $name]);
    };

    // Same household name and number in both barangays.
    $okHh = $mkFamily($mine, 'Purok 1', 'Santos');
    $otherHh = $mkFamily($theirs, 'Purok 9', 'Santos');

    $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];

    $found = $this->withHeaders($h)->getJson('/api/households?search=Santos&per_page=50')->json('data');
    $ids = array_column($found, 'id');
    $this->assertContains($okHh->id, $ids);
    $this->assertNotContains($otherHh->id, $ids, 'Search returned a household from another barangay');

    // Matching on the household number must be scoped the same way.
    $byNo = $this->withHeaders($h)->getJson('/api/households?search=HH-1&per_page=50')->json('data');
    $this->assertNotContains($otherHh->id, array_column($byNo, 'id'), 'Number search leaked another barangay');

    // Same for members: identical name in both barangays.
    $okMem = Member::create([
        'household_id' => $okHh->id, 'first_name' => 'Maria', 'last_name' => 'Santos',
        'birth_date' => '1990-01-01', 'sex' => 'Female', 'relationship' => 'Mother', 'civil_status' => 'Married',
    ]);
    $otherMem = Member::create([
        'household_id' => $otherHh->id, 'first_name' => 'Maria', 'last_name' => 'Santos',
        'birth_date' => '1990-01-01', 'sex' => 'Female', 'relationship' => 'Mother', 'civil_status' => 'Married',
    ]);

    $mFound = $this->withHeaders($h)->getJson('/api/members?search=Maria&per_page=50')->json('data');
    $mIds = array_column($mFound, 'id');
    $this->assertContains($okMem->id, $mIds);
    $this->assertNotContains($otherMem->id, $mIds, 'Member search returned someone from another barangay');
}

// Searching is only half the containment. The actual download is a separate
// GET-by-id, so a BHW who could not find another barangay in search could still
// fetch it by guessing the number in the URL.
public function test_downloading_a_single_household_is_limited_to_own_barangay(): void {
    $mine = Barangay::first();
    $theirs = Barangay::where('id', '!=', $mine->id)->first();

    $bhw = $this->makeUser('bhw');
    $bhw->barangays()->attach($mine->id, ['purok' => 'Purok 1']);

    $mk = function ($barangay, $purok, $name) {
        $f = Family::create([
            'family_name' => $name, 'purok' => $purok, 'calendar_year' => 2026,
            'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id,
            'cluster_id' => $barangay->cluster_id,
        ]);
        return [$f, Household::create(['family_id' => $f->id, 'household_no' => 'HH-1', 'household_name' => $name])];
    };

    [$myFam, $myHh] = $mk($mine, 'Purok 1', 'Mine');
    [$theirFam, $theirHh] = $mk($theirs, 'Purok 9', 'Theirs');

    $theirMem = Member::create([
        'household_id' => $theirHh->id, 'first_name' => 'Private', 'last_name' => 'Person',
        'birth_date' => '1990-01-01', 'sex' => 'Female', 'relationship' => 'Mother', 'civil_status' => 'Married',
    ]);

    $h = ['Authorization' => 'Bearer ' . $bhw->createToken('t')->plainTextToken];

    $theirDose = DewormingRecord::create([
        'member_id' => $theirMem->id, 'date_given' => '2026-06-01', 'deworming_type' => 'Albendazole',
        'quantity' => '1 tab', 'calendar_year' => 2026, 'round' => 1,
        'barangay_id' => $theirs->id, 'cluster_id' => $theirs->cluster_id,
    ]);

    // Their own barangay downloads fine.
    $this->withHeaders($h)->getJson("/api/households/{$myHh->id}")
        ->assertOk()->assertJsonPath('data.household_name', 'Mine');

    // Another barangay's household, family, member and service record are not
    // reachable by direct ID.
    $this->withHeaders($h)->getJson("/api/households/{$theirHh->id}")->assertStatus(403);
    $this->withHeaders($h)->getJson("/api/families/{$theirFam->id}")->assertStatus(403);
    $this->withHeaders($h)->getJson("/api/members/{$theirMem->id}")->assertStatus(403);
    $this->withHeaders($h)->getJson("/api/deworming/{$theirDose->id}?type=deworming")->assertStatus(403);

    // A PHN, who is city-wide, is unaffected. The guard caches the resolved user
    // for the lifetime of the app instance, so it must be cleared before
    // switching identity mid-test.
    $this->app['auth']->forgetGuards();
    $phn = $this->makeUser('phn');
    $this->assertSame('phn', $phn->fresh()->role->slug, 'PHN role missing in seed');
    $ph = ['Authorization' => 'Bearer ' . $phn->createToken('t')->plainTextToken];
    $resp = $this->withHeaders($ph)->getJson("/api/households/{$theirHh->id}");
    $this->assertSame(200, $resp->status(), 'PHN should see any household: ' . $resp->getContent());
}

public function test_sync_dedup_natural_keys(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $famPayload = ['family_name' => 'Dup Fam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $b1->id];

        $first = $this->withHeaders($h)->postJson('/api/families', $famPayload)->assertCreated()->json('data.id');
        // Same family re-submitted (e.g. repeat sync) -> 409 with existing id, no duplicate
        $dup = $this->withHeaders($h)->postJson('/api/families', $famPayload)->assertStatus(409)->json();
        $this->assertEquals($first, $dup['existing_id']);
        // ...but next calendar year is a legitimately new record
        $this->withHeaders($h)->postJson('/api/families', array_merge($famPayload, ['calendar_year' => 2027]))->assertCreated();

        $hh = Household::create(['family_id' => $first, 'household_no' => 'HH-D', 'household_name' => 'Dup HH']);
        $memPayload = ['household_id' => $hh->id, 'first_name' => 'Dup', 'last_name' => 'Kid', 'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male', 'relationship' => 'Son', 'civil_status' => 'Single'];
        $memId = $this->withHeaders($h)->postJson('/api/members', $memPayload)->assertCreated()->json('data.id');
        $dupMem = $this->withHeaders($h)->postJson('/api/members', $memPayload)->assertStatus(409)->json();
        $this->assertEquals($memId, $dupMem['existing_id']);

        // Same deworming dose twice -> 409; FP twice in a year -> friendly 422
        $dose = ['member_id' => $memId, 'date_given' => now()->toDateString(), 'deworming_type' => 'Albendazole', 'quantity' => '1 tab', 'calendar_year' => 2026];
        $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose)->assertCreated();
        $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose)->assertStatus(409);
    }

    public function test_households_official_and_submittable_tabs(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $phn = $this->makeUser('phn');

        $fam = Family::create(['family_name' => 'TabFam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hhOfficial = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-O', 'household_name' => 'Official HH']);
        $hhReady = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-R', 'household_name' => 'Ready HH']);
        $mem = Member::create(['household_id' => $hhOfficial->id, 'first_name' => 'Off', 'last_name' => 'M', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);

        // Nothing official yet
        $this->assertCount(0, $this->withHeaders($h)->getJson('/api/households?official=1&calendar_year=2026')->assertOk()->json('data'));
        // Both are submittable (synced, not in-flight)
        $this->assertCount(2, $this->withHeaders($h)->getJson('/api/households?submittable=1&calendar_year=2026')->assertOk()->json('data'));

        // Receive the official household via a submission
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $b1->id, 'calendar_year' => 2026,
            'items' => [
                ['record_type' => 'household', 'record_id' => $hhOfficial->id],
                ['record_type' => 'member', 'record_id' => $mem->id],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->driveToReceived((int) $sub['id']);

        $official = $this->withHeaders($h)->getJson('/api/households?official=1&calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $official);
        $this->assertEquals($hhOfficial->id, $official[0]['id']);

        // Received household is no longer submittable; the other still is
        $ready = $this->withHeaders($h)->getJson('/api/households?submittable=1&calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $ready);
        $this->assertEquals($hhReady->id, $ready[0]['id']);
    }

    public function test_service_tabs_and_submit_gating(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $phn = $this->makeUser('phn');

        // Household A becomes official (received); household B stays working.
        $fam = Family::create(['family_name' => 'SvcFam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hhA = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-A', 'household_name' => 'Official HH']);
        $hhB = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-B', 'household_name' => 'Working HH']);
        $mkid = function ($hh) {
            return Member::create(['household_id' => $hh->id, 'first_name' => 'Kid', 'last_name' => 'H' . $hh->id, 'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male', 'relationship' => 'Son', 'civil_status' => 'Single'])->id;
        };
        $kidA = $mkid($hhA);
        $kidB = $mkid($hhB);
        $dose = function ($kid) {
            return ['member_id' => $kid, 'date_given' => now()->toDateString(), 'deworming_type' => 'Albendazole', 'quantity' => '1 tab', 'calendar_year' => 2026];
        };
        $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose($kidA))->assertCreated();
        $this->withHeaders($h)->postJson('/api/deworming?type=deworming', $dose($kidB))->assertCreated();

        // Nothing received yet: official empty, but B's household isn't official so nothing submittable either
        $this->assertCount(0, $this->withHeaders($h)->getJson('/api/deworming?type=deworming&official=1&calendar_year=2026')->assertOk()->json('data'));
        $this->assertCount(0, $this->withHeaders($h)->getJson('/api/deworming?type=deworming&submittable=1&calendar_year=2026')->assertOk()->json('data'));

        // Receive household A (with its member) via submission
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $b1->id, 'calendar_year' => 2026,
            'items' => [
                ['record_type' => 'household', 'record_id' => $hhA->id],
                ['record_type' => 'member', 'record_id' => $kidA],
            ],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->driveToReceived((int) $sub['id']);

        // A's dose is now submittable (household official); B's is blocked
        $ready = $this->withHeaders($h)->getJson('/api/deworming?type=deworming&submittable=1&calendar_year=2026')->assertOk()->json('data');
        $this->assertCount(1, $ready);

        // Submitting B's dose directly is rejected by the server gate
        $doseB = DewormingRecord::where('member_id', $kidB)->first();
        $this->withHeaders($h)->postJson('/api/submissions', [
            'barangay_id' => $b1->id, 'calendar_year' => 2026, 'submission_type' => 'deworming',
            'items' => [['record_type' => 'deworming', 'record_id' => $doseB->id]],
        ])->assertStatus(422);
    }

    public function test_service_household_filter(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $fam = Family::create(['family_name' => 'HHF', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-1', 'household_name' => 'H1']);
        $other = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-2', 'household_name' => 'H2']);
        $mkid = fn($hhId) => Member::create(['household_id' => $hhId, 'first_name' => 'K', 'last_name' => 'L', 'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Male', 'relationship' => 'Son', 'civil_status' => 'Single'])->id;
        $k1 = $mkid($hh->id);
        $mkid($other->id);
        $dose = ['date_given' => now()->toDateString(), 'deworming_type' => 'Albendazole', 'quantity' => '1 tab', 'calendar_year' => 2026];
        $this->withHeaders($h)->postJson('/api/deworming?type=deworming', array_merge($dose, ['member_id' => $k1]))->assertCreated();
        $list = $this->withHeaders($h)->getJson("/api/deworming?type=deworming&household_id={$hh->id}")->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertEquals($k1, $list[0]['member_id']);
    }

    public function test_family_head_is_one_per_family(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        $fam = Family::create(['family_name' => 'HeadFam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hh1 = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-1', 'household_name' => 'H1']);
        $hh2 = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-2', 'household_name' => 'H2']);
        $mkid = fn($hhId, $fn) => Member::create(['household_id' => $hhId, 'first_name' => $fn, 'last_name' => 'L', 'birth_date' => now()->subYears(30)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Married'])->id;
        $m1 = $mkid($hh1->id, 'A');
        $m2 = $mkid($hh2->id, 'B');

        // Head can come from any household of the family (only one head total).
        // Setting a new head automatically unmarks the old one (is_head flag).
        $this->withHeaders($h)->putJson("/api/families/{$fam->id}", ['head_member_id' => $m2])->assertOk();
        $this->assertTrue(Member::find($m2)->is_head);
        $this->assertFalse(Member::find($m1)->is_head);
        $this->withHeaders($h)->putJson("/api/families/{$fam->id}", ['head_member_id' => $m1])->assertOk();
        $this->assertTrue(Member::find($m1)->is_head);
        $this->assertFalse(Member::find($m2)->is_head);

        // Outsider from another family is rejected
        $fam2 = Family::create(['family_name' => 'Other', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hhO = Household::create(['family_id' => $fam2->id, 'household_no' => 'HH-O', 'household_name' => 'HO']);
        $outsider = $mkid($hhO->id, 'Z');
        $this->withHeaders($h)->putJson("/api/families/{$fam->id}", ['head_member_id' => $outsider])->assertStatus(422);

        // Deleting the head member leaves no heads in the family
        $this->withHeaders($h)->deleteJson("/api/members/{$m1}")->assertOk();
        $this->assertEquals(0, Member::where('is_head', true)->whereIn('household_id', [$hh1->id, $hh2->id])->count());
    }

    public function test_wra_lists_women_15_to_49_scoped_and_official(): void {
        $bhw = $this->makeUser('bhw');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);
        $tok = $this->postJson('/api/login', ['username' => $bhw->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        $fam = Family::create(['family_name' => 'WraFam', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-W', 'household_name' => 'WRA HH']);
        $mk = fn($sex, $years, $fn) => Member::create(['household_id' => $hh->id, 'first_name' => $fn, 'last_name' => 'W', 'birth_date' => now()->subYears($years)->toDateString(), 'sex' => $sex, 'relationship' => 'Member', 'civil_status' => 'Single'])->id;
        $wraId = $mk('Female', 25, 'Wra');
        $teenId = $mk('Female', 17, 'Teen');
        $mk('Female', 10, 'Kid');   // too young
        $mk('Female', 55, 'Senior'); // too old
        $mk('Male', 30, 'Man');     // wrong sex

        // Working list sees the two eligible women (10 and 55 fall outside 15-49)
        $working = $this->withHeaders($h)->getJson('/api/wra?official=0')->assertOk()->json();
        $this->assertEquals(2, $working['summary']['total']);
        $this->assertEquals(1, $working['summary']['age_15_19']);
        $this->assertEquals(1, $working['summary']['age_20_49']);
        $this->assertEquals(25, collect($working['data'])->firstWhere('id', $wraId)['age_years']);

        // Official list is empty until PHN receives
        $this->assertEquals([], $this->withHeaders($h)->getJson('/api/wra')->assertOk()->json('data'));

        // Receive one member -> official list shows exactly her
        $phn = $this->makeUser('phn');
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $b1->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $teenId]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->driveToReceived((int) $sub['id']);
        $official = $this->withHeaders($h)->getJson('/api/wra')->assertOk()->json('data');
        $this->assertCount(1, $official);
        $this->assertEquals($teenId, $official[0]['id']);
    }

    public function test_per_role_dashboards(): void {
        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'sanctum')->getJson('/api/dashboard')
            ->assertOk()->assertJsonStructure(['data' => ['totals' => ['bhw', 'bhwHead', 'rhm', 'rhmHead', 'phn'], 'clusters', 'barangays']]);
        $bhw = $this->makeUser('bhw');
        $this->actingAs($bhw, 'sanctum')->getJson('/api/dashboard')
            ->assertOk()->assertJsonStructure(['data' => ['assignment', 'households', 'members', 'records']]);
        $phn = $this->makeUser('phn');
        $this->actingAs($phn, 'sanctum')->getJson('/api/dashboard')
            ->assertOk()->assertJsonStructure(['data' => ['receivedSubmissions', 'officialMembers']]);
    }

    public function test_submission_workflow_phn_receipt_is_official(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

        $fam = Family::create(['family_name' => 'Santos', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-9', 'household_name' => 'Santos']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'Ana', 'last_name' => 'Santos', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Married']);

        $tBhw = $bhw->createToken('t')->plainTextToken;
        $sub = $this->withToken($tBhw)->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026, 'submission_type' => 'household',
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');

        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'forward'])->assertOk();
        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'forward'])->assertOk();
        // Masterlist should be empty before PHN receipt
        $this->actingAs($phn, 'sanctum')->getJson('/api/masterlist?calendar_year=2026')->assertOk()->assertJsonPath('meta.official_only', true);
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$sub['id']}/transition", ['action' => 'receive'])->assertOk();
        $list = $this->actingAs($phn, 'sanctum')->getJson('/api/masterlist?calendar_year=2026&include_all=1')->assertOk()->json();
        $this->assertNotEmpty($list['data'] ?? $list);
    }

    // §9 routing: a desk must not see a batch that has not reached it, and a
    // role must not act on one it was not handed. Guards the whole chain.
    public function test_submission_routing_is_stage_gated(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $rhm->clusters()->attach($barangay->cluster_id);

        $fam = Family::create(['family_name' => 'Routing', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-R', 'household_name' => 'Routing HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'R', 'last_name' => 'Routing', 'birth_date' => now()->subYears(30)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Married']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $id = (int) $sub['id'];

        // A draft is the BHW's private working state: nobody else sees it.
        $this->actingAs($bhw, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        // Submitted: on the BHW Head's desk only.
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($rhm, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        // The PHN cannot receive work no supervisor has reviewed, and the RHM
        // cannot forward a batch the BHW Head never passed on.
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'receive'])->assertStatus(403);
        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertStatus(403);

        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        // Forwarded to RHM: RHM sees it, PHN still does not. The BHW Head keeps
        // sight of it too — forwarding hands it on, it does not remove it.
        $this->actingAs($rhm, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'receive'])->assertStatus(403);

        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
        // Still with the BHW Head while the PHN has not received it.
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);

        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'receive'])->assertOk();
        $this->assertSame('received', Submission::find($id)->status);
        // Official now, so it leaves the BHW Head's working list.
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
    }

    // ?stage= filters on the routing chain, which is what a reviewer scans by.
    public function test_submission_stage_filter(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $rhm->clusters()->attach($barangay->cluster_id);
        $fam = Family::create(['family_name' => 'Staged', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-S1', 'household_name' => 'Staged']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'S', 'last_name' => 'Staged', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $id = (int) $sub['id'];

        // Queried as the submitting BHW: they see their own batch at every
        // stage, so a stage filter is measured without a visibility filter on
        // top of it.
        $seen = fn(string $stage) => collect($this->actingAs($bhw, 'sanctum')
            ->getJson("/api/submissions?stage=" . urlencode($stage))->assertOk()->json('data'))->pluck('id')->all();

        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->assertSame([$id], $seen('BHW Head'));
        $this->assertSame([], $seen('RHM'));

        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->assertSame([$id], $seen('RHM'));
        $this->assertSame([], $seen('BHW Head'));

        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->assertSame([$id], $seen('PHN'));
        $this->assertSame([], $seen('RHM'));
    }

    // The queue row must answer "which family, which household, how many
    // people" without opening the batch — items alone only hold type+id.
    public function test_submission_index_carries_family_summary(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'Dela Cruz', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-14', 'household_name' => 'Dela Cruz HH']);
        $mk = fn($n) => Member::create(['household_id' => $hh->id, 'first_name' => $n, 'last_name' => 'D', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single'])->id;
        $m1 = $mk('Ana'); $m2 = $mk('Ben'); $m3 = $mk('Cara');

        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [
                ['record_type' => 'household', 'record_id' => $hh->id],
                ['record_type' => 'member', 'record_id' => $m1],
                ['record_type' => 'member', 'record_id' => $m2],
                ['record_type' => 'member', 'record_id' => $m3],
            ],
        ])->assertCreated()->json('data');

        $row = $this->actingAs($bhw, 'sanctum')->getJson('/api/submissions')->assertOk()->json('data.0');
        $this->assertSame($sub['id'], $row['id']);
        $this->assertSame(3, $row['summary']['members']);
        $this->assertSame(1, $row['summary']['household_count']);
        $this->assertSame(['HH-14'], $row['summary']['household_numbers']);
        $this->assertSame(['Dela Cruz'], $row['summary']['family_names']);
    }

    // ?status= takes a comma list so a client can find every submission it
    // could still act on, and confirm a comma value is not treated literally.
    public function test_submission_status_filter_accepts_multiple_values(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $fam = Family::create(['family_name' => 'Multi', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-M1', 'household_name' => 'M1']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'M', 'last_name' => 'Multi', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $new = fn() => $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');

        $a = $new(); $b = $new();
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$a['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$a['id']}/transition", ['action' => 'reject', 'remarks' => 'no'])->assertOk();
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$b['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$b['id']}/transition", ['action' => 'return', 'remarks' => 'fix'])->assertOk();

        $open = $this->actingAs($bhw, 'sanctum')->getJson('/api/submissions?status=returned,rejected')->assertOk()->json('data');
        $this->assertCount(2, $open);
        $this->assertEqualsCanonicalizing(
            [$a['id'], $b['id']],
            collect($open)->pluck('id')->all()
        );
    }

    // Rebuilding a batch after a rejection must retire the old row, otherwise
    // the same household appears twice in the BHW's queue (§3).
    public function test_rebuilding_a_batch_supersedes_the_rejected_one(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $fam = Family::create(['family_name' => 'Twin', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-T1', 'household_name' => 'Twin HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'T', 'last_name' => 'Twin', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $payload = [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $hh->id], ['record_type' => 'member', 'record_id' => $mem->id]],
        ];

        $old = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', $payload)->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$old['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$old['id']}/transition", ['action' => 'reject', 'remarks' => 'redo'])->assertOk();

        // BHW rebuilds the batch instead of resubmitting it.
        $new = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', $payload)->assertCreated()->json('data');
        $this->assertNotSame($old['id'], $new['id']);

        $oldRow = Submission::find($old['id']);
        $this->assertTrue($oldRow->isSuperseded());
        $this->assertSame((int) $new['id'], (int) $oldRow->superseded_by_id);
        $this->assertSame('rejected', $oldRow->status, 'Superseding must not rewrite history.');
        // A rejection is its own stage, not a completed workflow.
        $this->assertSame('Rejected', $oldRow->current_stage);

        // Exactly one row left in the BHW's queue, and it is the live one.
        $queue = $this->actingAs($bhw, 'sanctum')->getJson('/api/submissions')->assertOk()->json('data');
        $this->assertCount(1, $queue);
        $this->assertSame((int) $new['id'], $queue[0]['id']);
        $this->assertSame('draft', $queue[0]['status']);

        // Admin keeps visibility for auditing.
        $admin = $this->makeUser('admin');
        $this->assertCount(2, $this->actingAs($admin, 'sanctum')->getJson('/api/submissions')->assertOk()->json('data'));
    }

    // A batch built from different records must NOT retire an unrelated one.
    public function test_unrelated_batch_does_not_supersede(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $fam = Family::create(['family_name' => 'Distinct', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $a = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-A', 'household_name' => 'A']);
        $b = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-B', 'household_name' => 'B']);

        $one = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $a->id]],
        ])->assertCreated()->json('data');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$one['id']}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$one['id']}/transition", ['action' => 'reject', 'remarks' => 'x'])->assertOk();

        $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $b->id]],
        ])->assertCreated();

        $this->assertFalse(Submission::find($one['id'])->isSuperseded());
        $this->assertCount(2, $this->actingAs($bhw, 'sanctum')->getJson('/api/submissions')->assertOk()->json('data'));
    }

    // The BHW Head's desk is two choices: forward it, or send it back.
    // 'approve' was removed — it changed no stage, so it could never advance
    // anything and only produced a status nothing else acts on.
    public function test_bhw_head_has_only_forward_and_return(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $fam = Family::create(['family_name' => 'TwoChoice', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-2C', 'household_name' => 'Two Choice']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'T', 'last_name' => 'Choice', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $id = (int) $sub['id'];
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();

        // No longer a transition at all, on any desk.
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'approve'])->assertStatus(403);
        $this->assertSame('submitted', Submission::find($id)->status);
        $this->assertSame('BHW Head', Submission::find($id)->current_stage);

        // Forwarding straight from 'submitted' is the supported path.
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->assertSame('forwarded', Submission::find($id)->status);
        $this->assertSame('RHM', Submission::find($id)->current_stage);
    }

    // A rejected batch clears the reviewers' queues but stays with the BHW,
    // who fixes it and resubmits — it comes back as 'submitted'.
    public function test_rejected_submission_clears_desks_and_can_be_resubmitted(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);

        $fam = Family::create(['family_name' => 'RejectMe', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-X', 'household_name' => 'Reject HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'X', 'last_name' => 'Reject', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $id = (int) $sub['id'];

        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", [
            'action' => 'reject', 'remarks' => 'Missing birth dates',
        ])->assertOk();
        $this->assertSame('rejected', Submission::find($id)->status);

        // Gone from every reviewing desk; still visible to the BHW who owns it.
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($bhw, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);

        // Rejection is not terminal: the BHW corrects and resubmits, and the
        // same submission returns to the BHW Head's desk as 'submitted'.
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->assertSame('submitted', Submission::find($id)->status);
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
    }

    // Review modal payload: stored (type, id) pairs come back as real values
    // nested with household/member ids so the UI can group them.
    public function test_submission_show_hydrates_records(): void {
        $bhw = $this->makeUser('bhw');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'Hydrate', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-77', 'household_name' => 'Hydrate HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'Hydra', 'last_name' => 'Rate', 'birth_date' => now()->subYears(4)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [
                ['record_type' => 'household', 'record_id' => $hh->id],
                ['record_type' => 'member', 'record_id' => $mem->id],
            ],
        ])->assertCreated()->json('data');

        $show = $this->actingAs($bhw, 'sanctum')->getJson("/api/submissions/{$sub['id']}")->assertOk()->json('data');
        $this->assertCount(2, $show['records']);
        foreach ($show['records'] as $r) {
            $this->assertFalse($r['missing'] ?? false);
            $this->assertSame($hh->id, $r['household_id']);
            $this->assertSame($fam->id, $r['family_id']);
        }
        $memberRow = collect($show['records'])->firstWhere('record_type', 'member');
        $this->assertSame('Hydra', $memberRow['detail']['first_name']);
        $this->assertSame($mem->id, $memberRow['member_id']);
        $hhRow = collect($show['records'])->firstWhere('record_type', 'household');
        $this->assertSame('HH-77', $hhRow['detail']['household_no']);
    }
    public function test_returned_submission_can_be_resubmitted(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $fam = Family::create(['family_name' => 'Returned', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Natural', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-B', 'household_name' => 'Returned HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'B', 'last_name' => 'Back', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $id = (int) $sub['id'];

        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'return', 'remarks' => 'Fix the birth date'])->assertOk();
        $this->assertSame('returned', Submission::find($id)->status);

        // Back on the BHW Head's desk (stage returns to 'BHW Head') while the
        // BHW corrects and resubmits.
        $this->actingAs($head, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.status', 'returned');
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->assertSame('submitted', Submission::find($id)->status);
    }

    public function test_username_is_required_and_unique(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $this->withToken($tok)->postJson('/api/users', [
            'name' => 'Dup', 'username' => $admin->username, 'password' => 'password123', 'role_slug' => 'phn',
        ])->assertStatus(422);
        $this->withToken($tok)->postJson('/api/users', [
            'name' => 'No Username', 'password' => 'password123', 'role_slug' => 'phn',
        ])->assertStatus(422);
    }

    public function test_admin_manages_clusters_and_transfers(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        // Create a new cluster
        $c = $this->withHeaders($h)->postJson('/api/clusters', ['name' => 'Cluster 11', 'code' => 'C11'])->assertCreated()->json('data');

        // Move two barangays in (one transferred from Cluster 1)
        $b1 = Barangay::where('cluster_id', Cluster::where('code', 'C1')->first()->id)->first();
        $unassigned = Barangay::create(['name' => 'Testville', 'cluster_id' => null]);
        $this->withHeaders($h)->putJson("/api/clusters/{$c['id']}/barangays", ['barangay_ids' => [$b1->id, $unassigned->id]])->assertOk();
        $this->assertEquals($c['id'], $b1->fresh()->cluster_id);
        $this->assertEquals($c['id'], $unassigned->fresh()->cluster_id);

        // Designate an RHM Head as cluster head
        $rhmHead = $this->makeUser('rhm-head');
        $this->withHeaders($h)->postJson('/api/assign-cluster-head', ['cluster_id' => $c['id'], 'user_id' => $rhmHead->id])->assertOk();
        $this->assertEquals($rhmHead->id, Cluster::find($c['id'])->head_user_id);

        // Non-head cannot be designated
        $rhm = $this->makeUser('rhm');
        $this->withHeaders($h)->postJson('/api/assign-cluster-head', ['cluster_id' => $c['id'], 'user_id' => $rhm->id])->assertStatus(422);
    }

    // An RHM Head leads exactly one cluster (§4). Assigning them to a second
    // must MOVE them, not widen their scope across both.
    public function test_rhm_head_belongs_to_only_one_cluster(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $head = $this->makeUser('rhm-head');
        $c1 = Cluster::first();
        $c2 = Cluster::where('id', '!=', $c1->id)->first();

        $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $head->id, 'cluster_id' => $c1->id,
        ])->assertOk();
        $this->assertEqualsCanonicalizing([$c1->id], $head->fresh()->clusters->pluck('id')->all());

        $res = $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $head->id, 'cluster_id' => $c2->id,
        ])->assertOk();
        $this->assertEqualsCanonicalizing([$c2->id], $res->json('data.clusters.*.id'));
        $this->assertEqualsCanonicalizing([$c1->id], $res->json('moved_from'));
        $this->assertCount(1, $head->fresh()->clusters);
    }

    // Being cluster head and being assigned to a cluster are both exclusive:
    // headship follows the account rather than being left behind on the old one.
    public function test_cluster_headship_moves_with_the_account(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $head = $this->makeUser('rhm-head');
        $c1 = Cluster::first();
        $c2 = Cluster::where('id', '!=', $c1->id)->first();

        $this->withHeaders($h)->postJson('/api/assign-cluster-head', [
            'cluster_id' => $c1->id, 'user_id' => $head->id,
        ])->assertOk();
        $this->assertSame($head->id, Cluster::find($c1->id)->head_user_id);

        $this->withHeaders($h)->postJson('/api/assign-cluster-head', [
            'cluster_id' => $c2->id, 'user_id' => $head->id,
        ])->assertOk();
        $this->assertNull(Cluster::find($c1->id)->head_user_id, 'Old cluster must release the head.');
        $this->assertSame($head->id, Cluster::find($c2->id)->head_user_id);
        $this->assertCount(1, $head->fresh()->clusters);
    }

    // The page could assign staff but never showed who was there, so an
    // assignment was invisible on the cluster it belonged to.
    public function test_clusters_endpoint_lists_assigned_staff(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $head = $this->makeUser('rhm-head');
        $cluster = Cluster::first();
        $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $head->id, 'cluster_id' => $cluster->id,
        ])->assertOk();

        $row = collect($this->withHeaders($h)->getJson('/api/clusters')->assertOk()->json('data'))
            ->firstWhere('id', $cluster->id);
        $this->assertNotNull($row);
        $this->assertCount(1, $row['users']);
        $this->assertSame($head->id, $row['users'][0]['id']);
        $this->assertSame('rhm-head', $row['users'][0]['role']['slug']);
        // Assigning the cluster's RHM Head designates them as its head, so the
        // card cannot read "Unassigned" while naming them right below it.
        $this->assertSame($head->id, $row['head']['id']);
        $this->assertSame($head->id, Cluster::find($cluster->id)->head_user_id);
    }

    // One RHM Head per cluster, and one cluster per RHM Head — one to one.
    // A second RHM Head cannot displace the incumbent.
    public function test_cluster_rejects_a_second_rhm_head(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $incumbent = $this->makeUser('rhm-head');
        $challenger = $this->makeUser('rhm-head');
        $cluster = Cluster::first();

        $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $incumbent->id, 'cluster_id' => $cluster->id,
        ])->assertOk();

        $denied = $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $challenger->id, 'cluster_id' => $cluster->id,
        ])->assertStatus(422);
        $this->assertSame($incumbent->id, $denied->json('incumbent_id'));
        $this->assertCount(0, $challenger->fresh()->clusters, 'A rejected assignment must not attach.');

        // Removing the incumbent frees the cluster for someone else.
        $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $incumbent->id, 'cluster_id' => null,
        ])->assertOk();
        $this->assertCount(0, $incumbent->fresh()->clusters);
        $this->assertNull(Cluster::find($cluster->id)->head_user_id, 'Detaching must release headship.');

        $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
            'user_id' => $challenger->id, 'cluster_id' => $cluster->id,
        ])->assertOk();
        $this->assertSame($challenger->id, Cluster::find($cluster->id)->head_user_id);
    }

    // A cluster holds many RHMs — that half is not restricted to one.
    public function test_cluster_accepts_many_rhms(): void {
        $admin = $this->makeUser('admin');
        $tok = $this->postJson('/api/login', ['username' => $admin->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $cluster = Cluster::first();

        foreach ([1, 2, 3] as $_) {
            $rhm = $this->makeUser('rhm');
            $this->withHeaders($h)->postJson('/api/assign-user-cluster', [
                'user_id' => $rhm->id, 'cluster_id' => $cluster->id,
            ])->assertOk();
        }
        $this->assertCount(3, Cluster::find($cluster->id)->users);
        $this->assertNull(Cluster::find($cluster->id)->head_user_id, 'RHMs are not cluster heads.');
    }

    // An RHM validates submissions but manages nobody: no account creation,
    // no RHM, and certainly no RHM Head.
    public function test_rhm_cannot_create_any_account(): void {
        $rhm = $this->makeUser('rhm');
        $tok = $this->postJson('/api/login', ['username' => $rhm->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];
        $cluster = Cluster::first();

        foreach (['rhm', 'rhm-head', 'bhw'] as $role) {
            $this->withHeaders($h)->postJson('/api/users', [
                'name' => 'Nope ' . $role, 'username' => 'nope_' . $role, 'password' => 'password123',
                'role_slug' => $role, 'cluster_id' => $cluster->id,
            ])->assertStatus(403);
        }
        $this->assertSame(0, User::where('username', 'like', 'nope_%')->count());
    }

    // RHM Head creates RHM only — never an RHM Head or anyone else.
    public function test_rhm_head_creates_rhm_but_not_rhm_head(): void {
        $head = $this->makeUser('rhm-head');
        $cluster = Cluster::first();
        $head->clusters()->attach($cluster->id);
        $tok = $this->postJson('/api/login', ['username' => $head->username, 'password' => 'password'])->assertOk()->json('token');
        $h = ['Authorization' => "Bearer {$tok}"];

        $made = $this->withHeaders($h)->postJson('/api/users', [
            'name' => 'Rhea', 'username' => 'rhea_rhm', 'password' => 'password123',
            'role_slug' => 'rhm', 'cluster_id' => $cluster->id,
        ])->assertCreated();
        $this->assertSame('rhm', $made->json('data.role.slug'));
        $this->assertEqualsCanonicalizing([$cluster->id], $made->json('data.clusters.*.id'));

        // Cannot escalate by minting another RHM Head.
        $this->withHeaders($h)->postJson('/api/users', [
            'name' => 'Fake Head', 'username' => 'fake_head', 'password' => 'password123',
            'role_slug' => 'rhm-head', 'cluster_id' => $cluster->id,
        ])->assertStatus(403);
        // Nor outside their own cluster.
        $other = Cluster::where('id', '!=', $cluster->id)->first();
        $this->withHeaders($h)->postJson('/api/users', [
            'name' => 'Outsider', 'username' => 'outsider', 'password' => 'password123',
            'role_slug' => 'rhm', 'cluster_id' => $other->id,
        ])->assertStatus(403);
    }

    // RHM validates a batch the BHW Head already passed: it may forward it to
    // the PHN or send it back for correction, but never reject — nothing in
    // the workflow rejects any more.
    public function test_rhm_forwards_or_returns_but_cannot_reject(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $rhmHead = $this->makeUser('rhm-head');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $fam = Family::create(['family_name' => 'RhmOnly', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-RF', 'household_name' => 'RHM Forward']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'R', 'last_name' => 'Fwd', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $build = fn() => (int) $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data.id');

        // Both RHM roles can send a batch back, with a reason.
        foreach ([$rhm, $rhmHead] as $actor) {
            $id = $build();
            $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
            $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
            $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$id}/transition", [
                'action' => 'return', 'remarks' => 'Birth date missing',
            ])->assertOk();
            $this->assertSame('returned', Submission::find($id)->status);
            $this->assertSame('BHW Head', Submission::find($id)->current_stage, 'Return sends it back to the BHW.');
        }

        // Reject is gone everywhere: not at the RHM, not at the PHN.
        $id = $build();
        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$id}/transition", [
            'action' => 'reject', 'remarks' => 'no',
        ])->assertStatus(403);

        // Forwarding to the PHN is the other thing they can do.
        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->assertSame('PHN', Submission::find($id)->current_stage);
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$id}/transition", [
            'action' => 'reject', 'remarks' => 'no',
        ])->assertStatus(403);
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'receive'])->assertOk();
        $this->assertSame('received', Submission::find($id)->status);
    }

    // Once received, the PHN's queue is done — the records themselves are the
    // deliverable and they live in /records.
    public function test_received_submission_leaves_the_phn_queue(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);
        $head->barangays()->attach($barangay->id, ['purok' => null]);
        $fam = Family::create(['family_name' => 'Official', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-OF', 'household_name' => 'Official HH']);
        $mem = Member::create(['household_id' => $hh->id, 'first_name' => 'O', 'last_name' => 'Ficial', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $sub = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $hh->id], ['record_type' => 'member', 'record_id' => $mem->id]],
        ])->assertCreated()->json('data');
        $id = (int) $sub['id'];

        $this->actingAs($bhw, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'submit'])->assertOk();
        $this->actingAs($head, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();
        $this->actingAs($rhm, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'forward'])->assertOk();

        // On the PHN's desk, awaiting receipt.
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->actingAs($phn, 'sanctum')->postJson("/api/submissions/{$id}/transition", ['action' => 'receive'])->assertOk();

        // Gone from the queue, and visible as an official record instead.
        $this->actingAs($phn, 'sanctum')->getJson('/api/submissions')->assertOk()->assertJsonCount(0, 'data');
        $records = $this->actingAs($phn, 'sanctum')->getJson('/api/records')->assertOk()->json('data');
        $this->assertContains($hh->id, collect($records)->pluck('record_id')->all());
    }

    // Official records are locked, so history comes from the household's
    // per-year copies rather than a change log.
    public function test_record_detail_returns_year_over_year_history(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

        // Same household recorded in two calendar years, both made official.
        $makeYear = function (int $year, string $size) use ($barangay, $bhw) {
            $fam = Family::create(['family_name' => 'History', 'purok' => 'Purok 1', 'calendar_year' => $year, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
            $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-H1', 'household_name' => 'History HH', 'is_4ps' => $size === 'big']);
            Member::create(['household_id' => $hh->id, 'first_name' => 'H', 'last_name' => 'Story', 'birth_date' => now()->subYears(20)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
            return $hh;
        };
        $lastYear = $makeYear(2025, 'small');
        $thisYear = $makeYear(2026, 'big');

        $submit = function ($hh) use ($bhw, $barangay, $head, $rhm, $phn) {
            $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
                'barangay_id' => $barangay->id, 'calendar_year' => $hh->family->calendar_year,
                'items' => [['record_type' => 'household', 'record_id' => $hh->id]],
            ])->assertCreated()->json('data');
            foreach ([[$bhw, 'submit'], [$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']] as [$actor, $action]) {
                $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
            }
        };
        $submit($lastYear);
        $submit($thisYear);

        $res = $this->actingAs($phn, 'sanctum')->getJson("/api/records/household/{$thisYear->id}")->assertOk()->json();
        $this->assertSame($thisYear->id, $res['data']['record_id']);
        $this->assertSame('barangay + household number + family name', $res['history']['matched_by']);

        $years = collect($res['history']['years']);
        $this->assertCount(2, $years);
        $this->assertSame([2026, 2025], $years->pluck('calendar_year')->all(), 'Newest year first.');
        $this->assertTrue($years->firstWhere('calendar_year', 2026)['current']);
        $this->assertFalse($years->firstWhere('calendar_year', 2025)['current']);
        // The earlier year is reachable, with its own roster.
        $this->assertCount(1, $years->firstWhere('calendar_year', 2025)['members']);
    }

    // A unit-scoped role must not read a record outside its scope by guessing an id.
    public function test_record_detail_respects_scope(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $mine = Barangay::first();
        $theirs = Barangay::where('id', '!=', $mine->id)->first();
        $bhw->barangays()->attach($mine->id, ['purok' => 'Purok 1']);

        $fam = Family::create(['family_name' => 'Scoped', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $theirs->id, 'cluster_id' => $theirs->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-SC', 'household_name' => 'Other barangay']);
        $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $theirs->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $hh->id]],
        ])->assertCreated()->json('data');
        foreach ([[$bhw, 'submit'], [$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']] as [$actor, $action]) {
            $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
        }

        $this->actingAs($phn, 'sanctum')->getJson("/api/records/household/{$hh->id}")->assertOk();
        $this->actingAs($bhw, 'sanctum')->getJson("/api/records/household/{$hh->id}")->assertStatus(404);
    }

    // Opening a record must list its household's members with their details and
    // their service records, so a reviewer can expand a person and read them.
    public function test_record_detail_lists_members_with_their_services(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $barangay = Barangay::first();
        $bhw->barangays()->attach($barangay->id, ['purok' => 'Purok 1']);

        $fam = Family::create(['family_name' => 'Browse', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $barangay->id, 'cluster_id' => $barangay->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-BR', 'household_name' => 'Browse HH']);
        $ana = Member::create(['household_id' => $hh->id, 'first_name' => 'Ana', 'last_name' => 'Browse', 'birth_date' => now()->subYears(8)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Married', 'philhealth_id' => 'PH-1', 'is_head' => true]);
        $ben = Member::create(['household_id' => $hh->id, 'first_name' => 'Ben', 'last_name' => 'Browse', 'birth_date' => now()->subYears(40)->toDateString(), 'sex' => 'Male', 'relationship' => 'Spouse', 'civil_status' => 'Married']);
        DewormingRecord::create(['member_id' => $ana->id, 'date_given' => now()->toDateString(), 'deworming_type' => 'Albendazole', 'quantity' => '1 tab', 'calendar_year' => 2026, 'barangay_id' => $barangay->id]);
        FamilyPlanningRecord::create(['member_id' => $ana->id, 'calendar_year' => 2026, 'status' => 'User', 'method_used' => 'Pills', 'number_of_children' => 2, 'barangay_id' => $barangay->id]);

        $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
            'barangay_id' => $barangay->id, 'calendar_year' => 2026,
            'items' => [['record_type' => 'household', 'record_id' => $hh->id]],
        ])->assertCreated()->json('data');
        foreach ([[$bhw, 'submit'], [$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']] as [$actor, $action]) {
            $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
        }

        $res = $this->actingAs($phn, 'sanctum')->getJson("/api/records/household/{$hh->id}")->assertOk()->json();
        $members = collect($res['household']['members']);
        $this->assertCount(2, $members);

        $m = $members->firstWhere('id', $ana->id);
        $this->assertSame('Ana Browse', $m['name']);
        $this->assertTrue($m['is_head']);
        $this->assertSame('Married', $m['detail']['civil_status']);
        $this->assertSame('PH-1', $m['detail']['philhealth_id']);
        $this->assertSame(8, $m['age_years']);
        // Their own services, not a sibling's.
        $this->assertCount(1, $m['services']['deworming']);
        $this->assertSame('Albendazole', $m['services']['deworming'][0]['deworming_type']);
        $this->assertCount(1, $m['services']['family_planning']);
        $this->assertSame([], $m['services']['vitamin_a']);
        $this->assertCount(0, $members->firstWhere('id', $ben->id)['services']['deworming']);
    }

    // A reviewer comparing several barangays at once selects more than one.
    // /records only ever holds PHN-received records, so each fixture has to
    // walk the whole chain to become official first.
    public function test_records_filter_accepts_multiple_barangays(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $bhw->barangays()->attach(Barangay::pluck('id')->all(), ['purok' => 'P1']);

        $receive = function (Household $hh) use ($bhw, $head, $rhm, $phn) {
            $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
                'barangay_id' => $hh->family->barangay_id, 'calendar_year' => 2026,
                'items' => [['record_type' => 'household', 'record_id' => $hh->id]],
            ])->assertCreated()->json('data');
            foreach ([[$bhw, 'submit'], [$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']] as [$actor, $action]) {
                $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
            }
        };

        $make = function (Barangay $b, string $name) use ($receive, $bhw) {
            $fam = Family::create(['family_name' => $name, 'purok' => 'P1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $b->id, 'cluster_id' => $b->cluster_id, 'created_by' => $bhw->id]);
            $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-' . $b->id, 'household_name' => $name . ' HH']);
            $receive($hh);
            return $hh;
        };

        $b1 = Barangay::first();
        $b2 = Barangay::where('id', '!=', $b1->id)->first();
        $b3 = Barangay::whereNotIn('id', [$b1->id, $b2->id])->first();
        $h1 = $make($b1, 'First');
        $h2 = $make($b2, 'Second');
        $h3 = $make($b3, 'Third');

        $idsFor = function (string $qs) use ($phn) {
            $rows = collect($this->actingAs($phn, 'sanctum')
                ->getJson("/api/records?type=household&{$qs}")->assertOk()->json('data'))->pluck('record_id');
            return $rows->sort()->values()->all();
        };

        $both = collect([$h1->id, $h2->id])->sort()->values()->all();
        $allThree = collect([$h1->id, $h2->id, $h3->id])->sort()->values()->all();

        // Comma list and array form both select several barangays.
        $this->assertEquals($both, $idsFor("barangay_ids={$b1->id},{$b2->id}"));
        $this->assertEquals($both, $idsFor("barangay_ids[]={$b1->id}&barangay_ids[]={$b2->id}"));
        // A single value still works, and no filter means everything.
        $this->assertEquals([$h1->id], $idsFor("barangay_id={$b1->id}"));
        $this->assertEquals($allThree, $idsFor(''));
        // Duplicates and junk do not widen or break the filter.
        $this->assertEquals([$h1->id], $idsFor("barangay_ids={$b1->id},{$b1->id},0"));
    }

    // The feed shows household size so a reviewer need not open each record.
    // This guards the eager-load: a missing relation quietly yields 0, not an
    // error, which is exactly how this regressed before.
    public function test_records_report_household_member_count(): void {
        $bhw = $this->makeUser('bhw');
        $head = $this->makeUser('bhw-head');
        $rhm = $this->makeUser('rhm');
        $phn = $this->makeUser('phn');
        $b1 = Barangay::first();
        $bhw->barangays()->attach($b1->id, ['purok' => 'Purok 1']);

        $fam = Family::create(['family_name' => 'Counted', 'purok' => 'Purok 1', 'calendar_year' => 2026, 'water_sanitation' => 'Improved', 'barangay_id' => $b1->id, 'cluster_id' => $b1->cluster_id, 'created_by' => $bhw->id]);
        $hh = Household::create(['family_id' => $fam->id, 'household_no' => 'HH-CT', 'household_name' => 'Counted HH']);
        $m1 = Member::create(['household_id' => $hh->id, 'first_name' => 'One', 'last_name' => 'C', 'birth_date' => now()->subYears(30)->toDateString(), 'sex' => 'Female', 'relationship' => 'Head', 'civil_status' => 'Single']);
        $m2 = Member::create(['household_id' => $hh->id, 'first_name' => 'Two', 'last_name' => 'C', 'birth_date' => now()->subYears(10)->toDateString(), 'sex' => 'Male', 'relationship' => 'Son', 'civil_status' => 'Single']);
        $m3 = Member::create(['household_id' => $hh->id, 'first_name' => 'Three', 'last_name' => 'C', 'birth_date' => now()->subYears(5)->toDateString(), 'sex' => 'Female', 'relationship' => 'Daughter', 'civil_status' => 'Single']);
        DewormingRecord::create(['member_id' => $m2->id, 'date_given' => now()->toDateString(), 'deworming_type' => 'Albendazole', 'quantity' => '1', 'calendar_year' => 2026, 'barangay_id' => $b1->id]);
        $doseId = (int) DewormingRecord::where('member_id', $m2->id)->value('id');

        $receive = function (array $items) use ($bhw, $head, $rhm, $phn, $b1) {
            $s = $this->actingAs($bhw, 'sanctum')->postJson('/api/submissions', [
                'barangay_id' => $b1->id, 'calendar_year' => 2026, 'items' => $items,
            ])->assertCreated()->json('data');
            foreach ([[$bhw, 'submit'], [$head, 'forward'], [$rhm, 'forward'], [$phn, 'receive']] as [$actor, $action]) {
                $this->actingAs($actor, 'sanctum')->postJson("/api/submissions/{$s['id']}/transition", ['action' => $action])->assertOk();
            }
        };
        // A service record may only be submitted once its household is official.
        $receive([
            ['record_type' => 'household', 'record_id' => $hh->id],
            ['record_type' => 'member', 'record_id' => $m1->id],
        ]);
        $receive([['record_type' => 'deworming', 'record_id' => $doseId]]);

        $rows = collect($this->actingAs($phn, 'sanctum')->getJson('/api/records')->assertOk()->json('data'));
        // The household row and the rows hanging off it all report 3, so a
        // reviewer sees household size without opening each record.
        $byType = fn(string $t) => $rows->firstWhere('record_type', $t);
        $this->assertSame($hh->id, $byType('household')['record_id']);
        $this->assertSame(3, $byType('household')['member_count']);
        $this->assertSame($doseId, $byType('deworming')['record_id']);
        $this->assertSame(3, $byType('deworming')['member_count']);
    }
}
