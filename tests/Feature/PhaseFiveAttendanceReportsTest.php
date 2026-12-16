<?php

namespace Tests\Feature;

use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseFiveAttendanceReportsTest extends TestCase
{
    use RefreshDatabase;

    private const REPORT = '/api/v1/reports/attendance';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        // January 1 in the school, while the host remains in December.
        $this->travelTo(CarbonImmutable::parse('2028-12-31T19:15:00Z'));
    }

    public function test_official_facts_drive_totals_and_paginated_snapshots_without_counting_drafts_or_missing_days(): void
    {
        [$school, $owner, $scope, $student, $secondScope, $secondStudent] = $this->fixture('reporting');
        $this->asActor($owner);
        $this->register($owner, $scope, $student, '2028-11-03', 'present', original: 'absent', oldName: true);
        $this->register($owner, $scope, $student, '2028-11-05', 'late');
        $this->register($owner, $scope, $student, '2028-11-06', 'absent', sessionStatus: 'locked');
        $this->register($owner, $scope, $student, '2028-11-08', 'leave');
        $this->register($owner, $scope, $student, '2028-11-12', 'absent', sessionStatus: 'draft');
        $this->register($owner, $scope, $student, '2028-11-14', null, sessionStatus: 'draft');
        $this->register($owner, $secondScope, $secondStudent, '2028-11-04', 'present');

        $first = $this->getJson(self::REPORT.'?month=2028-11&per_page=2')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.from', '2028-11-01')->assertJsonPath('data.to', '2028-11-30')
            ->assertJsonPath('data.totals', ['present' => 2, 'late' => 1, 'absent' => 1, 'leave' => 1,
                'total' => 5, 'eligible' => 4, 'attendance_rate' => 75])
            ->assertJsonCount(2, 'data.groups')->assertJsonPath('data.groups.0.section_id', $scope['section_id'])
            ->assertJsonPath('data.groups.0.section_name', 'Section A')
            ->assertJsonPath('data.groups.0.attendance_rate', 66.67)
            ->assertJsonPath('data.groups.0.total', 4)
            ->assertJsonPath('data.groups.1.section_id', $secondScope['section_id'])
            ->assertJsonPath('data.groups.1.attendance_rate', 100)
            ->assertJsonPath('data.row_meta', ['current_page' => 1, 'last_page' => 3, 'per_page' => 2, 'total' => 5])
            ->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0.date', '2028-11-08')
            ->assertJsonPath('data.rows.0.attendance_date', '2028-11-08')
            ->assertJsonPath('data.rows.0.status', 'leave')
            ->assertJsonPath('data.rows.1.status', 'absent')
            ->assertJsonMissingPath('data.rows.0.note')
            ->assertJsonMissingPath('data.rows.0.holiday_override_reason');
        $first->assertDontSee('Private fixture remark')->assertDontSee('Private override reason');

        $this->getJson(self::REPORT.'?month=2028-11&per_page=2&page=3')->assertOk()
            ->assertJsonPath('data.row_meta.total', 5)->assertJsonPath('data.totals.total', 5)
            ->assertJsonCount(1, 'data.rows')->assertJsonPath('data.rows.0.date', '2028-11-03')
            ->assertJsonPath('data.rows.0.original_status', 'absent')->assertJsonPath('data.rows.0.status', 'present')
            ->assertJsonPath('data.rows.0.student_name', 'Historical Student Name')
            ->assertJsonPath('data.rows.0.section_name', 'Historical Section Name')
            ->assertJsonPath('data.rows.0.class_name', 'Historical Class Name')
            ->assertJsonPath('data.rows.0.year_name', 'Historical Year Name');

        $this->getJson(self::REPORT.'?month=2028-11&year_id='.$scope['year_id'].'&section_id='.$secondScope['section_id'])->assertOk()
            ->assertJsonPath('data.totals.total', 1)->assertJsonPath('data.rows.0.student_id', $secondStudent['student_id']);
        $this->getJson(self::REPORT.'?from=2028-11-07&to=2028-11-07')->assertOk()
            ->assertJsonPath('data.totals.total', 0)->assertJsonPath('data.totals.attendance_rate', null)
            ->assertJsonCount(0, 'data.rows')->assertJsonCount(0, 'data.groups');

        DB::table('students')->where('school_id', $school->id)->where('id', $student['student_id'])
            ->update(['name' => 'New live name', 'status' => 'withdrawn']);
        DB::table('sections')->where('id', $scope['section_id'])->update(['name' => 'Current different label', 'is_active' => false]);
        DB::table('academic_years')->where('id', $scope['year_id'])->update(['status' => 'closed']);
        $summary = $this->getJson($this->studentPath($student).'?month=2028-11')->assertOk()
            ->assertJsonPath('data.student', ['id' => $student['student_id'], 'name' => 'Recorded Student 1', 'admission_no' => 'ADM-1'])
            ->assertJsonPath('data.totals.total', 4)->assertJsonPath('data.totals.eligible', 3)
            ->assertJsonPath('data.totals.attendance_rate', 66.67)->assertJsonMissingPath('data.student.contact_phone');
        $summary->assertDontSee('New live name')->assertDontSee('Current different label')->assertDontSee('03000000000');
    }

    public function test_complete_instructional_month_reconciles_student_section_and_school_totals(): void
    {
        [, $owner, $scope, $student, $secondScope, $secondStudent] = $this->fixture('complete-month');
        $this->asActor($owner);
        $day = CarbonImmutable::parse('2028-11-01', 'UTC');
        $holiday = '2028-11-10';
        $schedule = [];
        for (; $day->month === 11; $day = $day->addDay()) {
            // Explicit synthetic calendar: weekdays are instructional except November 10.
            if ($day->isWeekday() && $day->toDateString() !== $holiday) {
                $schedule[] = $day->toDateString();
            }
        }
        $this->assertCount(21, $schedule);
        $marks = [...array_fill(0, 12, 'present'), ...array_fill(0, 3, 'late'),
            ...array_fill(0, 4, 'absent'), ...array_fill(0, 2, 'leave')];
        foreach ($schedule as $index => $date) {
            $this->register($owner, $scope, $student, $date, $marks[$index], sessionStatus: 'locked');
            $this->register($owner, $secondScope, $secondStudent, $date, 'present');
        }
        $this->register($owner, $scope, $student, '2028-10-31', 'absent');
        $this->register($owner, $scope, $student, '2028-12-01', 'absent');

        $filters = '?month=2028-11&per_page=100';
        $expected = ['present' => 12, 'late' => 3, 'absent' => 4, 'leave' => 2,
            'total' => 21, 'eligible' => 19, 'attendance_rate' => 78.95];
        $report = $this->getJson($this->studentPath($student).$filters)->assertOk()
            ->assertJsonPath('data.from', '2028-11-01')->assertJsonPath('data.to', '2028-11-30')
            ->assertJsonPath('data.totals', $expected)->assertJsonCount(21, 'data.rows');
        $this->assertSame(array_reverse($schedule), array_column($report->json('data.rows'), 'date'));
        $this->getJson(self::REPORT.$filters.'&section_id='.$scope['section_id'])->assertOk()
            ->assertJsonPath('data.totals', $expected)->assertJsonPath('data.groups.0.section_id', $scope['section_id']);
        $this->getJson(self::REPORT.$filters)->assertOk()->assertJsonCount(2, 'data.groups')
            ->assertJsonPath('data.row_meta.total', 42)
            ->assertJsonPath('data.totals', ['present' => 33, 'late' => 3, 'absent' => 4, 'leave' => 2,
                'total' => 42, 'eligible' => 40, 'attendance_rate' => 90]);
    }

    public function test_dates_use_school_local_month_validate_boundaries_and_keep_no_record_distinct_from_leave(): void
    {
        [, $owner, $scope, $student] = $this->fixture('dates');
        $this->asActor($owner);
        $this->register($owner, $scope, $student, '2028-12-31', 'absent');
        $this->register($owner, $scope, $student, '2029-01-01', 'leave');
        $this->getJson(self::REPORT)->assertOk()
            ->assertJsonPath('data.from', '2029-01-01')->assertJsonPath('data.to', '2029-01-31')
            ->assertJsonPath('data.totals', ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 1,
                'total' => 1, 'eligible' => 0, 'attendance_rate' => null])
            ->assertJsonPath('data.groups.0.attendance_rate', null)
            ->assertJsonPath('data.rows.0.date', '2029-01-01');
        $this->getJson(self::REPORT.'?month=2028-12')->assertOk()->assertJsonPath('data.totals.attendance_rate', 0);
        $this->getJson(self::REPORT.'?month=2028-02')->assertOk()->assertJsonPath('data.to', '2028-02-29')
            ->assertJsonPath('data.row_meta.total', 0);
        $this->getJson($this->studentPath($student).'?month=2028-10')->assertOk()
            ->assertJsonPath('data.student.id', $student['student_id'])
            ->assertJsonPath('data.totals.eligible', 0)->assertJsonPath('data.totals.attendance_rate', null);
        $this->getJson(self::REPORT.'?from=2028-10-01&to=2029-01-01')->assertOk()
            ->assertJsonPath('data.totals.total', 2);
        $this->getJson(self::REPORT.'?from=2028-10-01&to=2029-01-02')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::REPORT.'?from=2028-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::REPORT.'?to=2028-11-01')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson(self::REPORT.'?from=2028-11-02&to=2028-11-01')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->getJson(self::REPORT.'?month=2028-11&from=2028-11-01&to=2028-11-02')
            ->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson(self::REPORT.'?month=2028-13')->assertUnprocessable()->assertJsonValidationErrors('month');
        $this->getJson(self::REPORT.'?page=0&per_page=101')->assertUnprocessable()->assertJsonValidationErrors(['page', 'per_page']);
    }

    public function test_dated_homeroom_scope_and_report_permission_protect_rows_totals_and_student_lookups(): void
    {
        [$school, $owner, $scope, $student, $secondScope, $secondStudent] = $this->fixture('scoped');
        [, $foreignOwner, $foreignScope, $foreignStudent] = $this->fixture('outside');
        $this->register($foreignOwner, $foreignScope, $foreignStudent, '2028-11-05', 'absent');
        $teacher = $this->reader($school, 'assigned-teacher', ['attendance.view', 'attendance.reports']);
        $viewOnly = $this->reader($school, 'view-only', ['attendance.view', 'attendance.all']);
        $reportsWithoutView = $this->reader($school, 'report-no-view', ['attendance.reports', 'attendance.all']);
        $staff = $this->insertFixture($school, 'staff', ['user_id' => $teacher->id, 'name' => $teacher->name, 'employee_no' => 'T-1']);
        $assignment = $this->insertFixture($school, 'teacher_assignments', [...$scope, 'staff_id' => $staff, 'role' => 'homeroom',
            'starts_on' => '2028-11-05', 'ends_on' => '2028-11-07']);
        $subject = $this->insertFixture($school, 'subjects', ['code' => 'SCI', 'name' => 'Science']);
        $classSubject = $this->insertFixture($school, 'class_subjects', [
            'year_id' => $secondScope['year_id'], 'year_class_id' => $secondScope['year_class_id'], 'subject_id' => $subject,
        ]);
        $this->insertFixture($school, 'teacher_assignments', [...$secondScope, 'staff_id' => $staff, 'role' => 'subject',
            'starts_on' => '2028-11-05', 'class_subject_id' => $classSubject]);
        foreach (['2028-11-04' => 'absent', '2028-11-05' => 'present', '2028-11-06' => 'late', '2028-11-07' => 'absent'] as $day => $status) {
            $this->register($owner, $scope, $student, $day, $status);
        }
        $this->register($owner, $secondScope, $secondStudent, '2028-11-05', 'absent');
        $eligibleBlank = $this->place($owner, $scope, '3', '2028-11-06');
        $nonOverlapping = $this->place($owner, $scope, '4', '2028-11-07');

        $this->getJson(self::REPORT)->assertUnauthorized();
        $this->getJson($this->studentPath($student))->assertUnauthorized();
        $this->asActor($viewOnly);
        $this->getJson(self::REPORT)->assertForbidden();
        $this->getJson($this->studentPath($student))->assertForbidden();
        $this->postJson('/logout')->assertNoContent();
        $this->asActor($reportsWithoutView);
        $this->getJson(self::REPORT)->assertForbidden();
        $this->postJson('/logout')->assertNoContent();
        $this->asActor($teacher);

        $this->getJson(self::REPORT.'?month=2028-11')->assertOk()
            ->assertJsonCount(1, 'data.groups')->assertJsonCount(2, 'data.rows')
            ->assertJsonPath('data.rows.0.date', '2028-11-06')->assertJsonPath('data.rows.1.date', '2028-11-05')
            ->assertJsonPath('data.totals.absent', 0)->assertJsonPath('data.totals.attendance_rate', 100);
        $this->getJson(self::REPORT.'?month=2028-11&section_id='.$scope['section_id'])->assertOk()
            ->assertJsonPath('data.totals.total', 2);
        $this->getJson(self::REPORT.'?month=2028-11&section_id='.$secondScope['section_id'])->assertNotFound();
        $this->getJson(self::REPORT.'?from=2028-11-07&to=2028-11-08&section_id='.$scope['section_id'])->assertNotFound();
        $this->getJson($this->studentPath($student).'?month=2028-11')->assertOk()->assertJsonPath('data.totals.total', 2);
        $this->getJson($this->studentPath($secondStudent).'?month=2028-11')->assertNotFound();
        $this->getJson($this->studentPath($eligibleBlank).'?month=2028-11')->assertOk()
            ->assertJsonPath('data.student.id', $eligibleBlank['student_id'])->assertJsonPath('data.totals.eligible', 0);
        $this->getJson($this->studentPath($nonOverlapping).'?month=2028-11')->assertNotFound();
        $this->getJson($this->studentPath($student).'?from=2028-11-04&to=2028-11-04')->assertNotFound();
        $this->getJson($this->studentPath($foreignStudent).'?month=2028-11')->assertNotFound();
        $this->getJson(self::REPORT.'?month=2028-11&section_id='.$foreignScope['section_id'])->assertNotFound();

        DB::table('teacher_assignments')->where('id', $assignment)->update(['is_active' => false]);
        $this->getJson(self::REPORT.'?month=2028-11')->assertOk()->assertJsonPath('data.totals.total', 0);
        $this->getJson($this->studentPath($student).'?month=2028-11')->assertNotFound();

        $this->postJson('/logout')->assertNoContent();
        $this->asActor($owner);
        $this->getJson(self::REPORT.'?month=2028-11')->assertOk()->assertJsonPath('data.totals.total', 5);
        $this->getJson(self::REPORT.'?month=2028-11&year_id='.$foreignScope['year_id'])->assertNotFound();
        $this->getJson(self::REPORT.'?month=2028-11&section_id='.$foreignScope['section_id'])->assertNotFound();
        $this->getJson($this->studentPath($foreignStudent).'?month=2028-11')->assertNotFound();
    }

    public function test_periods_span_distinct_academic_years_without_inheriting_the_current_year_filter(): void
    {
        [$school, $owner, $scope, $student] = $this->fixture('year-rollover');
        $pastYear = $this->insertFixture($school, 'academic_years', [
            'code' => 'Y27', 'name' => '2027–28', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01', 'status' => 'closed',
        ]);
        $oldScope = $this->section($school, $pastYear, 'Previous');
        $pastEnrollment = $this->place($owner, $oldScope, '1', '2027-08-01', '2028-08-01', $student['student_id']);
        DB::table('active_academic_years')->insert(['school_id' => $school->id, 'year_id' => $scope['year_id']]);
        $this->register($owner, $oldScope, $pastEnrollment, '2028-07-31', 'late', sessionStatus: 'locked');
        $this->register($owner, $scope, $student, '2028-08-01', 'present');

        $this->asActor($owner);
        $period = '?from=2028-07-31&to=2028-08-01';
        $this->getJson($this->studentPath($student).$period)->assertOk()->assertJsonPath('data.totals.total', 2)
            ->assertJsonPath('data.groups.0.year_id', $scope['year_id'])->assertJsonPath('data.groups.1.year_id', $pastYear)
            ->assertJsonPath('data.rows.1.date', '2028-07-31');
        $this->getJson($this->studentPath($student).$period.'&year_id='.$pastYear)->assertOk()
            ->assertJsonPath('data.totals.total', 1)->assertJsonPath('data.rows.0.status', 'late');
        $this->getJson(self::REPORT.$period.'&year_id='.$pastYear.'&section_id='.$scope['section_id'])->assertNotFound();
    }

    private function fixture(string $code): array
    {
        $school = School::query()->create(['code' => $code, 'name' => 'Synthetic School']);
        $school->settings()->create(['timezone' => 'Asia/Karachi', 'currency' => 'PKR']);
        $reporter = $this->reader($school, $code.'-reporter', ['attendance.view', 'attendance.reports', 'attendance.all']);
        $year = $this->insertFixture($school, 'academic_years', [
            'code' => 'Y28', 'name' => '2028–29', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01', 'status' => 'open',
        ]);
        $main = $this->section($school, $year, 'A');
        $other = $this->section($school, $year, 'B');

        return [$school, $reporter, $main, $this->place($reporter, $main, '1'), $other, $this->place($reporter, $other, '2')];
    }

    private function reader(School $school, string $slug, array $permissions): User
    {
        $user = $school->users()->create([
            'name' => 'Synthetic '.$slug, 'email' => $slug.'@example.test', 'password' => Str::random(40), 'is_active' => true,
        ])->refresh();
        $role = $school->roles()->create(['slug' => $slug, 'name' => $slug]);
        $role->permissions()->attach(Permission::query()->whereIn('name', $permissions)->pluck('id'));
        $user->roles()->attach($role);

        return $user;
    }

    private function section(School $school, int $year, string $code): array
    {
        $class = $this->insertFixture($school, 'classes', ['code' => 'C-'.$code, 'name' => 'Fixture Grade '.$code]);
        $offering = $this->insertFixture($school, 'year_classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $this->insertFixture($school, 'sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => $code, 'name' => 'Section '.$code]);

        return ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section];
    }

    private function place(User $owner, array $scope, string $ref, string $start = '2028-08-01', ?string $end = null, ?int $id = null): array
    {
        $school = $owner->school;
        $student = $id ?? $this->insertFixture($school, 'students', [
            'admission_no' => 'ADM-'.$ref, 'name' => 'Current Student '.$ref, 'date_of_birth' => '2016-11-04',
            'identity_fingerprint' => hash('sha256', $ref), 'status' => 'active', 'contact_phone' => '03000000000',
        ]);
        $enrollment = $this->insertFixture($school, 'enrollments', [
            'student_id' => $student, 'year_id' => $scope['year_id'], 'starts_on' => $start, 'ends_on' => $end,
        ]);
        $placement = $this->insertFixture($school, 'enrollment_placements', [
            ...$scope, 'student_id' => $student, 'enrollment_id' => $enrollment, 'starts_on' => $start,
            'ends_on' => $end, 'cause' => 'admission', 'created_by' => $owner->id,
        ]);

        return ['student_id' => $student, 'enrollment_id' => $enrollment, 'placement_id' => $placement, 'ref' => $ref];
    }

    private function register(
        User $owner, array $scope, array $student, string $date, ?string $status, string $sessionStatus = 'submitted',
        ?string $original = null, bool $oldName = false
    ): void {
        $school = $owner->school;
        $name = DB::table('sections')->where('id', $scope['section_id'])->value('name');
        $session = $this->insertFixture($school, 'attendance_sessions', [
            ...$scope, 'attendance_date' => $date, 'status' => $sessionStatus, 'created_by' => $owner->id,
            'year_name' => $oldName ? 'Historical Year Name' : '2028–29', 'class_name' => $oldName ? 'Historical Class Name' : 'Fixture Grade',
            'section_name' => $oldName ? 'Historical Section Name' : $name, 'holiday_override_reason' => 'Private override reason',
            'submitted_by' => $sessionStatus === 'draft' ? null : $owner->id,
            'submitted_at' => $sessionStatus === 'draft' ? null : $date.' 08:00:00',
            'locked_by' => $sessionStatus === 'locked' ? $owner->id : null,
            'locked_at' => $sessionStatus === 'locked' ? $date.' 08:00:00' : null,
        ]);
        $this->insertFixture($school, 'student_attendance_records', [
            ...$scope, 'session_id' => $session, 'student_id' => $student['student_id'], 'enrollment_id' => $student['enrollment_id'],
            'placement_id' => $student['placement_id'], 'attendance_date' => $date, 'status' => $status, 'marked_by' => $owner->id,
            'student_name' => $oldName ? 'Historical Student Name' : 'Recorded Student '.$student['ref'],
            'admission_no' => 'ADM-'.$student['ref'],
            'original_status' => $sessionStatus === 'draft' ? null : ($original ?? $status),
            'note' => 'Private fixture remark',
        ]);
    }

    private function insertFixture(School $school, string $table, array $fields): int
    {
        return DB::table($table)->insertGetId([
            'school_id' => $school->id, 'created_at' => now(), 'updated_at' => now(), ...$fields,
        ]);
    }

    private function studentPath(array $student): string
    {
        return '/api/v1/students/'.$student['student_id'].'/attendance';
    }

    private function asActor(User $actor): void
    {
        $this->actingAs($actor->refresh(), 'web')->withSession([Sessions::EPOCH_KEY => $actor->session_epoch]);
    }
}
