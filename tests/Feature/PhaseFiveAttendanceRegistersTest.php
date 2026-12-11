<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseFiveAttendanceRegistersTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/attendance';

    private School $school;

    private User $admin;

    private int $year;

    private int $class;

    private int $offering;

    private int $sectionA;

    private int $sectionB;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        // 20:30 UTC on October 4 is already October 5 in the school's timezone.
        $this->travelTo(CarbonImmutable::parse('2028-10-04 20:30:00', 'UTC'));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->actor('admin', Role::ADMINISTRATOR);
        $this->signIn($this->admin);
        $this->year = $this->save(AcademicResource::Years, [
            'code' => 'FIX28', 'name' => 'Fictional academic year', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01',
        ]);
        $this->class = $this->save(AcademicResource::Classes, ['code' => 'GR-3', 'name' => 'Fictional class']);
        $this->offering = $this->save(AcademicResource::YearClasses, ['year_id' => $this->year, 'class_id' => $this->class]);
        $this->sectionA = $this->section('A');
        $this->sectionB = $this->section('B');
    }

    public function test_register_is_explicit_versioned_and_finalization_is_idempotent(): void
    {
        $this->student('A student');
        $this->student('B student');
        $this->student('Z future enrollment', starts: '2028-10-06');
        $this->getJson(self::ROOT.'/register?'.http_build_query($this->selection()))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.session', null)->assertJsonCount(2, 'data.roster')
            ->assertJsonPath('data.roster.0.status', null)->assertJsonPath('data.roster.0.approved_leave', false);
        $this->assertDatabaseCount('attendance_sessions', 0);

        $draft = $this->postJson(self::ROOT.'/sessions', $this->selection())->assertCreated()->json('data');
        $id = $draft['session']['id'];
        $recordA = $draft['roster'][0]['id'];
        $recordB = $draft['roster'][1]['id'];
        $path = self::ROOT."/sessions/{$id}";
        $this->assertSame(1, $draft['session']['version']);
        $this->postJson(self::ROOT.'/sessions', $this->selection())
            ->assertOk()->assertJsonPath('data.session.id', $id)->assertJsonPath('data.session.version', 1);
        $this->postJson($path.'/submit', ['expected_version' => 1])->assertUnprocessable()->assertJsonValidationErrors('records');
        $this->postJson($path.'/lock', ['expected_version' => 1])->assertConflict();
        $this->patchJson($path, ['expected_version' => 1, 'records' => [
            ['id' => $recordA, 'status' => 'absent'], ['id' => $recordB, 'status' => 'leave'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('records');
        $this->assertDatabaseHas('student_attendance_records', ['id' => $recordA, 'version' => 1, 'status' => null]);
        $this->patchJson($path, ['expected_version' => 1, 'records' => [['id' => $recordA, 'status' => 'leave', 'version' => 5]]])
            ->assertUnprocessable()->assertJsonValidationErrors('records.0');
        $this->patchJson($path, ['expected_version' => 1, 'records' => [
            ['id' => $recordA, 'status' => 'absent'], ['id' => (string) $recordA, 'status' => 'late'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('records.0.id');

        $this->patchJson($path, ['expected_version' => 1, 'records' => [['id' => $recordA, 'status' => 'absent']]])
            ->assertOk()->assertJsonPath('data.session.version', 2)->assertJsonPath('data.roster.0.version', 2)
            ->assertJsonPath('data.roster.0.original_status', null);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
        $this->patchJson($path, ['expected_version' => 1, 'records' => [['id' => $recordA, 'status' => 'late']]])->assertConflict();
        $this->patchJson($path, ['expected_version' => 2, 'records' => [['id' => $recordA, 'status' => null]]])
            ->assertOk()->assertJsonPath('data.session.version', 3)->assertJsonPath('data.roster.0.status', null);
        $this->patchJson($path, ['expected_version' => 3, 'records' => [
            ['id' => $recordA, 'status' => 'absent'],
            ['id' => $recordB, 'status' => 'leave', 'note' => 'Synthetic office note'],
        ]])->assertOk()->assertJsonPath('data.session.version', 4);
        $this->postJson($path.'/submit', ['expected_version' => 3])->assertConflict();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson($path.'/submit', ['expected_version' => 4])->assertOk()
                ->assertJsonPath('data.session.status', 'submitted')->assertJsonPath('data.session.version', 5)
                ->assertJsonPath('data.roster.0.original_status', 'absent')->assertJsonPath('data.roster.1.original_status', 'leave');
        }
        $this->assertDatabaseCount('student_attendance_notification_events', 1);
        $this->assertDatabaseHas('student_attendance_notification_events',
            ['session_id' => $id, 'record_id' => $recordA, 'state' => 'pending', 'record_version' => 4, 'event_type' => 'absence.recorded']);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson($path.'/lock', ['expected_version' => 5])
                ->assertOk()->assertJsonPath('data.session.status', 'locked')->assertJsonPath('data.session.version', 6);
        }
        $this->patchJson($path, ['expected_version' => 6, 'records' => [['id' => $recordA, 'status' => 'present']]])->assertConflict();
        $this->postJson($path.'/refresh', ['expected_version' => 6])->assertConflict();
        $this->getJson(self::ROOT.'/sessions?status=locked&per_page=1')
            ->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('meta.total', 1)
            ->assertJsonMissingPath('data.0.holiday_override_reason');
        $this->assertDatabaseCount('attendance_sessions', 1);
        $this->assertDatabaseCount('student_attendance_records', 2);
    }

    public function test_refresh_handles_stale_transferred_roster_without_changing_another_register(): void
    {
        [$student, $annual, $placement] = $this->student('A transferring learner');
        [$staying] = $this->student('B remaining learner');
        $draft = $this->postJson(self::ROOT.'/sessions', $this->selection())->assertCreated()->json('data');
        $id = $draft['session']['id'];
        $path = self::ROOT."/sessions/{$id}";
        $this->patchJson($path, ['expected_version' => 1, 'records' => [
            ['id' => $draft['roster'][0]['id'], 'status' => 'absent'], ['id' => $draft['roster'][1]['id'], 'status' => 'present'],
        ]])->assertOk()->assertJsonPath('data.session.version', 2);
        $this->postJson("/api/v1/students/{$student}/transfers", [
            'enrollment_id' => $annual, 'from_placement_id' => $placement, 'year_class_id' => $this->offering, 'section_id' => $this->sectionB,
            'starts_on' => '2028-10-05', 'reason' => 'Synthetic section transfer',
        ])->assertOk();
        $this->getJson($path)->assertOk()->assertJsonPath('data.roster_stale', true)
            ->assertJsonCount(1, 'data.roster')->assertJsonPath('data.roster.0.student_id', $staying);
        $this->postJson($path.'/submit', ['expected_version' => 2])->assertConflict();
        $this->postJson(self::ROOT.'/sessions', $this->selection(section: $this->sectionB))->assertConflict();
        $this->assertDatabaseCount('attendance_sessions', 1);

        $this->postJson($path.'/refresh', ['expected_version' => 2])
            ->assertOk()->assertJsonPath('data.roster_stale', false)->assertJsonPath('data.session.version', 3)
            ->assertJsonCount(1, 'data.roster')->assertJsonPath('data.roster.0.id', $draft['roster'][1]['id'])
            ->assertJsonPath('data.roster.0.status', 'present');
        $this->assertDatabaseMissing('student_attendance_records', ['id' => $draft['roster'][0]['id']]);
        $this->postJson(self::ROOT.'/sessions', $this->selection(section: $this->sectionB))
            ->assertCreated()->assertJsonCount(1, 'data.roster')->assertJsonPath('data.roster.0.student_id', $student)
            ->assertJsonPath('data.roster.0.status', null);
        $this->getJson(self::ROOT.'/register?'.http_build_query($this->selection('2028-10-04')))
            ->assertOk()->assertJsonCount(2, 'data.roster')->assertJsonPath('data.roster.0.student_id', $student);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
    }

    public function test_reciprocal_transfers_release_departed_draft_rows_without_touching_another_section(): void
    {
        [$studentA, $annualA, $placementA] = $this->student('Learner from A');
        [$studentB, $annualB, $placementB] = $this->student('Learner from B', section: $this->sectionB);
        $draftA = $this->postJson(self::ROOT.'/sessions', $this->selection())->assertCreated()->json('data');
        $draftB = $this->postJson(self::ROOT.'/sessions', $this->selection(section: $this->sectionB))->assertCreated()->json('data');
        $pathA = self::ROOT.'/sessions/'.$draftA['session']['id'];
        $pathB = self::ROOT.'/sessions/'.$draftB['session']['id'];

        foreach ([[$studentA, $annualA, $placementA, $this->sectionB], [$studentB, $annualB, $placementB, $this->sectionA]] as [$student, $annual, $placement, $destination]) {
            $this->postJson("/api/v1/students/{$student}/transfers", [
                'enrollment_id' => $annual, 'from_placement_id' => $placement, 'year_class_id' => $this->offering,
                'section_id' => $destination, 'starts_on' => '2028-10-05', 'reason' => 'Synthetic reciprocal transfer',
            ])->assertOk();
        }
        $this->getJson($pathA)->assertOk()->assertJsonPath('data.roster_conflict', true)->assertJsonCount(0, 'data.roster');
        $this->postJson($pathA.'/refresh', ['expected_version' => 1])->assertOk()
            ->assertJsonPath('data.roster_stale', true)->assertJsonPath('data.roster_conflict', true)
            ->assertJsonPath('data.session.version', 2);
        $this->assertDatabaseMissing('student_attendance_records', ['id' => $draftA['roster'][0]['id']]);
        $this->assertDatabaseHas('student_attendance_records', ['id' => $draftB['roster'][0]['id']]);
        $this->postJson($pathA.'/submit', ['expected_version' => 2])->assertConflict();
        $this->postJson($pathA.'/refresh', ['expected_version' => 2])->assertOk()->assertJsonPath('data.session.version', 2);
        $this->postJson($pathB.'/refresh', ['expected_version' => 1])->assertOk()
            ->assertJsonPath('data.roster_stale', false)->assertJsonPath('data.roster_conflict', false)
            ->assertJsonPath('data.roster.0.student_id', $studentA);
        $this->postJson($pathA.'/refresh', ['expected_version' => 2])->assertOk()
            ->assertJsonPath('data.roster_stale', false)->assertJsonPath('data.roster_conflict', false)
            ->assertJsonPath('data.roster.0.student_id', $studentB)->assertJsonPath('data.session.version', 3);
        $this->assertDatabaseCount('student_attendance_records', 2);
        $this->assertDatabaseCount('student_attendance_notification_events', 0);
    }

    public function test_school_local_holiday_closed_year_and_scoped_staff_permissions(): void
    {
        $this->student('Permission fixture');
        $this->postJson(self::ROOT.'/sessions', $this->selection('2028-10-06'))->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->postJson(self::ROOT.'/sessions', $this->selection('2029-08-01'))->assertUnprocessable()->assertJsonValidationErrors('date');
        $this->save(AcademicResource::Holidays, ['year_id' => $this->year, 'name' => 'Synthetic event',
            'kind' => 'event', 'starts_on' => '2028-10-04', 'ends_on' => '2028-10-05']);
        $this->postJson(self::ROOT.'/sessions', $this->selection('2028-10-04'))->assertCreated();

        // This holiday starts on today's school-local date, and does not extend through end date.
        $this->save(AcademicResource::Holidays, ['year_id' => $this->year, 'name' => 'Synthetic calendar holiday',
            'kind' => 'holiday', 'starts_on' => '2028-10-05', 'ends_on' => '2028-10-06']);
        $this->getJson(self::ROOT.'/register?'.http_build_query($this->selection()))
            ->assertOk()->assertJsonPath('data.holiday.name', 'Synthetic calendar holiday');
        $this->getJson(self::ROOT.'/register?'.http_build_query($this->selection('2028-10-06')))
            ->assertOk()->assertJsonPath('data.holiday', null);
        $this->postJson(self::ROOT.'/sessions', $this->selection())->assertUnprocessable()->assertJsonValidationErrors('holiday_override_reason');

        $teacher = $this->actor('teacher', 'teacher');
        $staff = $this->save(AcademicResource::Staff, ['name' => 'Synthetic teacher', 'employee_no' => 'T99', 'user_id' => $teacher->id]);
        $this->save(AcademicResource::Assignments, ['year_id' => $this->year, 'year_class_id' => $this->offering,
            'section_id' => $this->sectionA, 'staff_id' => $staff, 'role' => 'homeroom', 'starts_on' => '2028-10-05', 'ends_on' => '2028-10-06']);
        $this->school->roles()->where('slug', 'teacher')->firstOrFail()->permissions()->attach(
            Permission::query()->whereIn('name', ['attendance.view', 'attendance.mark'])->pluck('id')
        );
        $this->signIn($teacher);
        $this->getJson(self::ROOT.'/sessions')->assertOk()->assertJsonPath('meta.total', 0);
        $this->postJson(self::ROOT.'/sessions', $this->selection() + ['holiday_override_reason' => 'Synthetic event exception'])->assertForbidden();
        $this->getJson(self::ROOT.'/register?'.http_build_query($this->selection(section: $this->sectionB)))->assertForbidden();
        $this->signIn($this->admin);
        $draft = $this->postJson(self::ROOT.'/sessions', $this->selection() + ['holiday_override_reason' => 'Synthetic calendar exception'])
            ->assertCreated()->json('data');
        $path = self::ROOT.'/sessions/'.$draft['session']['id'];
        $this->signIn($teacher);
        $this->getJson(self::ROOT.'/sessions')->assertOk()->assertJsonPath('meta.total', 1);
        $this->patchJson($path, ['expected_version' => 1, 'records' => [['id' => $draft['roster'][0]['id'], 'status' => 'late']]])
            ->assertOk()->assertJsonPath('data.session.version', 2);
        $this->postJson($path.'/submit', ['expected_version' => 2])->assertForbidden();
        $this->signIn($this->admin);
        DB::table('academic_years')->where('id', $this->year)->update(['status' => 'closed']);
        $this->postJson($path.'/submit', ['expected_version' => 2])->assertConflict();
        $this->postJson($path.'/refresh', ['expected_version' => 2])->assertConflict();
        $this->getJson($path)->assertOk()->assertJsonPath('data.year_status', 'closed');

        $parent = $this->actor('parent', 'parent');
        $this->signIn($parent);
        $this->getJson($path)->assertForbidden();
        $this->patchJson($path, [])->assertForbidden();
    }

    public function test_storage_rejects_mismatched_session_or_placement_even_when_ids_exist(): void
    {
        $this->student('Foreign key fixture A');
        $this->student('Foreign key fixture B', section: $this->sectionB);
        $first = $this->postJson(self::ROOT.'/sessions', $this->selection())->assertCreated()->json('data');
        $second = $this->postJson(self::ROOT.'/sessions', $this->selection(section: $this->sectionB))->assertCreated()->json('data');
        $row = (array) DB::table('student_attendance_records')->where('id', $first['roster'][0]['id'])->first();
        unset($row['id']);
        $this->rejectRow($row);
        $this->rejectRow(array_replace($row, ['session_id' => $second['session']['id']]));
        $this->rejectRow(array_replace($row, ['placement_id' => $second['roster'][0]['placement_id']]));
        $this->rejectRow(array_replace($row, ['attendance_date' => '2028-10-04']));
        $this->assertDatabaseCount('student_attendance_records', 2);
    }

    private function rejectRow(array $row): void
    {
        try {
            DB::transaction(fn () => DB::table('student_attendance_records')->insert($row));
            $this->fail('The attendance constraint allowed an invalid record.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }
    }

    private function selection(string $date = '2028-10-05', ?int $section = null): array
    {
        return ['year_id' => $this->year, 'section_id' => $section ?? $this->sectionA, 'date' => $date];
    }

    private function student(string $name, string $starts = '2028-09-01', ?int $section = null): array
    {
        $student = $this->postJson('/api/v1/students', ['name' => $name, 'date_of_birth' => '2016-03-09'])
            ->assertCreated()->json('data.id');
        $annual = $this->postJson("/api/v1/students/{$student}/enrollments", [
            'year_id' => $this->year, 'year_class_id' => $this->offering, 'section_id' => $section ?? $this->sectionA, 'starts_on' => $starts,
        ])->assertCreated()->json('data.enrollments.0');

        return [$student, $annual['id'], $annual['placements'][0]['id']];
    }

    private function section(string $name): int
    {
        return $this->save(AcademicResource::Sections, [
            'year_id' => $this->year, 'year_class_id' => $this->offering, 'code' => $name, 'name' => 'Section '.$name,
        ]);
    }

    private function save(AcademicResource $resource, array $fields): int
    {
        return app(AcademicCatalog::class)->save($this->admin, $resource, null, $fields)['id'];
    }

    private function actor(string $name, string $role): User
    {
        $user = $this->school->users()->create(['name' => 'Synthetic '.$name, 'email' => "$name@phase5-register.example.test",
            'password' => 'Synthetic register test 42!', 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
