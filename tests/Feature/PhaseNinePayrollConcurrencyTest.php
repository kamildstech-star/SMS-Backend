<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Payroll\PayrollAccess;
use App\Domain\Payroll\PayrollCatalog;
use App\Domain\Payroll\PayrollRuns;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PhaseNinePayrollConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Payroll finalization contention requires isolated MySQL connections.');
        }
        $this->migrateDisposableInstance();
    }

    public function test_concurrent_authorized_approvers_create_only_one_final_obligation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2028-04-30T08:00:00Z'));
        $school = AccessCatalog::initialize();
        $children = [];
        try {
            $maker = $this->actor($school, 'p9-race-maker', [PayrollAccess::CONFIGURE, PayrollAccess::PREPARE]);
            $first = $this->actor($school, 'p9-race-first', [PayrollAccess::APPROVE]);
            $second = $this->actor($school, 'p9-race-second', [PayrollAccess::APPROVE]);
            $staff = StudentData::insert('staff', $school->id, ['employee_no' => 'P9-RACE', 'name' => 'Fictional contention staff']);
            app(PayrollCatalog::class)->storeStructure($maker, ['staff_id' => $staff, 'starts_on' => '2028-04-01', 'base_paisa' => 5000000, 'items' => []]);
            $runs = app(PayrollRuns::class);
            $draft = $runs->generate($maker, ['staff_id' => $staff, 'month' => '2028-04'])['data'];
            $submitted = $runs->transition($maker, $draft['id'], 'submit', ['expected_version' => $draft['version']]);

            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach ([$first, $second] as $reviewer) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-nine-payroll-worker.php'),
                    (string) $reviewer->id, (string) $submitted['id'], (string) $submitted['version']],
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
            $this->assertEqualsCanonicalizing(['200:'.$submitted['id'].':'.($submitted['version'] + 1), '409:conflict'], $responses);
            $this->assertDatabaseCount('payroll_runs', 1);
            $this->assertDatabaseCount('payroll_amount_revisions', 1);
            $this->assertDatabaseCount('payroll_payment_records', 0);
            $this->assertSame(1, StudentData::scoped('audit_logs', $school->id)->where('action', 'payroll.finalize')->count());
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
            foreach (['payroll_payment_records', 'payroll_returns', 'payroll_amount_revisions', 'payroll_runs',
                'payroll_structure_items', 'payroll_structures', 'payroll_components'] as $table) {
                // Only this test's synthetic fixtures, in the TestCase-verified disposable schema.
                StudentData::scoped($table, $school->id)->delete();
            }
            $this->travelBack();
        }
    }

    private function actor(School $school, string $name, array $permissions): User
    {
        $role = $school->roles()->create(['slug' => $name, 'name' => 'Fictional '.$name, 'is_system' => false]);
        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $permission], ['label' => $permission]));
        }
        $actor = $school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@phase9.example.test',
            'password' => 'Synthetic concurrency passphrase only!', 'is_active' => true]);
        $actor->roles()->attach($role);

        return $actor->refresh();
    }
}
