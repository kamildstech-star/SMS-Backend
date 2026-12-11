<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseFiveAttendanceWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    private const ATT = '/api/v1/attendance';

    private School $school;

    private User $teacher;

    private User $reviewer;

    private int $assignment;

    private int $year;

    private int $class;

    private int $section;

    private int $otherSection;

    private int $student;

    private int $enrollment;

    private int $placement;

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
        $both = ['attendance.correct', 'attendance.correct.review', 'attendance.leave.request', 'attendance.leave.review'];
        $this->teacher = $this->account('workflows-teacher', ['attendance.view', ...$both]);
        $this->reviewer = $this->account('workflows-reviewer', ['attendance.view', 'attendance.all', ...$both]);
        $scope = ['school_id' => $this->school->id];
        $this->year = DB::table('academic_years')->insertGetId($scope + [
            'code' => 'ATT-YEAR', 'name' => 'Synthetic Year', 'starts_on' => '2026-08-01', 'ends_on' => '2027-08-01', 'status' => 'open',
        ]);
        $catalog = DB::table('classes')->insertGetId($scope + ['code' => 'ATT-CLASS', 'name' => 'Synthetic Class']);
        $year = $scope + ['year_id' => $this->year];
        $this->class = DB::table('year_classes')->insertGetId($year + ['class_id' => $catalog]);
        $offering = $year + ['year_class_id' => $this->class];
        $this->section = DB::table('sections')->insertGetId($offering + ['code' => 'A', 'name' => 'Synthetic A']);
        $this->otherSection = DB::table('sections')->insertGetId($offering + ['code' => 'B', 'name' => 'Synthetic B']);
        $this->assignment = $this->assign($this->teacher, $this->section);
        $this->student = DB::table('students')->insertGetId($scope + [
            'name' => 'Synthetic Pupil', 'admission_no' => 'ATT-0001', 'date_of_birth' => '2013-01-02',
            'identity_fingerprint' => hash('sha256', 'synthetic phase five pupil'), 'status' => 'active',
        ]);
        $this->enrollment = DB::table('enrollments')->insertGetId($year + ['student_id' => $this->student, 'starts_on' => '2026-08-15']);
        $this->placement = DB::table('enrollment_placements')->insertGetId($offering + [
            'student_id' => $this->student, 'enrollment_id' => $this->enrollment,
            'section_id' => $this->section, 'starts_on' => '2026-08-15', 'cause' => 'initial', 'created_by' => $this->reviewer->id,
        ]);
    }

    public function test_leave_has_independent_review_private_reasons_and_no_attendance_side_effect(): void
    {
        $leave = self::ATT.'/leave-requests';
        $record = $this->record('locked');
        $payload = $this->leavePayload();
        $this->getJson($leave)->assertUnauthorized();
        $this->signIn($this->teacher);
        $requestId = $this->postJson($leave, $payload)->assertCreated()
            ->assertJsonPath('data.status', 'requested')->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.student_name', 'Synthetic Pupil')
            ->assertJsonPath('data.section_name', 'Synthetic A')
            ->json('data.id');
        $this->postJson($leave, array_replace($payload, ['starts_on' => $payload['ends_on']]))->assertConflict();
        $approve = $leave.'/'.$requestId.'/approve';
        $this->postJson($approve, ['expected_version' => 1])->assertForbidden();

        $viewer = $this->account('workflows-viewer', ['attendance.view']);
        $this->assign($viewer, $this->section);
        $this->signIn($viewer);
        $this->getJson($leave.'?student_id='.$this->student)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.reason', null)->assertJsonPath('data.0.decision_reason', null)
            ->assertJsonPath('data.0.student_id', $this->student);
        $this->postJson($leave, $payload)->assertForbidden();
        $this->postJson($approve, ['expected_version' => 1])->assertForbidden();
        $unassigned = $this->account('workflows-other-section', ['attendance.view', 'attendance.leave.review']);
        $this->assign($unassigned, $this->otherSection);
        $this->signIn($unassigned);
        $this->getJson($leave)->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson($approve, ['expected_version' => 1])->assertForbidden();

        $this->signIn($this->reviewer);
        $this->postJson($approve, ['expected_version' => 2])->assertConflict();
        $decision = ['expected_version' => 1, 'reason' => 'Synthetic review note'];
        $this->postJson($approve, $decision)->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.version', 2)->assertJsonPath('data.reviewed_by', $this->reviewer->id);
        $this->postJson($approve, $decision)->assertOk()->assertJsonPath('data.replayed', true);
        $this->postJson($approve, ['expected_version' => 1, 'reason' => 'Different decision note'])->assertConflict();
        $this->postJson($leave, $payload)->assertConflict();
        $this->assertDatabaseHas('student_attendance_records', ['id' => $record, 'status' => 'present', 'version' => 4, 'original_status' => 'present']);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'attendance.leave.approved')->count());
        $this->assertStringNotContainsString('Synthetic review note', DB::table('audit_logs')->where('action', 'attendance.leave.approved')->value('context'));
    }

    public function test_leave_requires_one_assignment_and_placement_and_revalidates_on_approval(): void
    {
        $leave = self::ATT.'/leave-requests';
        DB::table('teacher_assignments')->where('id', $this->assignment)->update(['ends_on' => '2026-11-06']);
        $this->assign($this->teacher, $this->section, '2026-11-06');
        $this->signIn($this->teacher);
        $this->postJson($leave, $this->leavePayload(['ends_on' => '2026-11-06']))->assertForbidden();
        $this->postJson($leave, $this->leavePayload(['ends_on' => '2026-08-25', 'starts_on' => '2026-08-14']))->assertNotFound();
        $this->postJson($leave, $this->leavePayload(['ends_on' => '2026-10-15']))->assertUnprocessable()->assertJsonValidationErrors('ends_on');

        $this->signIn($this->reviewer);
        $this->postJson($leave, $this->leavePayload(['ends_on' => '2027-08-01']))->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $requestId = $this->postJson($leave, $this->leavePayload(['starts_on' => '2026-11-04']))->assertCreated()->json('data.id');
        DB::table('enrollment_placements')->where('id', $this->placement)->update(['ends_on' => '2026-11-05']);
        $this->postJson($leave, $this->leavePayload(['starts_on' => '2026-10-15', 'ends_on' => '2026-11-06']))
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->signIn($this->teacher);
        $this->postJson($leave.'/'.$requestId.'/approve', ['expected_version' => 1])->assertConflict();
        $this->postJson($leave.'/'.$requestId.'/reject', ['expected_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($leave.'/'.$requestId.'/reject', ['expected_version' => 1, 'reason' => 'Synthetic placement changed'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->postJson($leave, $this->leavePayload(['starts_on' => '2026-11-04', 'ends_on' => '2026-11-04']))
            ->assertCreated()->assertJsonPath('data.status', 'requested');
    }

    public function test_approved_leave_is_only_a_suggestion_for_the_valid_transferred_roster(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00:00', 'UTC'));
        $leave = self::ATT.'/leave-requests';
        $this->signIn($this->teacher);
        $requestId = $this->postJson($leave, $this->leavePayload(['ends_on' => '2026-11-06']))->assertCreated()->json('data.id');
        $operator = $this->account('workflows-register-op', ['attendance.view', 'attendance.all', 'attendance.leave.review', 'attendance.mark', 'attendance.submit']);
        $this->signIn($operator);
        $this->postJson($leave.'/'.$requestId.'/approve', ['expected_version' => 1])->assertOk();
        $this->assertDatabaseCount('student_attendance_records', 0);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);

        DB::table('enrollment_placements')->where('id', $this->placement)->update(['ends_on' => '2026-11-06']);
        $replacement = DB::table('enrollment_placements')->insertGetId([
            'school_id' => $this->school->id, 'student_id' => $this->student, 'enrollment_id' => $this->enrollment,
            'year_id' => $this->year, 'year_class_id' => $this->class, 'section_id' => $this->otherSection,
            'starts_on' => '2026-11-06', 'cause' => 'transfer', 'created_by' => $operator->id,
        ]);
        $this->getJson($leave.'?status=approved')->assertOk()->assertJsonPath('data.0.placement_id', $this->placement);
        $old = ['year_id' => $this->year, 'section_id' => $this->section, 'date' => '2026-11-06'];
        $this->getJson(self::ATT.'/register?'.http_build_query($old))->assertOk()->assertJsonCount(0, 'data.roster');
        $new = array_replace($old, ['section_id' => $this->otherSection]);

        $draft = $this->postJson(self::ATT.'/sessions', $new)->assertSuccessful()
            ->assertJsonPath('data.roster.0.approved_leave', true)->assertJsonPath('data.roster.0.status', null)
            ->assertJsonPath('data.roster.0.placement_id', $replacement)->json('data');
        $session = self::ATT.'/sessions/'.$draft['session']['id'];
        $marked = $this->patchJson($session, [
            'expected_version' => $draft['session']['version'],
            'records' => [['id' => $draft['roster'][0]['id'], 'status' => 'leave']],
        ])->assertOk()->json('data');
        $this->postJson($session.'/submit', ['expected_version' => $marked['session']['version']])
            ->assertOk()->assertJsonPath('data.roster.0.status', 'leave')->assertJsonPath('data.roster.0.approved_leave', true);
        $this->assertDatabaseHas('student_attendance_records', [
            'id' => $draft['roster'][0]['id'], 'original_status' => 'leave', 'status' => 'leave', 'approved_leave_at_submit' => true,
        ]);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
    }

    public function test_corrections_preserve_original_marks_and_emit_only_once_per_review(): void
    {
        $record = $this->record('locked');
        $amend = self::ATT.'/records/'.$record.'/amend';
        $requests = self::ATT.'/amendments';
        $input = ['expected_record_version' => 4, 'new_status' => 'absent', 'reason' => 'Synthetic correction evidence'];
        $this->signIn($this->teacher);
        $this->postJson($amend, array_replace($input, ['expected_record_version' => 3]))->assertConflict();
        $this->postJson($amend, array_replace($input, ['new_status' => 'present']))->assertUnprocessable()->assertJsonValidationErrors('new_status');
        $this->postJson($amend, array_replace($input, ['reason' => '']))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $requestId = $this->postJson($amend, $input)->assertCreated()->assertJsonPath('data.expected_record_version', 4)
            ->assertJsonPath('data.old_status', 'present')->assertJsonPath('data.attendance_date', '2026-11-05')->json('data.id');
        $this->postJson($amend, $input)->assertConflict();
        $this->assertDatabaseHas('student_attendance_records', ['id' => $record, 'status' => 'present', 'version' => 4]);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
        $approve = $requests.'/'.$requestId.'/approve';
        $this->postJson($approve, ['expected_version' => 1])->assertForbidden();

        $outsider = School::query()->create(['code' => 'synthetic-other-attendance', 'name' => 'Synthetic other school']);
        $foreignReviewer = $this->account('workflows-foreign', ['attendance.view', 'attendance.all', 'attendance.correct.review'], $outsider);
        $this->signIn($foreignReviewer);
        $this->getJson($requests)->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson($approve, ['expected_version' => 1])->assertNotFound();

        DB::table('academic_years')->where('id', $this->year)->update(['status' => 'closed']);
        $this->signIn($this->reviewer);
        $this->postJson($approve, ['expected_version' => 2])->assertConflict();
        $this->postJson($approve, ['expected_version' => 1])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson($approve, ['expected_version' => 1])->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertDatabaseHas('student_attendance_records', [
            'id' => $record, 'status' => 'absent', 'version' => 5, 'original_status' => 'present',
            'note' => 'Synthetic original note', 'marked_by' => $this->teacher->id,
        ]);
        $this->assertDatabaseHas('student_attendance_notification_events', ['record_id' => $record, 'record_version' => 5, 'event_type' => 'absence.recorded', 'state' => 'pending']);

        $this->signIn($this->teacher);
        $away = $this->postJson($amend, array_replace($input, ['expected_record_version' => 5, 'new_status' => 'late']))
            ->assertCreated()->assertJsonPath('data.old_status', 'absent')->json('data.id');
        $this->signIn($this->reviewer);
        $this->postJson($requests.'/'.$away.'/approve', ['expected_version' => 1])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->getJson($requests.'?status=approved&year_id='.$this->year.'&section_id='.$this->section)
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.new_status', 'late');
        $this->assertDatabaseHas('student_attendance_records', ['id' => $record, 'status' => 'late', 'version' => 6, 'original_status' => 'present']);
        $this->assertDatabaseHas('student_attendance_notification_events', ['record_id' => $record, 'record_version' => 6, 'event_type' => 'absence.corrected', 'state' => 'pending']);
        $this->assertDatabaseCount('student_attendance_notification_events', 2);
        $audit = DB::table('audit_logs')->where('action', 'attendance.amendment.approved');
        $this->assertSame(2, $audit->count());
        $this->assertStringNotContainsString('Synthetic correction evidence', $audit->pluck('context')->implode(' '));
    }

    public function test_drafts_and_stale_amendments_cannot_mutate_or_emit_events(): void
    {
        $record = $this->record('draft');
        $create = self::ATT.'/records/'.$record.'/amend';
        $input = ['expected_record_version' => 4, 'new_status' => 'absent', 'reason' => 'Synthetic evidence'];
        $this->signIn($this->teacher);
        $this->postJson($create, $input)->assertConflict();
        $this->assertDatabaseCount('student_attendance_amendments', 0);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);

        DB::table('attendance_sessions')->where('id', DB::table('student_attendance_records')->where('id', $record)->value('session_id'))->update(['status' => 'submitted']);
        $requestId = $this->postJson($create, $input)->assertCreated()->json('data.id');
        DB::table('student_attendance_records')->where('id', $record)->update(['version' => 5]);
        $this->signIn($this->reviewer);
        $path = self::ATT.'/amendments/'.$requestId;
        $this->postJson($path.'/approve', ['expected_version' => 1])->assertConflict();
        $this->assertDatabaseHas('student_attendance_amendments', ['id' => $requestId, 'status' => 'requested']);
        $this->postJson($path.'/reject', ['expected_version' => 1, 'reason' => 'Synthetic stale record'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertDatabaseHas('student_attendance_records', ['id' => $record, 'status' => 'present', 'version' => 5]);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
        $this->postJson($create, array_replace($input, ['expected_record_version' => 5]))->assertCreated();
    }

    public function test_database_prevents_wrong_placement_scope_and_a_second_pending_amendment(): void
    {
        $record = $this->record('submitted');
        $this->signIn($this->reviewer);
        $this->postJson(self::ATT.'/records/'.$record.'/amend', [
            'expected_record_version' => 4, 'new_status' => 'late', 'reason' => 'Synthetic request',
        ])->assertCreated();
        $this->assertDatabaseRejects('student_attendance_amendments', [
            'school_id' => $this->school->id, 'record_id' => $record, 'expected_record_version' => 4,
            'old_status' => 'present', 'new_status' => 'absent', 'reason' => 'Synthetic duplicate', 'requested_by' => $this->teacher->id,
        ]);
        $this->assertDatabaseRejects('student_leave_requests', [
            'school_id' => $this->school->id, 'year_id' => $this->year, 'year_class_id' => $this->class,
            'section_id' => $this->otherSection, 'student_id' => $this->student, 'enrollment_id' => $this->enrollment,
            'placement_id' => $this->placement, 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-05',
            'reason' => 'Synthetic wrong section', 'requested_by' => $this->teacher->id,
        ]);
        $this->assertDatabaseCount('student_attendance_amendments', 1);
        $this->assertDatabaseCount('student_leave_requests', 0);
    }

    private function record(string $state): int
    {
        $context = [
            'school_id' => $this->school->id, 'year_id' => $this->year, 'year_class_id' => $this->class,
            'section_id' => $this->section, 'attendance_date' => '2026-11-05',
        ];
        $id = DB::table('attendance_sessions')->insertGetId($context + [
            'year_name' => 'Synthetic Year', 'class_name' => 'Synthetic Class', 'section_name' => 'Synthetic A',
            'status' => $state, 'created_by' => $this->teacher->id,
        ]);

        return DB::table('student_attendance_records')->insertGetId($context + [
            'session_id' => $id, 'enrollment_id' => $this->enrollment, 'placement_id' => $this->placement, 'student_id' => $this->student,
            'student_name' => 'Synthetic Pupil', 'admission_no' => 'ATT-0001', 'status' => 'present', 'version' => 4,
            'original_status' => 'present', 'note' => 'Synthetic original note', 'marked_by' => $this->teacher->id,
        ]);
    }

    private function leavePayload(array $override = []): array
    {
        return $override + ['enrollment_id' => $this->enrollment, 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-05', 'reason' => 'Synthetic private note'];
    }

    private function account(string $slug, array $grants, ?School $school = null): User
    {
        $school ??= $this->school;
        $user = $school->users()->create([
            'name' => 'Synthetic '.$slug, 'email' => $slug.'@attendance.example.test',
            'password' => 'Synthetic fixture password 2026!', 'is_active' => true,
        ]);
        $role = $school->roles()->create(['slug' => $slug, 'name' => 'Synthetic '.$slug]);
        $role->permissions()->attach(Permission::query()->whereIn('name', $grants)->pluck('id'));
        $user->roles()->attach($role);

        return $user->refresh();
    }

    private function assign(User $user, int $section, string $start = '2026-08-01'): int
    {
        $staff = DB::table('staff')->where('user_id', $user->id)->value('id') ?? DB::table('staff')->insertGetId([
            'school_id' => $this->school->id, 'employee_no' => 'ATT-'.$user->id, 'name' => 'Synthetic Staff '.$user->id, 'user_id' => $user->id,
        ]);

        return DB::table('teacher_assignments')->insertGetId([
            'school_id' => $this->school->id, 'year_id' => $this->year, 'year_class_id' => $this->class, 'section_id' => $section,
            'staff_id' => $staff, 'role' => 'homeroom', 'starts_on' => $start,
        ]);
    }

    private function signIn(User $user): void
    {
        if (auth('web')->check()) {
            $this->postJson('/logout')->assertNoContent();
        }
        $user->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }

    private function assertDatabaseRejects(string $table, array $fields): void
    {
        try {
            DB::table($table)->insert($fields);
            $this->fail('The database accepted an inconsistent attendance workflow row.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', $exception->getCode());
        }
    }
}
