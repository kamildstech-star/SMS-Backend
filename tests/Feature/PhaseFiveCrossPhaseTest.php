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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhaseFiveCrossPhaseTest extends TestCase
{
    use RefreshDatabase;

    private School $school;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        // 20:00 UTC on October 14 is October 15 in the fixture school's timezone.
        $this->travelTo(CarbonImmutable::parse('2027-10-14 20:00:00', 'UTC'));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->actor('admin', Role::ADMINISTRATOR);
    }

    public function test_dated_transfer_and_incomplete_registers_do_not_rewrite_attendance_or_infer_absence(): void
    {
        $this->signIn($this->admin);
        [$year, $offering, $one, $two] = $this->structure();
        $student = $this->postJson('/api/v1/students', ['name' => 'Synthetic cross-phase pupil', 'date_of_birth' => '2015-09-05',
            'contact_phone' => '03001239876'])->assertCreated()->json('data.id');
        $annual = $this->postJson("/api/v1/students/{$student}/enrollments", [
            'year_id' => $year, 'year_class_id' => $offering, 'section_id' => $one, 'starts_on' => '2027-09-20',
        ])->assertCreated()->json('data.enrollments.0');

        $tenant = ['year_id' => $year, 'section_id' => $one];
        $this->getJson('/api/v1/attendance/options?'.http_build_query($tenant + ['date' => '2027-09-19']))
            ->assertOk()->assertJsonPath('data.today', '2027-10-15')->assertJsonPath('data.student_meta.total', 0);

        $changed = $this->postJson("/api/v1/students/{$student}/transfers", [
            'enrollment_id' => $annual['id'], 'from_placement_id' => $annual['placements'][0]['id'], 'year_class_id' => $offering,
            'section_id' => $two, 'starts_on' => '2027-10-05', 'reason' => 'Synthetic switch to section B',
        ])->assertOk()->json('data.enrollments.0');
        $newPlacement = $changed['placements'][1]['id'];
        $this->getJson('/api/v1/attendance/options?'.http_build_query($tenant + ['date' => '2027-10-04']))
            ->assertOk()->assertJsonPath('data.students.0.id', $student)->assertJsonMissingPath('data.students.0.contact_phone');
        $this->getJson('/api/v1/attendance/options?'.http_build_query($tenant + ['date' => '2027-10-05']))
            ->assertOk()->assertJsonPath('data.student_meta.total', 0);
        $this->getJson('/api/v1/attendance/options?'.http_build_query(['year_id' => $year, 'section_id' => $two, 'date' => '2027-10-05']))
            ->assertOk()->assertJsonPath('data.students.0.id', $student);

        // Exactly seven submitted records across two sections; a marked draft is not an absence.
        foreach ([
            ['2027-10-01', $one, 'present'], ['2027-10-02', $one, 'present'], ['2027-10-04', $one, 'late'],
            ['2027-10-05', $two, 'present'], ['2027-10-06', $two, 'leave'],
            ['2027-10-07', $two, 'present'], ['2027-10-08', $two, 'absent'], ['2027-10-09', $two, 'absent'],
        ] as [$date, $section, $status]) {
            $draft = $this->postJson('/api/v1/attendance/sessions', ['year_id' => $year, 'section_id' => $section, 'date' => $date])
                ->assertSuccessful()->assertJsonPath('data.roster.0.student_id', $student)->json('data');
            $id = $draft['session']['id'];
            $marked = $this->patchJson("/api/v1/attendance/sessions/{$id}", [
                'expected_version' => $draft['session']['version'], 'records' => [
                    ['id' => $draft['roster'][0]['id'], 'status' => $status, 'note' => $status === 'leave' ? 'Synthetic desk leave record' : null],
                ],
            ])->assertOk()->json('data');
            if ($date !== '2027-10-09') {
                $submit = ['expected_version' => $marked['session']['version']];
                $this->postJson("/api/v1/attendance/sessions/{$id}/submit", $submit)
                    ->assertOk()->assertJsonPath('data.session.status', 'submitted');
                if ($status === 'absent') {
                    $this->postJson("/api/v1/attendance/sessions/{$id}/submit", $submit)->assertOk();
                }
            }
        }
        $this->assertDatabaseCount('student_attendance_notification_events', 1);
        $this->assertDatabaseHas('student_attendance_notification_events', ['event_type' => 'absence.recorded', 'state' => 'pending']);
        $this->getJson("/api/v1/students/{$student}/attendance?month=2027-10")
            ->assertOk()->assertJsonPath('data.totals.present', 4)->assertJsonPath('data.totals.late', 1)
            ->assertJsonPath('data.totals.leave', 1)->assertJsonPath('data.totals.absent', 1)
            ->assertJsonPath('data.totals.total', 7)->assertJsonPath('data.totals.eligible', 6)
            ->assertJsonPath('data.totals.attendance_rate', 83.33);
        $this->getJson("/api/v1/reports/attendance?year_id={$year}&section_id={$one}&month=2027-10")
            ->assertOk()->assertJsonPath('data.totals.total', 3)->assertJsonPath('data.totals.absent', 0);
        $this->getJson("/api/v1/reports/attendance?year_id={$year}&section_id={$two}&month=2027-10")
            ->assertOk()->assertJsonPath('data.totals.total', 4)->assertJsonPath('data.totals.absent', 1);

        $this->postJson("/api/v1/students/{$student}/transfers", [
            'enrollment_id' => $annual['id'], 'from_placement_id' => $newPlacement,
            'year_class_id' => $offering, 'section_id' => $one, 'starts_on' => '2027-10-07', 'reason' => 'Synthetic backdated change',
        ])->assertConflict();
        $this->postJson("/api/v1/students/{$student}/withdraw", [
            'enrollment_id' => $annual['id'], 'from_placement_id' => $newPlacement,
            'starts_on' => '2027-10-08', 'reason' => 'Synthetic backdated exit',
        ])->assertConflict();
        $this->patchJson("/api/v1/academics/years/{$year}", ['ends_on' => '2027-10-07'])
            ->assertUnprocessable()->assertJsonValidationErrors('ends_on');
        $this->assertDatabaseHas('enrollment_placements', ['id' => $newPlacement, 'section_id' => $two, 'ends_on' => null]);
        $this->assertDatabaseCount('student_attendance_notification_events', 1);
    }

    public function test_attendance_staff_options_are_effective_dated_and_assignment_scoped(): void
    {
        [$year, $offering, $one, $two] = $this->structure();
        $teacher = $this->actor('teacher', 'teacher');
        $teacherRole = $this->school->roles()->where('slug', 'teacher')->firstOrFail();
        $this->signIn($teacher);
        $this->getJson('/api/v1/attendance/options')->assertForbidden();
        $teacherRole->permissions()->attach(Permission::query()->whereIn('name', ['attendance.view', 'attendance.mark'])->pluck('id'));
        $staff = $this->save(AcademicResource::Staff, ['name' => 'Synthetic class teacher', 'employee_no' => 'T53', 'user_id' => $teacher->id]);
        $this->save(AcademicResource::Assignments, ['year_id' => $year, 'year_class_id' => $offering,
            'section_id' => $one, 'staff_id' => $staff, 'role' => 'homeroom', 'starts_on' => '2027-10-01', 'ends_on' => '2027-10-06']);
        $this->signIn($teacher);
        $this->getJson("/api/v1/attendance/options?year_id={$year}&date=2027-10-05")
            ->assertOk()->assertJsonCount(1, 'data.sections')->assertJsonPath('data.sections.0.id', $one);
        $this->getJson("/api/v1/attendance/options?year_id={$year}&date=2027-10-06")
            ->assertOk()->assertJsonCount(0, 'data.sections');
        $this->getJson("/api/v1/attendance/register?year_id={$year}&section_id={$two}&date=2027-10-05")->assertForbidden();
        $this->getJson("/api/v1/attendance/register?year_id={$year}&section_id={$one}&date=2027-10-06")->assertForbidden();
        $this->getJson("/api/v1/reports/attendance?year_id={$year}&month=2027-10")->assertForbidden();
    }

    private function structure(): array
    {
        $year = $this->save(AcademicResource::Years, ['code' => 'FIX-27', 'name' => 'Synthetic attendance year',
            'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $this->save(AcademicResource::Terms, ['year_id' => $year, 'code' => 'T1', 'name' => 'Short synthetic term',
            'starts_on' => '2027-08-01', 'ends_on' => '2027-10-04']);
        $class = $this->save(AcademicResource::Classes, ['code' => 'GR-5', 'name' => 'Synthetic grade']);
        $offering = $this->save(AcademicResource::YearClasses, ['year_id' => $year, 'class_id' => $class]);
        $one = $this->save(AcademicResource::Sections, ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Section A']);
        $two = $this->save(AcademicResource::Sections, ['year_id' => $year, 'year_class_id' => $offering, 'code' => 'B', 'name' => 'Section B']);

        app(AcademicCatalog::class)->activate($this->admin, $year, null);

        return [$year, $offering, $one, $two];
    }

    private function save(AcademicResource $resource, array $fields): int
    {
        return app(AcademicCatalog::class)->save($this->admin, $resource, null, $fields)['id'];
    }

    private function actor(string $name, string $role): User
    {
        $user = $this->school->users()->create(['name' => 'Synthetic '.$name, 'email' => "$name@phase5-boundary.example.test",
            'password' => 'Synthetic attendance test 42!', 'is_active' => true])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $role)->value('id'));

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->flushSession();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user->refresh(), 'web');
    }
}
