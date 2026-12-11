<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseThreeStudentGuardianAuditTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(now()->setDate(2028, 1, 15));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->account('audit-admin');
        $this->admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
        $this->signIn($this->admin);
    }

    public function test_historical_exit_cannot_overwrite_a_later_graduation(): void
    {
        $student = $this->student('Fixture Student With Later Graduation');
        $path = "/api/v1/students/{$student}";
        $older = $this->postJson($path.'/enrollments', $this->target(2026))->assertCreated()->json('data.enrollments.0');
        $newer = $this->postJson($path.'/enrollments', $this->target(2027))->assertCreated()->json('data.enrollments.0');
        $this->postJson($path.'/graduate', [
            'enrollment_id' => $newer['id'], 'from_placement_id' => $newer['placements'][0]['id'],
            'starts_on' => '2027-12-01', 'reason' => 'Synthetic completion',
        ])->assertOk()->assertJsonPath('data.status', 'graduated');
        $this->postJson($path.'/withdraw', [
            'enrollment_id' => $older['id'], 'from_placement_id' => $older['placements'][0]['id'],
            'starts_on' => '2027-06-01', 'reason' => 'Synthetic historical request',
        ])->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'graduated')
            ->assertJsonPath('data.status_history.0.to_status', 'graduated')
            ->assertJsonPath('data.enrollments.1.placements.0.ends_on', null);
        $this->assertDatabaseCount('student_status_history', 4);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'students.withdrawn', 'subject_id' => $student]);
    }

    public function test_student_edit_year_filter_and_transfer_keep_the_original_year_name(): void
    {
        $early = $this->target(2026);
        $late = $this->target(2027);
        $student = $this->student('Fixture Original Name');
        $other = $this->student('Fixture Unrelated Name');
        $path = "/api/v1/students/{$student}";
        $match = $this->getJson($path)->assertOk()->json('data.admission_no');
        $this->patchJson($path, ['name' => 'Fixture Edited Name', 'email' => 'fixture-record@example.test'])
            ->assertOk()->assertJsonPath('data.admission_no', $match)->assertJsonPath('data.email', 'fixture-record@example.test');
        $annual = $this->postJson($path.'/enrollments', $early)->assertCreated()->json('data.enrollments.0');
        $this->postJson("/api/v1/students/{$other}/enrollments", $late)->assertCreated();
        $sectionB = DB::table('sections')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $early['year_id'], 'year_class_id' => $early['year_class_id'],
            'code' => 'B', 'name' => 'Fixture Section B',
        ]);
        DB::table('academic_years')->where('id', $early['year_id'])->update(['name' => 'Adjusted Year Title']);
        $this->postJson($path.'/transfers', [
            'enrollment_id' => $annual['id'], 'from_placement_id' => $annual['placements'][0]['id'],
            'year_class_id' => $early['year_class_id'], 'section_id' => $sectionB, 'starts_on' => '2026-09-04',
            'reason' => 'Synthetic section change',
        ])->assertOk()->assertJsonPath('data.enrollments.0.id', $annual['id'])
            ->assertJsonPath('data.enrollments.0.year_name', 'Synthetic Year 2026')
            ->assertJsonPath('data.enrollments.0.placements.0.year_name', 'Synthetic Year 2026')
            ->assertJsonPath('data.enrollments.0.placements.0.ends_on', '2026-09-04')
            ->assertJsonPath('data.enrollments.0.placements.1.starts_on', '2026-09-04')
            ->assertJsonPath('data.enrollments.0.placements.1.section_name', 'Fixture Section B');
        $this->getJson('/api/v1/students?year_id='.$early['year_id'].'&status=active&q=Edited')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $student);
        $this->getJson('/api/v1/students?year_id='.$late['year_id'].'&q='.rawurlencode($match))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_only_a_verifier_can_change_pickup_on_a_verified_child_link(): void
    {
        $first = $this->student('Fixture First Child');
        $second = $this->student('Fixture Second Child');
        $father = $this->guardian('Fixture Father');
        $mother = $this->guardian('Fixture Mother');
        $base = "/api/v1/students/{$first}/guardians";
        $sibling = "/api/v1/students/{$second}/guardians";
        $fatherData = ['guardian_id' => $father, 'relationship' => 'Father'];
        $this->postJson($base, $fatherData + ['user_id' => $this->admin->id])->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($base, $fatherData + ['can_pick_up' => true])->assertUnprocessable()->assertJsonValidationErrors('can_pick_up');
        $link = $base.'/'.$this->postJson($base, $fatherData + ['is_primary' => true])->assertCreated()->json('data.id');
        $otherLink = $base.'/'.$this->postJson($base, ['guardian_id' => $mother, 'relationship' => 'Mother'])->assertCreated()->json('data.id');
        $this->postJson($sibling, $fatherData)->assertCreated()->assertJsonPath('data.can_pick_up', false);
        $this->postJson($base, $fatherData)->assertConflict();
        $this->patchJson($link, ['can_pick_up' => true])->assertUnprocessable()->assertJsonValidationErrors('can_pick_up');

        // A legacy unchecked flag must never read as a grant or silently become one after verification.
        DB::table('student_guardians')->where('guardian_id', $father)->where('student_id', $first)->update(['can_pick_up' => true]);
        $this->getJson($base)->assertOk()->assertJsonPath('data.0.can_pick_up', false);
        $decision = ['method' => 'school_record', 'reason' => 'Synthetic authorized verification'];
        $this->postJson($link.'/verify', $decision)->assertOk()->assertJsonPath('data.verification_status', 'verified')
            ->assertJsonPath('data.can_pick_up', false);
        $this->postJson($otherLink.'/verify', $decision)->assertOk()->assertJsonPath('data.verification_status', 'verified');

        $this->postJson('/logout')->assertNoContent();
        $clerk = $this->account('audit-clerk');
        $role = $this->school->roles()->create(['slug' => 'audit-link-clerk', 'name' => 'Synthetic link clerk']);
        $role->permissions()->attach(Permission::query()->whereIn('name', ['students.view', 'guardians.view', 'guardians.links.manage'])->pluck('id'));
        $clerk->roles()->attach($role);
        $this->signIn($clerk);
        $this->patchJson($link, ['can_pick_up' => true])->assertForbidden();
        $this->patchJson($link, ['notes' => 'Synthetic relationship note'])->assertOk();
        $this->postJson($link.'/verify', $decision)->assertForbidden();
        $this->postJson('/logout')->assertNoContent();
        $this->signIn($this->admin);

        $this->patchJson($link, ['can_pick_up' => true])->assertOk()->assertJsonPath('data.can_pick_up', true);
        $this->patchJson($otherLink, ['can_pick_up' => true])->assertOk()->assertJsonPath('data.can_pick_up', true);
        $audit = DB::table('audit_logs')->where('action', 'guardians.link_updated')->latest('id')->first();
        $this->assertSame(['fields' => ['can_pick_up'], 'pickup_allowed' => true], json_decode($audit->context, true));
        $this->getJson($base)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.can_pick_up', true);
        $this->getJson($sibling)->assertOk()->assertJsonPath('data.0.verification_status', 'unverified')->assertJsonPath('data.0.can_pick_up', false);
        $this->getJson("/api/v1/guardians/{$father}")->assertOk()->assertJsonPath('data.email', 'fixture-guardian@example.test')->assertJsonCount(2, 'data.students');
        $this->postJson($link.'/revoke', ['reason' => 'Synthetic revoked grant'])->assertOk()
            ->assertJsonPath('data.can_pick_up', false)->assertJsonPath('data.verification_status', 'revoked');
        $this->postJson($link.'/verify', ['method' => 'in_person', 'reason' => 'Synthetic subsequent evidence'])
            ->assertOk()->assertJsonPath('data.verification_status', 'verified')->assertJsonPath('data.can_pick_up', false);
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('student_guardians', 3);
        $this->assertDatabaseCount('guardian_verifications', 4);
    }

    private function target(int $year): array
    {
        $annual = DB::table('academic_years')->insertGetId([
            'school_id' => $this->school->id, 'code' => "Y-$year", 'name' => "Synthetic Year $year",
            'starts_on' => "$year-08-01", 'ends_on' => ($year + 1).'-08-01', 'status' => 'open',
        ]);
        $class = DB::table('classes')->insertGetId(['school_id' => $this->school->id, 'code' => "C-$year", 'name' => 'Fixture Class']);
        $offering = DB::table('year_classes')->insertGetId(['school_id' => $this->school->id, 'year_id' => $annual, 'class_id' => $class]);
        $section = DB::table('sections')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $annual, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Fixture Section A',
        ]);

        return ['year_id' => $annual, 'year_class_id' => $offering, 'section_id' => $section, 'starts_on' => "$year-08-12"];
    }

    private function student(string $name): int
    {
        return $this->postJson('/api/v1/students', ['name' => $name, 'date_of_birth' => '2015-06-03'])->assertCreated()->json('data.id');
    }

    private function guardian(string $name): int
    {
        return $this->postJson('/api/v1/guardians', ['name' => $name, 'email' => 'fixture-guardian@example.test'])->assertCreated()->json('data.id');
    }

    private function account(string $slug): User
    {
        return $this->school->users()->create([
            'name' => 'Synthetic Audit Staff', 'email' => "$slug@example.test",
            'password' => 'Synthetic fixture password 2026!', 'is_active' => true,
        ])->refresh();
    }

    private function signIn(User $user): void
    {
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
