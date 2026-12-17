<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Domain\Payroll\PayrollAccess;
use App\Domain\Payroll\PayrollLedger;
use App\Domain\Students\StudentData;
use App\Models\Permission;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseNinePayrollLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/payroll';

    private School $school;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'sanctum.stateful' => ['127.0.0.1:5173']]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2028-04-30T08:00:00Z'));
        $this->school = AccessCatalog::initialize();
    }

    public function test_prior_advance_is_recovered_once_and_split_cash_does_not_double_count_payroll_expense(): void
    {
        $maker = $this->actor('ledger-maker', [PayrollAccess::CONFIGURE, PayrollAccess::PREPARE, PayrollLedger::VIEW,
            PayrollLedger::ADVANCE_RECORD, PayrollLedger::ADJUSTMENT_REQUEST, PayrollLedger::ADJUSTMENT_APPROVE, PayrollAccess::RECORD_PAYMENT, PayrollAccess::PAYSLIP_VIEW]);
        $checker = $this->actor('ledger-reviewer', [PayrollAccess::APPROVE, PayrollLedger::VIEW, PayrollLedger::ADJUSTMENT_APPROVE]);
        $foreignSchool = School::query()->create(['code' => 'OTHER-LEDGER', 'name' => 'Fictional unrelated school']);
        $outsider = $this->actor('ledger-outsider', [PayrollLedger::VIEW, PayrollLedger::ADJUSTMENT_APPROVE, PayrollAccess::RECORD_PAYMENT], $foreignSchool);
        $staff = $this->staff('LEDGER-A');
        $other = $this->staff('LEDGER-B');
        $run = $this->finalized($staff, $maker, $checker, 5300000);
        $otherRun = $this->finalized($other, $maker, $checker, 100000);
        $url = self::API.'/runs/'.$run['id'];

        $this->sign($maker);
        $advance = ['staff_id' => $staff, 'amount_paisa' => 500000, 'disbursed_on' => '2028-03-20',
            'reference' => 'DEMO-ADV-001', 'idempotency_key' => (string) Str::uuid()];
        $advanceId = $this->postJson(self::API.'/advances', $advance)->assertCreated()
            ->assertJsonPath('data.outstanding_paisa', 500000)->json('data.id');
        $this->postJson(self::API.'/advances', $advance)->assertOk()->assertJsonPath('data.id', $advanceId);
        $this->postJson(self::API.'/advances', array_replace($advance, ['amount_paisa' => 400000]))->assertConflict();
        $this->postJson(self::API.'/advances', array_replace($advance, ['idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('reference');

        $legacy = ['paid_on' => '2028-04-30', 'reference' => 'demo-adv-001', 'expected_version' => $run['version']];
        $this->postJson($url.'/record-payment', $legacy)
            ->assertUnprocessable()->assertJsonValidationErrors('reference');

        $payload = ['kind' => 'advance_recovery', 'amount_paisa' => 500000, 'advance_id' => $advanceId,
            'reason' => 'Fictional approved recovery for payroll month', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson(self::API.'/runs/'.$otherRun['id'].'/adjustments', $payload)->assertNotFound();
        $adjustmentId = $this->postJson($url.'/adjustments', $payload)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson($url.'/adjustments', $payload)->assertOk()->assertJsonPath('data.id', $adjustmentId);
        $this->assertTrue(PayrollLedger::usesExtendedSettlement($this->school->id, $run['id']));
        $packet = ['amount_paisa' => 3000000, 'paid_on' => '2028-04-30', 'reference' => 'DEMO-APR-A',
            'idempotency_key' => (string) Str::uuid()];
        $this->postJson($url.'/settlements', $packet)->assertConflict();
        $this->postJson($url.'/record-payment', array_replace($legacy, ['reference' => 'FICT-PENDING-LEGACY']))->assertConflict();
        $decision = self::API.'/adjustments/'.$adjustmentId.'/decision';
        $approval = ['decision' => 'approve', 'reason' => 'Fictional independent reconciliation check'];
        $this->postJson($decision, $approval)->assertForbidden();

        $this->sign($outsider);
        $this->getJson($url.'/ledger')->assertNotFound();
        $this->postJson($url.'/settlements', $packet)->assertNotFound();
        $this->postJson($decision, $approval)->assertNotFound();
        $this->getJson(self::API.'/advances?staff_id='.$staff)->assertNotFound();

        $this->sign($checker);
        $this->postJson($decision, $approval)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson($decision, $approval)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson($decision, array_replace($approval, ['decision' => 'reject']))->assertConflict();
        $this->getJson($url.'/ledger')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.adjusted_expense_paisa', 5300000)->assertJsonPath('data.advance_recovered_paisa', 500000)
            ->assertJsonPath('data.outstanding_paisa', 4800000)->assertJsonPath('data.cash_paid_paisa', 0);
        $this->getJson(self::API.'/advances?staff_id='.$staff)->assertOk()->assertJsonPath('data.0.outstanding_paisa', 0);
        $this->postJson($url.'/settlements', $packet)->assertForbidden();

        $this->sign($maker);
        $this->postJson($url.'/settlements', array_replace($packet, ['reference' => $advance['reference']]))
            ->assertUnprocessable()->assertJsonValidationErrors('reference');
        $payment = $this->postJson($url.'/settlements', $packet)->assertCreated()->json('data.id');
        $this->postJson($url.'/settlements', $packet)->assertOk()->assertJsonPath('data.id', $payment);
        $this->postJson($url.'/settlements', array_replace($packet, ['amount_paisa' => 100000]))->assertConflict();
        $this->postJson($url.'/settlements', array_replace($packet,
            ['amount_paisa' => 1800001, 'reference' => 'DEMO-APR-B', 'idempotency_key' => (string) Str::uuid()]))->assertConflict();
        $this->postJson($url.'/settlements', array_replace($packet,
            ['amount_paisa' => 1800000, 'reference' => 'DEMO-APR-B', 'idempotency_key' => (string) Str::uuid()]))->assertCreated();
        $this->getJson($url.'/ledger')->assertOk()->assertJsonPath('data.original_expense_paisa', 5300000)
            ->assertJsonPath('data.cash_paid_paisa', 4800000)->assertJsonPath('data.outstanding_paisa', 0)->assertJsonPath('data.credit_paisa', 0)
            ->assertJsonCount(2, 'data.settlements')->assertJsonCount(1, 'data.adjustments');
        $this->getJson(self::API.'/ledger?month=2028-04&staff_id='.$staff)->assertOk()->assertJsonPath('data.run_count', 1)
            ->assertJsonPath('data.adjusted_expense_paisa', 5300000)->assertJsonPath('data.salary_cash_paid_in_month_paisa', 4800000)
            ->assertJsonPath('data.advance_recovered_in_month_paisa', 500000)->assertJsonPath('data.advance_disbursed_in_month_paisa', 0);
        $this->getJson(self::API.'/ledger?month=2028-03&staff_id='.$staff)->assertOk()->assertJsonPath('data.run_count', 0)
            ->assertJsonPath('data.adjusted_expense_paisa', 0)->assertJsonPath('data.advance_disbursed_in_month_paisa', 500000);
        $this->assertDatabaseHas('payroll_amount_revisions', ['run_id' => $run['id'], 'net_paisa' => 5300000, 'revision' => 1]);
        $this->assertDatabaseCount('payroll_advances', 1);
        $this->assertDatabaseCount('payroll_adjustment_decisions', 1);
        $this->assertDatabaseCount('payroll_settlements', 2);
        $pdf = $this->get($url.'/payslip')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertDatabaseCount('payroll_payment_records', 0);
    }

    public function test_existing_legacy_cash_stays_once_after_corrections_and_credit_is_not_spent(): void
    {
        $maker = $this->actor('correct-maker', [PayrollAccess::CONFIGURE, PayrollAccess::PREPARE, PayrollLedger::VIEW,
            PayrollLedger::ADJUSTMENT_REQUEST, PayrollAccess::RECORD_PAYMENT]);
        $reviewer = $this->actor('correct-reviewer', [PayrollAccess::APPROVE, PayrollLedger::VIEW, PayrollLedger::ADJUSTMENT_APPROVE]);
        $staff = $this->staff('CORRECT-A');
        $run = $this->finalized($staff, $maker, $reviewer, 5300000);
        $url = self::API.'/runs/'.$run['id'];

        $this->sign($maker);
        $legacy = ['paid_on' => '2028-04-30', 'reference' => 'DEMO-LEGACY', 'expected_version' => $run['version']];
        $this->postJson($url.'/record-payment', $legacy)->assertOk();
        $increase = ['kind' => 'increase', 'amount_paisa' => 200000, 'reason' => 'Fictional salary correction',
            'idempotency_key' => (string) Str::uuid()];
        $plus = $this->postJson($url.'/adjustments', $increase)->assertCreated()->json('data.id');
        $noChange = $this->postJson($url.'/adjustments', array_replace($increase,
            ['amount_paisa' => 400000, 'idempotency_key' => (string) Str::uuid()]))->assertCreated()->json('data.id');

        $this->sign($reviewer);
        $this->postJson(self::API.'/adjustments/'.$plus.'/decision', ['decision' => 'approve', 'reason' => 'Fictional review passed'])->assertOk();
        $this->postJson(self::API.'/adjustments/'.$noChange.'/decision', ['decision' => 'reject', 'reason' => 'Fictional review rejected'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->getJson($url.'/ledger')->assertOk()->assertJsonPath('data.adjusted_expense_paisa', 5500000)
            ->assertJsonPath('data.legacy_cash_paid_paisa', 5300000)->assertJsonPath('data.outstanding_paisa', 200000);
        $this->travelTo(CarbonImmutable::parse('2028-05-02T08:00:00Z'));
        $this->sign($maker);
        $settlement = ['amount_paisa' => 200000, 'paid_on' => '2028-05-02', 'reference' => 'DEMO-LEGACY',
            'idempotency_key' => (string) Str::uuid()];
        $this->postJson($url.'/settlements', $settlement)->assertUnprocessable()->assertJsonValidationErrors('reference');
        $this->postJson($url.'/settlements', array_replace($settlement, ['reference' => 'DEMO-CORRECT-NEW']))->assertCreated();
        $minus = $this->postJson($url.'/adjustments', ['kind' => 'decrease', 'amount_paisa' => 400000,
            'reason' => 'Fictional downward adjustment', 'idempotency_key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        $this->sign($reviewer);
        $this->postJson(self::API.'/adjustments/'.$minus.'/decision', ['decision' => 'approve', 'reason' => 'Fictional review passed'])->assertOk();
        $this->getJson($url.'/ledger')->assertOk()->assertJsonPath('data.original_expense_paisa', 5300000)
            ->assertJsonPath('data.adjusted_expense_paisa', 5100000)->assertJsonPath('data.cash_paid_paisa', 5500000)
            ->assertJsonPath('data.credit_paisa', 400000)->assertJsonPath('data.outstanding_paisa', 0);
        $this->getJson(self::API.'/ledger?month=2028-04')->assertOk()->assertJsonPath('data.adjusted_expense_paisa', 5100000)
            ->assertJsonPath('data.salary_cash_paid_in_month_paisa', 5300000);
        $this->getJson(self::API.'/ledger?month=2028-05')->assertOk()->assertJsonPath('data.adjusted_expense_paisa', 0)
            ->assertJsonPath('data.salary_cash_paid_in_month_paisa', 200000);
        $this->assertDatabaseHas('payroll_payment_records', ['run_id' => $run['id'], 'reference' => 'DEMO-LEGACY']);
        $this->assertDatabaseHas('payroll_amount_revisions', ['run_id' => $run['id'], 'net_paisa' => 5300000]);
        $this->assertDatabaseCount('payroll_payment_records', 1);
        $this->assertDatabaseCount('payroll_settlements', 1);

        $this->sign($maker);
        $this->postJson($url.'/settlements', array_replace($settlement, ['amount_paisa' => 1, 'reference' => 'DEMO-CREDIT-BLOCKED',
            'idempotency_key' => (string) Str::uuid()]))->assertConflict();
    }

    private function finalized(int $staff, User $maker, User $checker, int $base): array
    {
        $this->sign($maker);
        $this->postJson(self::API.'/structures', ['staff_id' => $staff, 'starts_on' => '2028-04-01', 'base_paisa' => $base, 'items' => []])->assertCreated();
        $draft = $this->postJson(self::API.'/runs', ['staff_id' => $staff, 'month' => '2028-04'])->assertCreated()->json('data');
        $url = self::API.'/runs/'.$draft['id'];
        $sent = $this->postJson($url.'/submit', ['expected_version' => $draft['version']])->assertOk()->json('data');
        $this->sign($checker);

        return $this->postJson($url.'/finalize', ['expected_version' => $sent['version']])->assertOk()->json('data');
    }

    private function staff(string $employee, ?int $userId = null): int
    {
        return StudentData::insert('staff', $this->school->id, ['employee_no' => $employee, 'name' => 'Fictional staff '.$employee, 'user_id' => $userId]);
    }

    private function actor(string $name, array $permissions, ?School $school = null): User
    {
        $school ??= $this->school;
        $role = $school->roles()->create(['slug' => $name, 'name' => 'Fictional '.$name, 'is_system' => false]);
        foreach ($permissions as $permission) {
            $role->permissions()->attach(Permission::query()->firstOrCreate(['name' => $permission], ['label' => $permission]));
        }
        $actor = $school->users()->create(['name' => 'Fictional '.$name, 'email' => $name.'@phase9-ledger.example.test',
            'password' => 'Synthetic test passphrase only!', 'is_active' => true]);
        $actor->roles()->attach($role);

        return $actor;
    }

    private function sign(User $actor): void
    {
        $this->flushSession();
        $actor->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $actor->session_epoch])->actingAs($actor, 'web');
    }
}
