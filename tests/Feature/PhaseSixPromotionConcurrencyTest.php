<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Promotions\Promotions;
use App\Domain\Students\StudentData;
use App\Domain\Students\StudentRecords;
use App\Models\Role;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseSixPromotionConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Promotion process contention requires isolated MySQL connections.');
        }
        $this->migrateDisposableInstance();
    }

    public static function scenarios(): array
    {
        return ['distinct students compete for one seat' => [false], 'same request replays the one decision' => [true]];
    }

    #[DataProvider('scenarios')]
    public function test_school_lock_prevents_overselling_the_final_promotion_seat(bool $same): void
    {
        config(['app.key' => 'base64:'.base64_encode(hash('sha256', 'Synthetic promotion process-test key only', true))]);
        $this->travelTo(CarbonImmutable::parse('2028-04-01T09:00:00+05:00'));
        $school = AccessCatalog::initialize();
        $actor = $school->users()->create([
            'email' => 'promotion-race@example.test', 'name' => 'Synthetic promotion operator', 'is_active' => true, 'password' => Str::random(40),
        ])->refresh();
        $actor->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $insert = fn (string $table, array $attributes) => StudentData::insert($table, $school->id, $attributes);
        $source = $this->section($school, 'A', '2027-04-01', '2028-04-01', 5);
        $target = $this->section($school, 'B', '2028-04-01', '2029-04-01', 1);
        $term = $insert('academic_terms', ['year_id' => $source['year_id'], 'code' => 'T1', 'name' => 'Term 1',
            'starts_on' => '2027-04-01', 'ends_on' => '2028-04-01']);
        $type = $insert('exam_types', ['code' => 'FINAL', 'name' => 'Final']);
        $exam = $insert('exams', $source + [
            'exam_type_id' => $type, 'term_id' => $term, 'roster_on' => '2028-03-01', 'name' => 'Synthetic final',
            'type_name' => 'Final', 'term_name' => 'Term 1', 'year_name' => 'Source year', 'class_name' => 'Grade A',
            'section_name' => 'Section A', 'school_name' => 'Synthetic school', 'pass_basis_points' => 4000,
            'status' => 'published', 'published_revision' => 1, 'version' => 4,
        ]);

        $payloads = [];
        foreach (['A', 'B'] as $label) {
            $student = $insert('students', ['name' => 'Pupil '.$label, 'admission_no' => 'RACE-'.$label,
                'date_of_birth' => '2015-01-01', 'identity_fingerprint' => hash('sha256', $label), 'status' => 'active']);
            $enrollment = app(StudentRecords::class)->enrollWithinLock($school, $actor, $student, $source + ['starts_on' => '2027-04-01']);
            $placement = DB::table('enrollment_placements')->where('enrollment_id', $enrollment)->value('id');
            $anchor = ['exam_id' => $exam, 'student_id' => $student, 'enrollment_id' => $enrollment, 'placement_id' => $placement];
            $insert('exam_roster', $anchor + $source + ['name' => 'Pupil '.$label, 'admission_no' => 'RACE-'.$label]);
            $insert('exam_results', $anchor + ['revision' => 1, 'earned_hundredths' => 33500, 'max_hundredths' => 40000,
                'percentage_basis_points' => 8375, 'outcome' => 'pass', 'grade' => 'A', 'snapshot' => '{}']);
            $payload = ['exam_id' => $exam, 'reason' => 'Synthetic rollover', 'decisions' => [
                ['student_id' => $student, 'outcome' => 'promote', 'target_section_id' => $target['section_id']],
            ]];
            $preview = app(Promotions::class)->preview($actor, $payload);
            $this->assertTrue($preview['can_execute']);
            $payloads[] = $payload + ['preview_token' => $preview['preview_token'], 'idempotency_key' => (string) Str::uuid()];
        }

        $children = [];
        try {
            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach ($same ? [$payloads[0], $payloads[0]] : $payloads as $payload) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-six-promotion-worker.php'),
                    (string) $actor->id, base64_encode(json_encode($payload, JSON_THROW_ON_ERROR))],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
                $this->assertIsResource($process);
                stream_set_timeout($pipes[1], 20);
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
            $responses = array_map(fn ($p) => trim((string) fgets($p[1][1])), $children);

            $this->assertDatabaseCount('promotion_batches', 1);
            $this->assertDatabaseCount('promotion_outcomes', 1);
            $this->assertDatabaseCount('enrollments', 3);
            $this->assertSame(1, DB::table('enrollment_placements')->where('section_id', $target['section_id'])->count());
            $decision = DB::table('promotion_outcomes')->sole();
            $identity = $decision->batch_id.':'.$decision->target_enrollment_id;
            $this->assertEqualsCanonicalizing(['201:'.$identity, $same ? '200:'.$identity : '409:conflict'], $responses);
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
            $this->travelBack();
        }
    }

    private function section(School $school, string $label, string $start, string $end, int $capacity): array
    {
        $insert = fn (string $table, array $attributes) => StudentData::insert($table, $school->id, $attributes);
        $year = $insert('academic_years', ['code' => $label, 'name' => 'Year '.$label, 'starts_on' => $start, 'ends_on' => $end, 'status' => 'open']);
        $class = $insert('classes', ['code' => $label, 'name' => 'Grade '.$label]);
        $offering = $insert('year_classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $insert('sections', ['year_id' => $year, 'year_class_id' => $offering, 'code' => $label, 'name' => 'Section '.$label, 'capacity' => $capacity]);

        return ['year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section];
    }
}
