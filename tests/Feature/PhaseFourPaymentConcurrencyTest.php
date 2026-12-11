<?php

namespace Tests\Feature;

use App\Domain\Academics\AcademicCatalog;
use App\Domain\Academics\AcademicResource;
use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PhaseFourPaymentConcurrencyTest extends TestCase
{
    use DatabaseMigrations {
        runDatabaseMigrations as private migrateDisposableInstance;
    }

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('This test requires two independent connections to a disposable MySQL database.');
        }
        $this->migrateDisposableInstance();
    }

    public static function settlementCases(): array
    {
        return [
            'matching monthly issue retries create one invoice' => ['issue'],
            'matching payment retries return the same receipt' => ['retry'],
            'two distinct payments cannot both spend the same balance' => ['compete'],
        ];
    }

    #[DataProvider('settlementCases')]
    public function test_parallel_monthly_issue_and_bank_recording_preserve_unique_entries_and_balance(string $operation): void
    {
        $school = AccessCatalog::initialize();
        $key = 'base64:'.base64_encode(random_bytes(32));
        config(['app.key' => $key, 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $actor = $school->users()->create([
            'name' => 'Synthetic Finance Operator', 'email' => 'concurrent-fees@example.test',
            'password' => 'Synthetic concurrency setup 2025!', 'is_active' => true,
        ])->refresh();
        $actor->roles()->attach($school->roles()->where('slug', Role::ADMINISTRATOR)->value('id'));
        $actor->refresh();
        $this->withHeader('Origin', 'http://127.0.0.1:5173')
            ->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');

        $catalog = app(AcademicCatalog::class);
        $year = $catalog->save($actor, AcademicResource::Years, null, [
            'code' => 'BILLRACE', 'name' => 'Synthetic billing year', 'starts_on' => '2025-08-01', 'ends_on' => '2026-08-01',
        ])['id'];
        $class = $catalog->save($actor, AcademicResource::Classes, null, ['code' => 'C2', 'name' => 'Synthetic Grade 2'])['id'];
        $offering = $catalog->save($actor, AcademicResource::YearClasses, null, ['year_id' => $year, 'class_id' => $class])['id'];
        $section = $catalog->save($actor, AcademicResource::Sections, null, [
            'year_id' => $year, 'year_class_id' => $offering, 'code' => 'A', 'name' => 'Synthetic section',
        ])['id'];
        $student = $this->postJson('/api/v1/students', ['name' => 'Synthetic billing pupil', 'date_of_birth' => '2016-08-10'])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/students/{$student}/enrollments", [
            'year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section, 'starts_on' => '2025-08-01',
        ])->assertCreated();
        $head = $this->postJson('/api/v1/fee-heads', ['code' => 'CLASS', 'name' => 'Synthetic fee'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/fee-structures', [
            'year_id' => $year, 'year_class_id' => $offering, 'starts_on' => '2025-08-01', 'late_fee_paisa' => 0,
            'name' => 'Synthetic concurrent bill', 'items' => [['fee_head_id' => $head, 'amount_paisa' => 100000]],
        ])->assertCreated();
        $batch = ['year_id' => $year, 'month' => '2025-09', 'cutoff_on' => '2025-09-01', 'due_on' => '2025-09-10'];
        $preview = $this->postJson('/api/v1/fee-invoices/generate', $batch + ['mode' => 'preview'])->assertSuccessful()->json('data.preview_token');
        $issue = $batch + ['mode' => 'issue', 'preview_token' => $preview];
        if ($operation === 'issue') {
            [$first, $second] = [$issue, $issue];
        } else {
            $this->postJson('/api/v1/fee-invoices/generate', $issue)->assertSuccessful();
            $invoice = (int) DB::table('fee_invoices')->where('student_id', $student)->value('id');
            $this->assertGreaterThan(0, $invoice);

            $first = ['student_id' => $student, 'amount_paisa' => 80000, 'method' => 'bank', 'confirmed' => true,
                'bank_channel' => 'Synthetic office bank', 'bank_reference' => 'FIXTURE-1234567',
                'allocations' => [['invoice_id' => $invoice, 'amount_paisa' => 80000]], 'client_key' => (string) Str::uuid()];
            $second = $operation === 'retry' ? $first : array_replace($first,
                ['bank_reference' => 'FIXTURE-7654321', 'client_key' => (string) Str::uuid()]);
        }
        $children = [];
        try {
            DB::beginTransaction();
            $school->newQuery()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            foreach ([$first, $second] as $input) {
                $pipes = [];
                $child = proc_open([PHP_BINARY, base_path('tests/Support/phase-four-finance-worker.php'), (string) $actor->id,
                    base64_encode(json_encode($input, JSON_THROW_ON_ERROR)), $operation === 'issue' ? 'issue' : 'payment'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(),
                    array_replace(getenv(), ['APP_KEY' => $key]));
                $this->assertIsResource($child);
                stream_set_timeout($pipes[1], 15);
                $children[] = [$child, $pipes];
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
            $responses = array_map(fn (array $child) => trim((string) fgets($child[1][1])), $children);
            sort($responses);
            $this->assertMatchesRegularExpression('/^200:[1-9][0-9]*$/', $responses[0]);
            if ($operation !== 'compete') {
                $this->assertSame($responses[0], $responses[1]);
            } else {
                $this->assertMatchesRegularExpression('/^(409|422):/', $responses[1]);
            }
            $this->assertDatabaseCount('fee_invoices', 1);
            if ($operation === 'issue') {
                $this->assertDatabaseCount('fee_periods', 1);
                $this->assertDatabaseCount('fee_invoice_items', 1);
                $this->assertDatabaseHas('fee_invoices', ['student_id' => $student, 'issued_paisa' => 100000, 'balance_paisa' => 100000]);
            } else {
                $this->assertDatabaseCount('fee_payments', 1);
                $this->assertDatabaseCount('fee_payment_allocations', 1);
                $this->assertDatabaseCount('fee_receipts', 1);
                $this->assertDatabaseHas('fee_invoices', ['id' => $invoice, 'net_paid_paisa' => 80000, 'balance_paisa' => 20000]);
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
