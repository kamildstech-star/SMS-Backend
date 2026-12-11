<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseTwoRolloverConcurrencyTest extends TestCase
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

    public function test_simultaneous_next_year_requests_have_one_winner_and_one_stale_conflict(): void
    {
        $school = AccessCatalog::initialize();
        $actor = $school->users()->create([
            'name' => 'Synthetic Rollover Administrator',
            'email' => 'rollover-race@example.test',
            'password' => bin2hex(random_bytes(18)),
            'is_active' => true,
        ]);
        $actor->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        // Model creation does not hydrate database defaults such as session_epoch.
        $actor->refresh();

        $catalog = app(AcademicCatalog::class);
        $class = $catalog->save($actor, AcademicResource::Classes, null, ['code' => 'R4', 'name' => 'Synthetic Grade 4']);
        $years = [];
        foreach ([2027, 2028, 2029] as $value) {
            $year = $catalog->save($actor, AcademicResource::Years, null, [
                'code' => 'YEAR-'.$value, 'name' => 'Academic year '.$value,
                'starts_on' => $value.'-08-01', 'ends_on' => ($value + 1).'-08-01',
            ]);
            $catalog->save($actor, AcademicResource::Terms, null, [
                'year_id' => $year['id'], 'code' => 'TERM1', 'name' => 'Synthetic term',
                'starts_on' => $value.'-08-01', 'ends_on' => ($value + 1).'-01-01',
            ]);
            $offering = $catalog->save($actor, AcademicResource::YearClasses, null, ['year_id' => $year['id'], 'class_id' => $class['id']]);
            $catalog->save($actor, AcademicResource::Sections, null, [
                'year_id' => $year['id'], 'year_class_id' => $offering['id'], 'code' => 'A', 'name' => 'Synthetic section A',
            ]);
            $years[] = $year['id'];
        }
        [$current, $first, $second] = $years;
        $catalog->activate($actor, $current, null);

        $workers = [];
        try {
            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach ([$first, $second] as $target) {
                $workers[] = $this->startWorker($actor->id, $target, $current);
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
            [$winningCode, $winningId] = array_pad(explode(':', str_starts_with($results[0], '200:') ? $results[0] : $results[1]), 2, '');
            $this->assertSame('200', $winningCode);
            $this->assertContains((int) $winningId, [$first, $second]);
            $losingId = (int) $winningId === $first ? $second : $first;
            $this->assertContains('409:'.$losingId, $results);
            $this->assertSame((int) $winningId, $catalog->currentYear($school->id));
            $this->assertDatabaseCount('active_academic_years', 1);
            $this->assertDatabaseHas('academic_years', ['id' => $current, 'status' => 'open']);
            $this->assertDatabaseHas('academic_years', ['id' => $losingId, 'status' => 'planned']);
            $this->assertSame(2, DB::table('audit_logs')->where('school_id', $school->id)->where('action', 'academics.year_activated')->count());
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
        $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-two-activate-worker.php'), (string) $actor, (string) $target, (string) $expected], $descriptors, $pipes, base_path());
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 12);

        return [$process, $pipes];
    }
}
