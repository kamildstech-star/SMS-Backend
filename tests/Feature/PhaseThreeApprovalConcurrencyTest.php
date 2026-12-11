<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Students\Admissions;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseThreeApprovalConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This test requires two independent connections to the disposable MySQL database.');
        }
        $this->migrateDisposableInstance();
    }

    public function test_parallel_retries_of_one_reviewed_application_convert_exactly_once(): void
    {
        $school = AccessCatalog::initialize();
        $actor = $school->users()->create([
            'name' => 'Synthetic Admissions Administrator',
            'email' => 'admissions-race@example.test',
            'password' => bin2hex(random_bytes(18)),
            'is_active' => true,
        ]);
        $actor->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        // Model creation does not hydrate database defaults such as session_epoch.
        $actor->refresh();

        $catalog = app(AcademicCatalog::class);
        $class = $catalog->save($actor, AcademicResource::Classes, null, ['code' => 'R4', 'name' => 'Synthetic Grade 4']);
        $year = $catalog->save($actor, AcademicResource::Years, null, [
            'code' => 'RACE-Y', 'name' => 'Synthetic academic year', 'starts_on' => '2028-08-01', 'ends_on' => '2029-08-01',
        ]);
        $offering = $catalog->save($actor, AcademicResource::YearClasses, null, ['year_id' => $year['id'], 'class_id' => $class['id']]);
        $section = $catalog->save($actor, AcademicResource::Sections, null, [
            'year_id' => $year['id'], 'year_class_id' => $offering['id'], 'code' => 'A', 'name' => 'Synthetic section A', 'capacity' => 1,
        ]);
        $admissions = app(Admissions::class);
        $draft = $admissions->save($actor, null, [
            'name' => 'Synthetic intake candidate', 'date_of_birth' => '2016-01-03',
            'year_id' => $year['id'], 'year_class_id' => $offering['id'], 'section_id' => $section['id'], 'starts_on' => '2028-08-01',
        ]);
        $submitted = $admissions->transition($actor, $draft['id'], 'submit', ['expected_version' => $draft['version']]);
        $review = $admissions->transition($actor, $submitted['id'], 'review', ['expected_version' => $submitted['version']]);

        $workers = [];
        try {
            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            for ($i = 0; $i < 2; $i++) {
                $workers[] = $this->startWorker($actor->id, $review['id'], $review['version']);
            }
            foreach ($workers as [, $pipes]) {
                $this->assertSame('ready', trim((string) fgets($pipes[1])));
                fwrite($pipes[0], "go\n");
                fflush($pipes[0]);
            }
            foreach ($workers as [, $pipes]) {
                $this->assertSame('starting', trim((string) fgets($pipes[1])));
            }
            DB::commit();

            $results = [];
            foreach ($workers as [, $pipes]) {
                $results[] = trim((string) fgets($pipes[1]));
            }
            $this->assertMatchesRegularExpression('/^200:[1-9][0-9]*$/', $results[0]);
            $this->assertSame($results[0], $results[1], 'Both requests receive the same student on a matching approval replay.');
            $student = (int) explode(':', $results[0])[1];
            $this->assertDatabaseHas('students', ['id' => $student, 'admission_application_id' => $review['id']]);
            $this->assertDatabaseHas('admission_applications', ['id' => $review['id'], 'status' => 'approved']);
            $this->assertDatabaseCount('students', 1);
            $this->assertDatabaseCount('enrollments', 1);
            $this->assertDatabaseCount('enrollment_placements', 1);
            $this->assertSame(1, DB::table('audit_logs')->where('school_id', $school->id)->where('action', 'admissions.approved')->count());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            foreach ($workers as [$process, $pipes]) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    private function startWorker(int $actor, int $target, int $expected): array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-three-approve-worker.php'), (string) $actor, (string) $target, (string) $expected], $descriptors, $pipes, base_path());
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 12);

        return [$process, $pipes];
    }
}
