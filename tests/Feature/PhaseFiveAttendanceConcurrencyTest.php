<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Attendance\AttendanceRegisters;
use App\Domain\Students\StudentRecords;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseFiveAttendanceConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Only an isolated MySQL service supports independent process connections for this test.');
        }
        $this->migrateDisposableInstance();
    }

    public static function cases(): array
    {
        return [
            'two opens create one dated register' => ['create'],
            'two submissions create one absence event' => ['submit'],
            'same-day transfer cannot invalidate official attendance' => ['transfer'],
        ];
    }

    #[DataProvider('cases')]
    public function test_shared_school_lock_serializes_register_and_placement_writes(string $scenario): void
    {
        $school = AccessCatalog::initialize();
        $actor = $school->users()->create(['email' => 'attend-race@example.test', 'name' => 'Synthetic attendance operator',
            'is_active' => true, 'password' => 'Fixture synthetic attendance race only!'])->refresh();
        $actor->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $actor->refresh();
        $catalog = app(AcademicCatalog::class);
        $year = $catalog->save($actor, AcademicResource::Years, null, ['code' => 'ATT-25', 'name' => 'Synthetic year 25',
            'starts_on' => '2025-08-01', 'ends_on' => '2026-08-01'])['id'];
        $catalog->save($actor, AcademicResource::Terms, null, ['year_id' => $year, 'code' => 'T1', 'name' => 'Synthetic Term',
            'starts_on' => '2025-08-01', 'ends_on' => '2026-01-01']);
        $class = $catalog->save($actor, AcademicResource::Classes, null, ['code' => 'R', 'name' => 'Synthetic class'])['id'];
        $offering = $catalog->save($actor, AcademicResource::YearClasses, null, ['year_id' => $year, 'class_id' => $class])['id'];
        $a = $catalog->save($actor, AcademicResource::Sections, null, ['year_id' => $year, 'year_class_id' => $offering,
            'code' => 'A', 'name' => 'Synthetic section A'])['id'];
        $b = $catalog->save($actor, AcademicResource::Sections, null, ['year_id' => $year, 'year_class_id' => $offering,
            'code' => 'B', 'name' => 'Synthetic section B'])['id'];
        $catalog->activate($actor, $year, null);
        $registry = app(StudentRecords::class);
        $student = $registry->save($actor, null, ['name' => 'Synthetic concurrency pupil', 'date_of_birth' => '2015-09-01'])['id'];
        $enrollment = $registry->enroll($actor, $student, ['year_id' => $year, 'year_class_id' => $offering,
            'section_id' => $a, 'starts_on' => '2025-09-20'])['enrollments'][0];
        $date = '2025-10-02';
        $selection = ['year_id' => $year, 'section_id' => $a, 'date' => $date];
        $target = 0;
        if ($scenario === 'create') {
            $actions = [['create', 0, $selection], ['create', 0, $selection]];
        } else {
            $registers = app(AttendanceRegisters::class);
            [$draft] = $registers->create($actor, $selection);
            $target = $draft['session']['id'];
            $marked = $registers->mark($actor, $target, ['expected_version' => $draft['session']['version'],
                'records' => [['id' => $draft['roster'][0]['id'], 'status' => 'absent']]]);
            $submit = ['submit', $target, ['expected_version' => $marked['session']['version']]];
            $actions = [$submit, $scenario === 'submit' ? $submit : ['transfer', $student, [
                'enrollment_id' => $enrollment['id'], 'from_placement_id' => $enrollment['placements'][0]['id'],
                'year_class_id' => $offering, 'section_id' => $b, 'starts_on' => $date, 'reason' => 'Synthetic competing placement write',
            ]]];
        }

        $children = [];
        try {
            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach ($actions as [$action, $id, $payload]) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-five-attendance-worker.php'),
                    $action, (string) $actor->id, (string) $id, base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process);
                stream_set_timeout($pipes[1], 15);
                $children[] = [$process, $pipes];
            }
            foreach ($children as [, $pipes]) {
                $this->assertSame('ready', trim((string) fgets($pipes[1])));
                fwrite($pipes[0], "go\n");
                fflush($pipes[0]);
            }
            foreach ($children as [, $pipes]) {
                $this->assertSame('starting', trim((string) fgets($pipes[1])));
            }
            DB::commit();
            [$left, $right] = array_map(fn (array $p) => trim((string) fgets($p[1][1])), $children);
            $this->assertDatabaseCount('attendance_sessions', 1);
            $this->assertDatabaseCount('student_attendance_records', 1);
            if ($scenario === 'create') {
                $attId = DB::table('attendance_sessions')->value('id');
                $this->assertEqualsCanonicalizing(["200:$attId:new", "200:$attId:replay"], [$left, $right]);
                $this->assertDatabaseCount('student_attendance_notification_events', 0);
            } elseif ($scenario === 'submit') {
                $this->assertSame(["200:$target:submitted", "200:$target:submitted"], [$left, $right]);
                $this->assertDatabaseCount('student_attendance_notification_events', 1);
                $this->assertDatabaseHas('student_attendance_records', ['session_id' => $target, 'original_status' => 'absent']);
            } elseif ($left === "200:$target:submitted") {
                $this->assertSame('409:operation', $right);
                $this->assertDatabaseCount('student_attendance_notification_events', 1);
                $this->assertDatabaseCount('student_section_transfers', 0);
            } else {
                $this->assertMatchesRegularExpression('/^(409|422):/', $left);
                $this->assertSame('200:transferred', $right);
                $this->assertDatabaseCount('student_attendance_notification_events', 0);
                $this->assertDatabaseCount('student_section_transfers', 1);
                $this->assertDatabaseHas('attendance_sessions', ['id' => $target, 'status' => 'draft']);
            }
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($children as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_terminate($process);
                proc_close($process);
            }
        }
    }
}
