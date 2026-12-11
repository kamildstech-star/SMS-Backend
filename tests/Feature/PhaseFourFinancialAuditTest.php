<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseFourFinancialAuditTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private const PASSWORD = 'Synthetic Audit Office 42!';

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2027-09-20 08:00:00', 'UTC'));
        $this->school = AccessCatalog::initialize();
    }

    public function test_exact_mandatory_case_4200_payable_3200_after_cash_and_zero_after_bank_with_no_rebilling(): void
    {
        $this->login($this->actor('admin', Role::ADMINISTRATOR));
        $year = $this->created('/academics/years', ['code' => 'AUD-2027', 'name' => 'Audit year',
            'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01']);
        $class = $this->created('/academics/classes', ['code' => 'AUD-C', 'name' => 'Audit grade']);
        $offering = $this->created('/academics/year-classes', ['year_id' => $year, 'class_id' => $class]);
        $section = $this->created('/academics/sections', ['year_id' => $year, 'year_class_id' => $offering,
            'code' => 'AUD-S', 'name' => 'Audit section']);
        $student = $this->created('/students', ['name' => 'Synthetic mandatory audit learner', 'date_of_birth' => '2015-06-07']);
        $annual = $this->postJson(self::API."/students/{$student}/enrollments", [
            'year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section, 'starts_on' => '2027-08-01',
        ])->assertCreated()->json('data.enrollments.0.id');

        $tuition = $this->created('/fee-heads', ['code' => 'TUITION', 'name' => 'Tuition']);
        $transport = $this->created('/fee-heads', ['code' => 'TRANSPORT', 'name' => 'Transport']);
        $scope = ['year_id' => $year, 'year_class_id' => $offering, 'late_fee_paisa' => 0];
        $this->created('/fee-structures', [
            'name' => 'Previous month fixture', 'starts_on' => '2027-08-01',
            'items' => [['fee_head_id' => $tuition, 'amount_paisa' => 50_000]],
        ] + $scope);
        $previous = $this->issue($year, '2027-08', 50_000);
        $this->created('/fee-structures', [
            'name' => 'Tuition and transport', 'starts_on' => '2027-09-01',
            'items' => [['fee_head_id' => $tuition, 'amount_paisa' => 300_000], ['fee_head_id' => $transport, 'amount_paisa' => 100_000]],
        ] + $scope);
        $this->created('/fee-concessions', [
            'enrollment_id' => $annual, 'starts_on' => '2027-09-01', 'ends_on' => '2027-10-01',
            'amount_paisa' => 30_000, 'reason' => 'Fictional fixed discount',
        ]);
        $current = $this->issue($year, '2027-09', 370_000);
        $month = $this->getJson(self::API."/fee-invoices/{$current}")->assertOk()
            ->assertJsonPath('data.base_paisa', 400_000)->assertJsonPath('data.discount_paisa', 30_000)
            ->assertJsonPath('data.issued_paisa', 370_000)->assertJsonPath('data.balance_paisa', 370_000)->json('data.items');
        $this->assertSame([300_000, 100_000, -30_000], array_column($month, 'amount_paisa'));
        $this->getJson(self::API."/fees/ledger?student_id={$student}")->assertOk()
            ->assertJsonPath('data.issued_paisa', 420_000)->assertJsonPath('data.net_paid_paisa', 0)->assertJsonPath('data.balance_paisa', 420_000);
        $this->getJson(self::API."/fees/defaulters?year_id={$year}")->assertOk()->assertJsonPath('meta.total', 2);
        $this->get(self::API."/fee-invoices/{$current}/challan")->assertOk()
            ->assertSee('PKR 3,700.00')->assertSee('PKR 500.00')->assertSee('PKR 4,200.00');
        foreach (['pdf', 'challan/pdf'] as $suffix) {
            $pdf = $this->get(self::API."/fee-invoices/{$current}/{$suffix}")->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());
            $this->assertStringContainsString('no-store', (string) $pdf->headers->get('Cache-Control'));
        }

        $shift = $this->created('/fees/shifts', ['opening_paisa' => 0]);
        $cash = ['method' => 'cash', 'student_id' => $student, 'amount_paisa' => 100_000, 'client_key' => (string) Str::uuid(),
            'allocations' => [['invoice_id' => $previous, 'amount_paisa' => 50_000], ['invoice_id' => $current, 'amount_paisa' => 50_000]]];
        // A self-consistent header isn't proof of collection; the immutable ledger must support it.
        DB::table('fee_invoices')->where('id', $current)->update(['net_paid_paisa' => 1, 'balance_paisa' => 369_999]);
        $this->postJson(self::API.'/fee-payments', $cash)->assertConflict();
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseCount('fee_payment_allocations', 0);
        DB::table('fee_invoices')->where('id', $current)->update(['net_paid_paisa' => 0, 'balance_paisa' => 370_000]);

        $cashPost = $this->postJson(self::API.'/fee-payments', $cash)->assertCreated()->assertJsonPath('data.shift_id', $shift)->json('data');
        $this->postJson(self::API.'/fee-payments', $cash)->assertOk()->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.receipt_no', $cashPost['receipt_no']);
        $this->assertDatabaseHas('fee_invoices', ['id' => $previous, 'issued_paisa' => 50_000, 'net_paid_paisa' => 50_000, 'balance_paisa' => 0]);
        $this->assertDatabaseHas('fee_invoices', ['id' => $current, 'issued_paisa' => 370_000, 'net_paid_paisa' => 50_000, 'balance_paisa' => 320_000]);
        $this->getJson(self::API."/fees/ledger?student_id={$student}")->assertOk()
            ->assertJsonPath('data.net_paid_paisa', 100_000)->assertJsonPath('data.balance_paisa', 320_000);
        $this->getJson(self::API."/fees/defaulters?year_id={$year}")->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $current)->assertJsonPath('data.0.balance_paisa', 320_000);

        $bank = ['method' => 'bank', 'student_id' => $student, 'amount_paisa' => 320_000,
            'bank_channel' => 'Synthetic confirmed channel', 'bank_reference' => 'AUDIT-4200-BANK', 'confirmed' => true,
            'client_key' => (string) Str::uuid(), 'allocations' => [['invoice_id' => $current, 'amount_paisa' => 320_000]]];
        $this->postJson(self::API.'/fee-payments', array_replace($bank, ['amount_paisa' => 320_001,
            'allocations' => [['invoice_id' => $current, 'amount_paisa' => 320_001]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $this->assertDatabaseCount('fee_payments', 1);
        $bankPost = $this->postJson(self::API.'/fee-payments', $bank)->assertCreated()->assertJsonPath('data.amount_paisa', 320_000)->json('data');
        $this->assertNotSame($cashPost['receipt_no'], $bankPost['receipt_no']);
        $this->postJson(self::API.'/fee-payments', array_replace($bank, ['client_key' => (string) Str::uuid()]))->assertConflict();
        $this->assertDatabaseCount('fee_receipts', 2);
        $this->assertDatabaseCount('fee_payment_allocations', 3);
        $this->assertDatabaseHas('fee_invoices', ['id' => $current, 'issued_paisa' => 370_000, 'net_paid_paisa' => 370_000, 'balance_paisa' => 0]);
        $this->getJson(self::API."/fees/ledger?student_id={$student}")->assertOk()
            ->assertJsonPath('data.issued_paisa', 420_000)->assertJsonPath('data.net_paid_paisa', 420_000)->assertJsonPath('data.balance_paisa', 0);
        $this->getJson(self::API."/fees/defaulters?year_id={$year}")->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::API.'/fees/collections?date=2027-09-20')->assertOk()
            ->assertJsonPath('data.gross_paisa', 420_000)->assertJsonPath('data.net_paisa', 420_000)
            ->assertJsonPath('data.refunded_paisa', 0)->assertJsonPath('data.corrected_paisa', 0)
            ->assertJsonPath('data.by_method.0.method', 'bank')->assertJsonPath('data.by_method.0.gross_paisa', 320_000)
            ->assertJsonPath('data.by_method.1.method', 'cash')->assertJsonPath('data.by_method.1.gross_paisa', 100_000);
        $this->postJson(self::API."/fees/shifts/{$shift}/close", ['counted_paisa' => 100_000])->assertOk()
            ->assertJsonPath('data.expected_paisa', 100_000)->assertJsonPath('data.variance_paisa', 0);
        $this->postJson(self::API.'/fee-invoices/generate', $this->period($year, '2027-09') + ['mode' => 'issue'])
            ->assertOk()->assertJsonPath('data.invoice_ids.0', $current)->assertJsonPath('data.replayed', true);
        $this->assertDatabaseCount('fee_invoices', 2);

        // Verify the engine, not just API calls, rejects duplicate receipt references and invoice allocations.
        $this->assertRejected(fn () => DB::table('fee_receipts')->where('payment_id', $bankPost['id'])
            ->update(['receipt_no' => $cashPost['receipt_no']]));
        $priorLine = (array) DB::table('fee_payment_allocations')->where('payment_id', $cashPost['id'])->first();
        unset($priorLine['id']);
        $this->assertRejected(fn () => DB::table('fee_payment_allocations')->insert($priorLine));
        $this->assertSame(420_000, (int) DB::table('fee_payment_allocations')->sum('amount_paisa'));
    }

    public function test_teacher_parent_student_and_reception_roles_are_denied_finance_api_reads_and_writes(): void
    {
        $this->getJson(self::API.'/fees/options')->assertUnauthorized();
        $this->postJson(self::API.'/fee-payments', [])->assertUnauthorized();
        foreach (['teacher', 'parent', 'student', 'receptionist'] as $role) {
            $this->login($this->actor($role, $role));
            foreach (['/fees/options', '/fees/dashboard', '/fee-invoices', '/fee-payments', '/fee-refunds',
                '/fee-invoices/1/challan', '/fee-invoices/1/challan/pdf', '/fee-invoices/1/pdf', '/fee-payments/1/receipt',
                '/fee-payments/1/receipt/pdf', '/fees/collections', '/fees/defaulters'] as $route) {
                $this->getJson(self::API.$route)->assertForbidden();
            }
            foreach (['/fee-heads', '/fee-structures', '/fee-assignments', '/fee-concessions', '/fee-invoices/generate',
                '/fee-invoices/1/late-fee', '/fee-payments', '/fee-payments/1/reverse', '/fee-refunds',
                '/fee-refunds/1/approve', '/fee-refunds/1/settle', '/fee-adjustments', '/fees/shifts'] as $route) {
                $this->postJson(self::API.$route, [])->assertForbidden();
            }
        }
        $this->assertDatabaseCount('fee_periods', 0);
        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseCount('fee_refunds', 0);
    }

    private function issue(int $year, string $month, int $expect): int
    {
        $payload = $this->period($year, $month);
        $preview = $this->postJson(self::API.'/fee-invoices/generate', $payload + ['mode' => 'preview'])
            ->assertOk()->assertJsonPath('data.eligible_count', 1)->assertJsonPath('data.total_paisa', $expect)->json('data.preview_token');

        return $this->postJson(self::API.'/fee-invoices/generate', $payload + ['mode' => 'issue', 'preview_token' => $preview])
            ->assertCreated()->assertJsonPath('data.total_paisa', $expect)->json('data.invoice_ids.0');
    }

    private function period(int $year, string $month): array
    {
        return ['year_id' => $year, 'month' => $month, 'cutoff_on' => $month.'-01', 'due_on' => $month.'-10'];
    }

    private function created(string $route, array $data): int
    {
        return $this->postJson(self::API.$route, $data)->assertCreated()->json('data.id');
    }

    private function actor(string $name, string $slug): User
    {
        $user = $this->school->users()->create([
            'name' => 'Synthetic '.$name, 'email' => "$name@phase4-audit.example.test", 'password' => self::PASSWORD, 'is_active' => true,
        ])->refresh();
        $user->roles()->attach($this->school->roles()->where('slug', $slug)->firstOrFail());

        return $user;
    }

    private function login(User $actor): void
    {
        if (auth('web')->check()) {
            $this->postJson('/logout')->assertNoContent();
        }
        $this->postJson('/login', ['email' => $actor->email, 'password' => self::PASSWORD])->assertNoContent()
            ->assertSessionHas(Sessions::EPOCH_KEY);
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected the database to reject an invalid ledger link.');
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode());
        }
    }
}
