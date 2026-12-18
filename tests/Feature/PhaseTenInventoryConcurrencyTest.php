<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Inventory\InventoryAccess;
use App\Domain\Inventory\InventoryCatalog;
use App\Domain\Inventory\InventoryLedger;
use App\Domain\Students\StudentData;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseTenInventoryConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Inventory contention uses separate connections to a disposable MySQL schema.');
        }
        $this->migrateDisposableInstance();
    }

    public function test_two_concurrent_issues_cannot_both_deplete_the_same_stock(): void
    {
        $school = AccessCatalog::initialize();
        $children = [];
        try {
            $operator = $school->users()->create(['name' => 'Fictional inventory controller', 'email' => 'inventory-race@example.test',
                'password' => 'Fictional competition fixture only!', 'is_active' => true])->refresh();
            $operator->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
            $item = app(InventoryCatalog::class)->save($operator, 'items', null, ['code' => 'RACE', 'name' => 'Fictional scarce stock', 'unit' => 'Box'])['id'];
            app(InventoryLedger::class)->move($operator, $item, ['kind' => 'receipt', 'quantity' => 7,
                'reason' => 'Fictional starting stock', 'request_key' => (string) Str::uuid()]);

            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach (['Synthetic first issue', 'Synthetic second issue'] as $reason) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/phase-ten-inventory-worker.php'),
                    (string) $operator->id, (string) $item, $reason, (string) Str::uuid()],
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
            $this->assertDatabaseCount(InventoryAccess::STOCK, 2);
            $this->assertSame(1, InventoryAccess::balance($school->id, $item));
            $this->assertSame(1, DB::table('audit_logs')->where('action', 'inventory.stock.issue')->count());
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
            // The base migration deliberately refuses rollback with history. Remove only
            // the synthetic fixture from the TestCase-verified disposable schema.
            foreach ([InventoryAccess::STOCK, InventoryAccess::ITEMS] as $table) {
                StudentData::scoped($table, $school->id)->delete();
            }
        }
    }
}
