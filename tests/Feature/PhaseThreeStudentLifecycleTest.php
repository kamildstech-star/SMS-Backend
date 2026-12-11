<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseThreeStudentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private School $school;

    private User $admin;

    private array $config;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->school = AccessCatalog::initialize();
        $admin = $this->account('admin');
        $admin->roles()->attach($this->school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail());
        $this->admin = $admin->refresh();
        $this->config = $this->structure($this->school, 2026);
    }

    public function test_complete_admission_and_guardian_workflow_is_atomic_and_replay_safe(): void
    {
        $this->signIn($this->admin);
        $enquiry = $this->postJson(self::API.'/admissions/enquiries', [
            'student_name' => 'Synthetic Applicant', 'contact_name' => 'Synthetic Guardian', 'contact_phone' => '03001230001', 'notes' => 'Fixture contact details only',
        ])->assertCreated()->assertJsonPath('data.reference', 'ENQ-000001')->json('data.id');
        $this->patchJson(self::API."/admissions/enquiries/{$enquiry}", ['notes' => 'Fixture changed'])->assertOk();
        $guardian = $this->createGuardian('Synthetic Parent');
        $application = $this->createAdmissionFixture('Synthetic Applicant', [
            'enquiry_id' => $enquiry, 'guardians' => [['guardian_id' => $guardian, 'relationship' => 'Parent']],
        ]);
        $path = self::API."/admissions/{$application}";
        $this->getJson(self::API.'/admissions/summary')->assertOk()->assertJsonPath('data.open_enquiries', 1)->assertJsonPath('data.draft', 1);
        $this->postJson($path.'/approve')->assertConflict();
        $this->patchJson($path, ['contact_name' => 'Synthetic Contact', 'expected_version' => 1])
            ->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.guardians.0.guardian_id', $guardian);
        $this->postJson($path.'/submit', ['expected_version' => 1])->assertConflict();
        $this->postJson($path.'/submit', ['expected_version' => 2])->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->patchJson($path, ['section_id' => $this->config['sectionB']])->assertConflict();
        $this->postJson($path.'/review', ['expected_version' => 3])->assertOk()->assertJsonPath('data.status', 'in_review');
        $student = $this->postJson($path.'/approve', ['expected_version' => 4])
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.version', 5)->json('data.student_id');
        $this->postJson($path.'/approve', ['expected_version' => 4])->assertOk()->assertJsonPath('data.student_id', $student);
        $this->postJson($path.'/reject', ['reason' => 'Fixture'])->assertConflict();

        $this->getJson(self::API."/students/{$student}")->assertOk()
            ->assertJsonPath('data.admission_no', 'ADM-000001')->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.enrollments.0.placements.0.section_name', 'Section A')
            ->assertJsonPath('data.guardians.0.verification_status', 'unverified')
            ->assertJsonPath('data.guardians.0.guardian_id', $guardian)
            ->assertJsonMissingPath('data.identity_fingerprint');
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_placements', 1);
        $this->assertDatabaseCount('student_guardians', 1);
        $this->assertDatabaseCount('guardian_verifications', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admissions.approved', 'subject_id' => $application]);
    }

    public function test_full_section_rolls_back_conversion_number_and_guardian_writes(): void
    {
        $this->signIn($this->admin);
        DB::table('sections')->where('id', $this->config['sectionA'])->update(['capacity' => 1]);
        $first = $this->createStudent('First fixture student');
        $this->postJson(self::API."/students/{$first}/enrollments", $this->target())->assertCreated();
        $guardian = $this->createGuardian('Available guardian');
        $application = $this->createAdmissionFixture('Second fixture student', [
            'guardians' => [['guardian_id' => $guardian, 'relationship' => 'Guardian']],
        ]);
        $this->review($application);
        $this->postJson(self::API."/admissions/{$application}/approve")->assertUnprocessable()->assertJsonValidationErrors('section_id');
        $this->assertDatabaseCount('students', 1);
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('student_guardians', 0);
        $this->assertDatabaseHas('school_sequences', ['sequence_type' => 'student_admission', 'last_value' => 1]);
        $this->getJson(self::API."/admissions/{$application}")->assertOk()->assertJsonPath('data.status', 'in_review')
            ->assertJsonPath('data.student_id', null);
        DB::table('sections')->where('id', $this->config['sectionA'])->update(['capacity' => 2]);
        $second = $this->postJson(self::API."/admissions/{$application}/approve")->assertOk()->json('data.student_id');
        $this->getJson(self::API."/students/{$second}")->assertOk()->assertJsonPath('data.admission_no', 'ADM-000002');
    }

    public function test_rejection_and_duplicate_identity_never_create_a_second_student(): void
    {
        $this->signIn($this->admin);
        $application = $this->createAdmissionFixture('Existing Fixture');
        $this->review($application);
        // A registrar creates a direct student record after the application entered review.
        $student = $this->createStudent('Existing Fixture');
        $this->postJson(self::API.'/students', ['name' => 'existing   fixture', 'date_of_birth' => '2012-09-15'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $path = self::API."/admissions/{$application}";
        $this->postJson($path.'/approve')->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($path.'/reject')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($path.'/reject', ['reason' => 'Existing record reviewed'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.decision_reason', 'Existing record reviewed');
        $this->postJson($path.'/reject', ['reason' => 'Different reason'])->assertConflict();
        $this->assertDatabaseCount('students', 1);
        $this->getJson(self::API."/students/{$student}")->assertOk()->assertJsonPath('data.status', 'inactive');
    }

    public function test_transfer_keeps_the_annual_anchor_and_intervals_then_withdrawal_keeps_history(): void
    {
        $this->signIn($this->admin);
        $this->travelTo(now()->setDate(2026, 12, 11));
        $student = $this->createStudent('Synthetic transfer student');
        $path = self::API."/students/{$student}";
        $annual = $this->postJson($path.'/enrollments', $this->target())->assertCreated()->json('data.enrollments.0');
        $this->postJson($path.'/enrollments', $this->target())->assertCreated()->assertJsonPath('data.enrollments.0.id', $annual['id']);
        $this->postJson($path.'/enrollments', array_replace($this->target(), ['section_id' => $this->config['sectionB']]))->assertConflict();
        $from = $annual['placements'][0]['id'];
        $transfer = [
            'enrollment_id' => $annual['id'], 'from_placement_id' => $from, 'year_class_id' => $this->config['yearClass'],
            'section_id' => $this->config['sectionB'], 'starts_on' => '2026-10-01', 'reason' => 'Fixture transfer; redact from audit.',
        ];
        $next = $this->postJson($path.'/transfers', $transfer)->assertOk()
            ->assertJsonPath('data.enrollments.0.id', $annual['id'])
            ->assertJsonPath('data.enrollments.0.placements.0.id', $from)
            ->assertJsonPath('data.enrollments.0.placements.0.section_id', $this->config['sectionA'])
            ->assertJsonPath('data.enrollments.0.placements.0.ends_on', '2026-10-01')
            ->assertJsonPath('data.enrollments.0.placements.1.section_id', $this->config['sectionB'])
            ->assertJsonPath('data.enrollments.0.transfers.0.from_section_name', 'Section A')
            ->json('data.enrollments.0.placements.1.id');
        $this->postJson($path.'/transfers', $transfer)->assertOk();
        $this->postJson($path.'/transfers', array_replace($transfer, ['starts_on' => '2026-10-02']))->assertConflict();
        DB::table('sections')->where('id', $this->config['sectionA'])->update(['name' => 'Edited class catalog title']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.enrollments.0.placements.0.section_name', 'Section A')
            ->assertJsonPath('data.enrollments.0.transfers.0.from_section_name', 'Section A');
        $exit = ['enrollment_id' => $annual['id'], 'from_placement_id' => $next, 'starts_on' => '2026-11-20', 'reason' => 'Fixture exit; redact from audit.'];
        $this->postJson($path.'/withdraw', $exit)->assertOk()->assertJsonPath('data.status', 'withdrawn')
            ->assertJsonPath('data.enrollments.0.status', 'withdrawn')
            ->assertJsonPath('data.enrollments.0.placements.1.ends_on', '2026-11-20')
            ->assertJsonPath('data.status_history.0.to_status', 'withdrawn');
        $this->postJson($path.'/withdraw', $exit)->assertOk();
        $this->assertDatabaseCount('enrollments', 1);
        $this->assertDatabaseCount('enrollment_placements', 2);
        $this->assertDatabaseCount('student_section_transfers', 1);
        $notes = DB::table('audit_logs')->whereIn('action', ['students.transferred', 'students.withdrawn'])->pluck('context')->implode(' ');
        $this->assertStringNotContainsString('redact from audit', $notes);
    }

    public function test_closed_year_remains_readable_and_graduation_cannot_be_overwritten(): void
    {
        $this->signIn($this->admin);
        $student = $this->createStudent('Synthetic graduating record');
        $path = self::API."/students/{$student}";
        $annual = $this->postJson($path.'/enrollments', $this->target())->assertCreated()->json('data.enrollments.0');
        $exit = ['enrollment_id' => $annual['id'], 'from_placement_id' => $annual['placements'][0]['id'], 'starts_on' => '2026-11-20', 'reason' => 'Fixture graduation'];
        $this->postJson($path.'/graduate', $exit)->assertOk()->assertJsonPath('data.status', 'graduated');
        $next = $this->structure($this->school, 2027);
        $this->postJson($path.'/enrollments', $this->target($next))->assertConflict();
        DB::table('academic_years')->where('id', $this->config['year'])->update(['status' => 'closed']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.enrollments.0.year_status', 'closed')
            ->assertJsonPath('data.enrollments.0.placements.0.section_name', 'Section A');
        $this->postJson($path.'/withdraw', $exit)->assertConflict();
        $this->postJson(self::API.'/admissions', $this->target() + ['name' => 'Closed year applicant', 'date_of_birth' => '2012-09-15'])
            ->assertConflict();
    }

    public function test_a_guardian_can_link_multiple_children_and_verification_is_child_specific(): void
    {
        $this->signIn($this->admin);
        $first = $this->createStudent('Synthetic first child');
        $second = $this->createStudent('Synthetic second child');
        $parent = $this->createGuardian('Synthetic linked parent');
        $other = $this->createGuardian('Synthetic linked guardian');
        $url = self::API."/students/{$first}/guardians";
        $link = $this->postJson($url, ['guardian_id' => $parent, 'relationship' => 'Parent'])
            ->assertCreated()->assertJsonPath('data.verification_status', 'unverified')->json('data.id');
        $this->postJson($url, ['guardian_id' => $parent, 'relationship' => 'Parent'])->assertConflict();
        $this->postJson($url, ['guardian_id' => $other, 'relationship' => 'Guardian'])->assertCreated();
        $this->postJson(self::API."/students/{$second}/guardians", ['guardian_id' => $parent, 'relationship' => 'Parent'])->assertCreated();
        $this->getJson(self::API."/guardians/{$parent}")->assertOk()->assertJsonCount(2, 'data.students');
        $verdict = ['reason' => 'Fixture recorded in-person check', 'method' => 'in_person'];
        $this->postJson($url."/{$link}/verify", $verdict)->assertOk()->assertJsonPath('data.verification_status', 'verified');
        $this->postJson($url."/{$link}/verify", $verdict)->assertOk();
        $this->patchJson($url."/{$link}", ['can_pick_up' => true])->assertOk()->assertJsonPath('data.can_pick_up', true);
        $this->patchJson($url."/{$link}", ['relationship' => 'Changed after verification'])->assertConflict();
        $this->getJson(self::API."/students/{$second}")->assertOk()->assertJsonPath('data.guardians.0.verification_status', 'unverified');
        $this->postJson($url."/{$link}/revoke", ['reason' => 'Fixture verified relationship revoked'])->assertOk()
            ->assertJsonPath('data.verification_status', 'revoked')->assertJsonPath('data.can_pick_up', false);
        $this->assertDatabaseCount('guardian_verifications', 2);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_unauthorized_and_cross_school_requests_hide_student_records(): void
    {
        $this->getJson(self::API.'/students')->assertUnauthorized();
        $this->signIn($this->admin);
        $student = $this->createStudent('Synthetic scoped student');
        $guardian = $this->createGuardian('Synthetic restricted guardian');
        $this->postJson(self::API."/students/{$student}/guardians", ['guardian_id' => $guardian, 'relationship' => 'Guardian'])->assertCreated();
        $admission = $this->createAdmissionFixture('Restricted intake access');
        $this->postJson('/logout')->assertNoContent();
        $viewer = $this->account('viewer');
        $this->grant($this->school, $viewer, ['students.view']);
        $this->signIn($viewer);
        $this->getJson(self::API."/students/{$student}")->assertOk()->assertJsonPath('data.guardians', []);
        $this->getJson(self::API."/students/{$student}/guardians")->assertForbidden();
        $this->postJson(self::API.'/students', ['name' => 'Denied edit'])->assertForbidden();
        $this->getJson(self::API."/admissions/{$admission}")->assertForbidden();
        $this->postJson('/logout')->assertNoContent();

        $foreign = School::query()->create(['code' => 'synthetic-other', 'name' => 'Synthetic different school']);
        $reader = $this->account('foreign-operator', $foreign);
        $this->grant($foreign, $reader, ['students.view', 'admissions.view', 'guardians.view', 'guardians.links.manage']);
        $this->signIn($reader);
        $this->getJson(self::API.'/students')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::API."/students/{$student}")->assertNotFound();
        $this->getJson(self::API."/admissions/{$admission}")->assertNotFound();
        $this->getJson(self::API."/guardians/{$guardian}")->assertNotFound();
        $this->getJson(self::API.'/students/options')->assertOk()->assertJsonPath('data.sections', []);
        $this->postJson(self::API."/students/{$student}/guardians", ['guardian_id' => $guardian, 'relationship' => 'Guardian'])->assertNotFound();
    }

    public function test_database_rejects_same_school_enrollment_with_wrong_section_scope(): void
    {
        $this->signIn($this->admin);
        $student = $this->createStudent('Synthetic tuple check student');
        $data = $this->postJson(self::API."/students/{$student}/enrollments", $this->target())->assertCreated()->json('data.enrollments.0');
        $next = $this->structure($this->school, 2027);
        $this->expectException(QueryException::class);
        DB::table('enrollment_placements')->insert([
            'school_id' => $this->school->id, 'student_id' => $student, 'enrollment_id' => $data['id'],
            'year_id' => $this->config['year'], 'year_class_id' => $this->config['yearClass'],
            'section_id' => $next['sectionA'], 'starts_on' => '2026-10-10', 'ends_on' => '2026-10-15',
            'cause' => 'synthetic', 'created_by' => $this->admin->id,
        ]);
    }

    private function structure(School $school, int $year): array
    {
        $scope = $school->id;
        $annual = DB::table('academic_years')->insertGetId([
            'school_id' => $scope, 'code' => 'Y-'.$year, 'name' => 'Synthetic year '.$year, 'starts_on' => "$year-08-01",
            'ends_on' => ($year + 1).'-08-01', 'status' => 'open',
        ]);
        $class = DB::table('classes')->insertGetId(['school_id' => $scope, 'code' => "CLS-$year", 'name' => 'Fixture class']);
        $offering = DB::table('year_classes')->insertGetId(['school_id' => $scope, 'year_id' => $annual, 'class_id' => $class]);
        $section = fn (string $code) => DB::table('sections')->insertGetId([
            'school_id' => $scope, 'year_id' => $annual, 'year_class_id' => $offering, 'code' => $code, 'name' => 'Section '.$code,
        ]);

        return ['year' => $annual, 'yearClass' => $offering, 'sectionA' => $section('A'), 'sectionB' => $section('B'), 'start' => "$year-08-05"];
    }

    private function target(?array $configuration = null): array
    {
        $c = $configuration ?? $this->config;

        return ['year_id' => $c['year'], 'year_class_id' => $c['yearClass'], 'section_id' => $c['sectionA'], 'starts_on' => $c['start']];
    }

    private function createStudent(string $name): int
    {
        return $this->postJson(self::API.'/students', ['name' => $name, 'date_of_birth' => '2012-09-15'])
            ->assertCreated()->json('data.id');
    }

    private function createGuardian(string $name): int
    {
        return $this->postJson(self::API.'/guardians', ['name' => $name, 'phone' => '03001230009'])->assertCreated()->json('data.id');
    }

    private function createAdmissionFixture(string $name, array $extras = []): int
    {
        return $this->postJson(self::API.'/admissions', $this->target() + $extras + ['name' => $name, 'date_of_birth' => '2012-09-15'])
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');
    }

    private function review(int $application): void
    {
        $this->postJson(self::API."/admissions/{$application}/submit")->assertOk();
        $this->postJson(self::API."/admissions/{$application}/review")->assertOk();
    }

    private function account(string $slug, ?School $school = null): User
    {
        return ($school ?? $this->school)->users()->create([
            'name' => 'Synthetic '.$slug, 'email' => $slug.'@phase-three.example.test', 'password' => 'Synthetic fixture password 2026!', 'is_active' => true,
        ])->refresh();
    }

    private function grant(School $school, User $user, array $capabilities): void
    {
        $role = $school->roles()->create(['name' => 'Scoped fixture', 'slug' => 'scoped-fixture']);
        $role->permissions()->attach(Permission::query()->whereIn('name', $capabilities)->pluck('id'));
        $user->roles()->attach($role);
    }

    private function signIn(User $user): void
    {
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
