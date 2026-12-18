<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Library\LibraryDesk;
use App\Domain\Students\StudentData;
use App\Models\Role;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseTenLibraryConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Library same-copy contention requires isolated MySQL connections.');
        }
        $this->migrateDisposableInstance();
    }

    public static function conflicts(): array
    {
        return ['same copy to different borrowers' => [false], 'different copies at one borrower limit' => [true]];
    }

    #[DataProvider('conflicts')]
    public function test_parallel_requests_cannot_exceed_copy_availability_or_borrower_limits(bool $borrowerConflict): void
    {
        $this->travelTo(CarbonImmutable::parse('2028-12-01T10:00:00Z'));
        $school = AccessCatalog::initialize();
        $children = [];
        try {
            $operator = $school->users()->create(['name' => 'Fictional lending operator', 'email' => 'library-race@example.test',
                'password' => 'Synthetic competition fixture only!', 'is_active' => true])->refresh();
            $operator->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
            $desk = app(LibraryDesk::class);
            $desk->savePolicy($operator, ['expected_version' => 0, 'loan_days' => 7, 'daily_fine_paisa' => 0, 'fine_cap_paisa' => 0, 'student_open_limit' => 2, 'staff_open_limit' => $borrowerConflict ? 1 : 3,
                'lost_charge_paisa' => 65000, 'damaged_charge_paisa' => 15000]);
            $book = $desk->book($operator, ['title' => 'Fictional contention title', 'author' => 'Synthetic author']);
            $copy = $desk->copy($operator, ['book_id' => $book['id'], 'accession' => 'RACE-COPY']);
            $first = StudentData::insert('staff', $school->id, ['employee_no' => 'RACE-A', 'name' => 'Fictional first borrower']);
            $second = $borrowerConflict ? $first : StudentData::insert('staff', $school->id, ['employee_no' => 'RACE-B', 'name' => 'Fictional second borrower']);
            $secondCopy = $borrowerConflict ? $desk->copy($operator, ['book_id' => $book['id'], 'accession' => 'RACE-COPY-2']) : $copy;

            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach ([[$first, $copy['id']], [$second, $secondCopy['id']]] as [$borrower, $copyId]) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-ten-library-worker.php'),
                    (string) $operator->id, (string) $copyId, (string) $borrower, (string) Str::uuid()],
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
            $responses = array_map(fn ($worker) => trim((string) fgets($worker[1][1])), $children);
            sort($responses);
            $this->assertMatchesRegularExpression('/^201:[1-9][0-9]*$/', $responses[0]);
            $this->assertSame('409:conflict', $responses[1]);
            $this->assertDatabaseCount('library_loans', 1);
            if ($borrowerConflict) {
                $this->assertDatabaseHas('library_loans', ['staff_id' => $first, 'returned_on' => null]);
            } else {
                $this->assertDatabaseHas('library_loans', ['open_copy_id' => $copy['id'], 'returned_on' => null]);
            }
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'library.loan.issued')->count());
        } finally {
            while (DB::transactionLevel() > 0) {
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
}
