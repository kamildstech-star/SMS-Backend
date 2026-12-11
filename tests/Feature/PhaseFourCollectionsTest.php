<?php

namespace Tests\Feature;

use App\Domain\Access\AccessCatalog;
use App\Domain\Access\Sessions;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PhaseFourCollectionsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1';

    private School $school;

    private User $admin;

    private int $student;

    private int $invoice;

    private int $secondInvoice;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'sms.frontend_url' => 'http://127.0.0.1:5173',
            'sanctum.stateful' => ['127.0.0.1:5173'],
        ]);
        $this->withHeader('Origin', 'http://127.0.0.1:5173');
        $this->travelTo(CarbonImmutable::parse('2027-09-20 05:30:00+00:00'));
        $this->school = AccessCatalog::initialize();
        $this->admin = $this->makeActor('Collector', [], true);
        $this->signIn($this->admin);
        $this->student = $this->makeStudent($this->school, 'Synthetic Child', 'ADM-42');
        $this->invoice = $this->makeInvoice($this->school, $this->student, '2027-08', 300000);
        $this->secondInvoice = $this->makeInvoice($this->school, $this->student, '2027-09', 200000);
    }

    public function test_cash_payment_replays_across_order_and_balances_and_preserves_immutable_receipt(): void
    {
        $payload = [
            'student_id' => $this->student, 'amount_paisa' => 100000, 'method' => 'cash', 'client_key' => $this->key(),
            'allocations' => [
                ['invoice_id' => $this->invoice, 'amount_paisa' => 60000],
                ['invoice_id' => $this->secondInvoice, 'amount_paisa' => 40000],
            ],
        ];
        $path = self::API.'/fee-payments';
        $this->postJson($path, $payload)->assertConflict();
        $this->assertDatabaseCount('fee_payments', 0);
        $shift = $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => 2500])->assertCreated()->json('data.id');

        $payment = $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.amount_paisa', 100000)
            ->assertJsonPath('data.receipt_no', 'RCP-000001')->assertJsonPath('data.shift_id', $shift)
            ->assertJsonPath('data.student_name', 'Synthetic Child')->assertJsonMissingPath('data.request_hash')->json('data.id');
        DB::table('students')->where('id', $this->student)->update(['name' => 'Synthetic Renamed']);
        $retry = array_replace($payload, ['allocations' => array_reverse($payload['allocations'])]);
        $this->postJson($path, $retry)->assertOk()->assertJsonPath('data.id', $payment)->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.receipt_no', 'RCP-000001')->assertJsonPath('data.student_name', 'Synthetic Child');
        $changed = array_replace($payload, ['amount_paisa' => 101000, 'allocations' => [
            $payload['allocations'][0], ['invoice_id' => $this->secondInvoice, 'amount_paisa' => 41000],
        ]]);
        $this->postJson($path, $changed)->assertConflict();
        $this->postJson($path, array_replace($payload, ['client_key' => $this->key(), 'amount_paisa' => 100001]))
            ->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $this->postJson($path, $this->paymentInput('cash', $this->invoice, 240001))->assertUnprocessable()
            ->assertJsonValidationErrors('allocations');

        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'net_paid_paisa' => 60000, 'balance_paisa' => 240000, 'issued_paisa' => 300000]);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->secondInvoice, 'net_paid_paisa' => 40000, 'balance_paisa' => 160000]);
        $this->assertDatabaseCount('fee_payments', 1);
        $this->assertDatabaseCount('fee_receipts', 1);
        $this->assertDatabaseCount('fee_payment_allocations', 2);
        $this->getJson(self::API.'/fees/shifts?own=1&status=open')->assertOk()
            ->assertJsonPath('data.0.expected_paisa', 102500)->assertJsonPath('data.0.cash_collected_paisa', 100000);
    }

    public function test_bank_verification_is_independent_and_duplicate_refs_and_other_student_invoices_do_not_post(): void
    {
        $path = self::API.'/fee-payments';
        $payload = $this->paymentInput('bank', $this->invoice, 100000);
        $cashier = $this->makeActor('Cashier', ['fees.view', 'fees.collect']);
        $this->signIn($cashier);
        $this->postJson($path, $payload)->assertForbidden();
        $this->signIn($this->admin);

        $this->postJson($path, array_replace($payload, ['confirmed' => false]))->assertUnprocessable()
            ->assertJsonValidationErrors('confirmed');
        $this->postJson($path, array_replace($payload, ['bank_reference' => '']))->assertUnprocessable()
            ->assertJsonValidationErrors('bank_reference');
        $student2 = $this->makeStudent($this->school, 'Other synthetic child', 'ADM-43');
        $otherInvoice = $this->makeInvoice($this->school, $student2, '2027-09', 50000);
        $this->postJson($path, $this->paymentInput('bank', $otherInvoice, 50000))->assertUnprocessable()
            ->assertJsonValidationErrors('allocations');

        $id = $this->postJson($path, $payload)->assertCreated()->assertJsonPath('data.shift_id', null)
            ->assertJsonPath('data.bank_channel', 'FIXTURE BANK')->assertJsonPath('data.bank_reference', 'SYN-001')->json('data.id');
        $this->postJson($path, array_replace($payload, ['client_key' => $this->key(), 'bank_channel' => 'FIXTURE bank',
            'bank_reference' => 'SYN-001']))->assertConflict();
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'balance_paisa' => 200000]);
        $this->assertDatabaseCount('fee_payments', 1);
        $audit = DB::table('audit_logs')->where('action', 'fees.payment_recorded')->where('subject_id', $id)->value('context');
        $this->assertStringNotContainsString('SYN-001', $audit);

        $this->signIn($cashier);
        $this->getJson($path.'/'.$id)->assertOk()->assertJsonMissingPath('data.bank_reference')->assertJsonMissingPath('data.client_key');
        $otherSchool = School::query()->create(['name' => 'Second fixture school', 'code' => 'second-fixture-school']);
        $reader = $this->makeActor('Second-reader', ['fees.view'], school: $otherSchool);
        $this->signIn($reader);
        $this->getJson($path.'/'.$id)->assertNotFound();
        $this->getJson($path)->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_refund_reserves_funds_separates_approval_and_settlement_then_remaining_correction_is_auditable(): void
    {
        $paymentPath = self::API.'/fee-payments';
        $refundPath = self::API.'/fee-refunds';
        $payment = $this->postJson($paymentPath, $this->paymentInput('bank', $this->invoice, 100000))->assertCreated()->json('data.id');
        $adjustment = ['invoice_id' => $this->invoice, 'amount_paisa' => -200001, 'reason' => 'Fictional fee waiver', 'client_key' => $this->key()];
        $this->postJson(self::API.'/fee-adjustments', $adjustment)->assertUnprocessable()->assertJsonValidationErrors('amount_paisa');
        $adjustment['amount_paisa'] = -20000;
        $this->postJson(self::API.'/fee-adjustments', $adjustment)->assertCreated();
        $this->postJson(self::API.'/fee-adjustments', $adjustment)->assertOk()->assertJsonPath('data.replayed', true);
        $this->postJson(self::API.'/fee-adjustments', array_replace($adjustment, ['amount_paisa' => -25000]))->assertConflict();

        $payload = ['payment_id' => $payment, 'amount_paisa' => 25000, 'reason' => 'Fictional claim', 'client_key' => $this->key()];
        $refund = $this->postJson($refundPath, $payload)->assertCreated()->assertJsonPath('data.status', 'requested')->json('data.id');
        $this->postJson($refundPath, $payload)->assertOk()->assertJsonPath('data.id', $refund);
        $this->postJson($refundPath, array_replace($payload, ['amount_paisa' => 75001, 'client_key' => $this->key()]))
            ->assertUnprocessable()->assertJsonValidationErrors('amount_paisa');
        $this->postJson($refundPath.'/'.$refund.'/approve')->assertForbidden();
        $evidence = ['settlement_reference' => 'Fixture-Out-1', 'client_key' => $this->key()];
        $this->postJson($refundPath.'/'.$refund.'/settle', $evidence)->assertConflict();
        $this->postJson($paymentPath.'/'.$payment.'/reverse', ['reason' => 'Fictional correction', 'client_key' => $this->key()])->assertConflict();

        $reviewer = $this->makeActor('Reviewer', ['fees.view', 'fees.refunds.approve']);
        $this->signIn($reviewer);
        $this->postJson($refundPath.'/'.$refund.'/approve')->assertOk()->assertJsonPath('data.status', 'approved');
        $this->postJson($refundPath.'/'.$refund.'/approve')->assertOk()->assertJsonPath('data.replayed', true);
        $this->postJson($refundPath.'/'.$refund.'/settle', $evidence)->assertForbidden();
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'adjustments_paisa' => -20000, 'net_paid_paisa' => 100000, 'balance_paisa' => 180000]);
        $this->signIn($this->admin);
        $this->postJson($refundPath.'/'.$refund.'/settle', $evidence)->assertOk()->assertJsonPath('data.status', 'settled')
            ->assertJsonPath('data.settlement_reference', 'FIXTURE-OUT-1')->assertJsonPath('data.approved_by', $reviewer->id);
        $this->postJson($refundPath.'/'.$refund.'/settle', $evidence)->assertOk()->assertJsonPath('data.replayed', true);
        $this->postJson($refundPath.'/'.$refund.'/settle', array_replace($evidence, ['settlement_reference' => 'DIFFERENT']))
            ->assertConflict();
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'net_paid_paisa' => 75000, 'balance_paisa' => 205000]);
        $reversal = ['reason' => 'Fictional remaining correction', 'client_key' => $this->key()];
        $this->postJson($paymentPath.'/'.$payment.'/reverse', $reversal)->assertCreated()->assertJsonPath('data.amount_paisa', 75000);
        $this->postJson($paymentPath.'/'.$payment.'/reverse', $reversal)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'net_paid_paisa' => 0, 'balance_paisa' => 280000]);
        $this->assertDatabaseHas('fee_payments', ['id' => $payment, 'amount_paisa' => 100000]);
        $this->assertDatabaseCount('fee_allocation_reversals', 2);
        $this->assertDatabaseCount('fee_reversals', 2);
        $this->assertDatabaseCount('fee_receipts', 1);
        $this->getJson($paymentPath.'/'.$payment)->assertOk()->assertJsonPath('data.reversed_paisa', 100000)
            ->assertJsonPath('data.allocations.0.reversed_paisa', 100000);
    }

    public function test_cash_corrections_are_reconciled_on_current_shift_and_closed_snapshot_cannot_be_rewritten(): void
    {
        $base = self::API.'/fees/shifts';
        $shift = $this->postJson($base, ['opening_paisa' => 1000])->assertCreated()->json('data.id');
        $first = $this->postJson(self::API.'/fee-payments', $this->paymentInput('cash', $this->invoice, 100000))->assertCreated()->json('data.id');
        $this->postJson(self::API.'/fee-payments/'.$first.'/reverse', ['reason' => 'Fictional correction', 'client_key' => $this->key()])
            ->assertCreated()->assertJsonPath('data.shift_id', $shift);
        $this->postJson($base.'/'.$shift.'/close', ['counted_paisa' => 950])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $count = ['counted_paisa' => 950, 'reason' => 'Synthetic variance note'];
        $this->postJson($base.'/'.$shift.'/close', $count)->assertOk()->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.expected_paisa', 1000)->assertJsonPath('data.cash_collected_paisa', 100000)
            ->assertJsonPath('data.cash_corrected_paisa', 100000)->assertJsonPath('data.variance_paisa', -50);
        $this->postJson($base.'/'.$shift.'/close', $count)->assertOk()->assertJsonPath('data.counted_paisa', 950);
        $this->postJson($base.'/'.$shift.'/close', ['counted_paisa' => 1000])->assertConflict();
        $this->assertDatabaseCount('cashier_reconciliations', 1);
        $this->getJson($base.'?date=2027-09-20')->assertOk()->assertJsonPath('data.0.expected_paisa', 1000);
    }

    public function test_prior_day_shift_does_not_receive_current_day_cash(): void
    {
        $base = self::API.'/fees/shifts';
        $shift = $this->postJson($base, ['opening_paisa' => 0])->assertCreated()->json('data.id');
        $payment = $this->paymentInput('cash', $this->invoice, 100000);
        $this->postJson(self::API.'/fee-payments', $payment)->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2027-09-20 19:00:01+00:00'));
        $this->postJson(self::API.'/fee-payments', $payment)->assertOk()->assertJsonPath('data.replayed', true);
        $this->postJson(self::API.'/fee-payments', array_replace($payment, ['client_key' => $this->key()]))->assertConflict();
        $this->postJson($base, ['opening_paisa' => 0])->assertConflict();
        $this->postJson($base.'/'.$shift.'/close', ['counted_paisa' => 100000])->assertOk();
        $this->postJson($base, ['opening_paisa' => 0])->assertCreated()->assertJsonPath('data.business_date', '2027-09-21');
    }

    public function test_cash_refund_rejects_unfunded_shift_without_changing_closed_cash_or_ledger(): void
    {
        $shifts = self::API.'/fees/shifts';
        $refunds = self::API.'/fee-refunds';
        $original = $this->postJson($shifts, ['opening_paisa' => 0])->assertCreated()->json('data.id');
        $this->postJson($shifts, ['opening_paisa' => 0])->assertOk()
            ->assertJsonPath('data.id', $original)->assertJsonPath('data.replayed', true);
        $payment = $this->postJson(self::API.'/fee-payments', $this->paymentInput('cash', $this->invoice, 100000))->assertCreated()->json('data.id');
        $refund = $this->postJson($refunds, ['payment_id' => $payment, 'amount_paisa' => 25000,
            'reason' => 'Fictional cash refund', 'client_key' => $this->key()])->assertCreated()->json('data.id');
        $this->postJson($shifts.'/'.$original.'/close', ['counted_paisa' => 100000])->assertOk();
        $reviewer = $this->makeActor('CashReviewer', ['fees.view', 'fees.refunds.approve']);
        $this->signIn($reviewer);
        $this->postJson($refunds.'/'.$refund.'/approve')->assertOk();
        $this->signIn($this->admin);

        $empty = $this->postJson($shifts, ['opening_paisa' => 0])->assertCreated()->json('data.id');
        $evidence = ['settlement_reference' => 'SYNTHETIC-CASH-42', 'client_key' => $this->key()];
        $this->postJson($refunds.'/'.$refund.'/settle', $evidence)->assertConflict();
        $this->assertDatabaseCount('fee_reversals', 0);
        $this->assertDatabaseHas('fee_refunds', ['id' => $refund, 'status' => 'approved']);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'balance_paisa' => 200000]);
        $this->postJson($shifts.'/'.$empty.'/close', ['counted_paisa' => 0])->assertOk();

        $outflow = $this->postJson($shifts, ['opening_paisa' => 25000])->assertCreated()->json('data.id');
        $this->postJson($refunds.'/'.$refund.'/settle', $evidence)->assertOk()->assertJsonPath('data.status', 'settled');
        $this->assertDatabaseHas('fee_reversals', ['kind' => 'refund', 'shift_id' => $outflow, 'amount_paisa' => 25000]);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'balance_paisa' => 225000]);
        $this->assertDatabaseHas('cashier_reconciliations', [
            'shift_id' => $original, 'cash_refunded_paisa' => 0, 'counted_paisa' => 100000, 'expected_paisa' => 100000,
        ]);
        $this->getJson($shifts.'?own=1&status=open')->assertOk()
            ->assertJsonPath('data.0.cash_refunded_paisa', 25000)->assertJsonPath('data.0.expected_paisa', 0);
    }

    public function test_split_refund_reserves_and_reopens_only_the_reviewed_month(): void
    {
        $student = $this->makeStudent($this->school, 'Synthetic split learner', 'ADM-84');
        $september = $this->makeInvoice($this->school, $student, '2027-09', 100000);
        $october = $this->makeInvoice($this->school, $student, '2027-10', 100000);
        $payment = $this->postJson(self::API.'/fee-payments', [
            'student_id' => $student, 'amount_paisa' => 200000, 'method' => 'bank', 'confirmed' => true,
            'bank_channel' => 'Fixture Bank', 'bank_reference' => 'SPLIT-0042', 'client_key' => $this->key(),
            'allocations' => [
                ['invoice_id' => $september, 'amount_paisa' => 100000],
                ['invoice_id' => $october, 'amount_paisa' => 100000],
            ],
        ])->assertCreated()->assertJsonPath('data.allocations.1.month', '2027-10')
            ->assertJsonPath('data.allocations.1.refundable_paisa', 100000)->json('data');
        $sep = $payment['allocations'][0]['allocation_id'];
        $oct = $payment['allocations'][1]['allocation_id'];
        $refunds = self::API.'/fee-refunds';
        $request = ['payment_id' => $payment['id'], 'amount_paisa' => 25000,
            'reason' => 'Fictional October transport refund', 'client_key' => $this->key()];
        $this->postJson($refunds, $request)->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $selection = $request + ['allocations' => [['allocation_id' => $oct, 'amount_paisa' => 25000]]];
        $refund = $this->postJson($refunds, $selection)->assertCreated()->assertJsonPath('data.allocations.0.invoice_id', $october)
            ->assertJsonPath('data.allocations.0.month', '2027-10')->assertJsonPath('data.allocations.0.amount_paisa', 25000)
            ->assertJsonPath('data.requires_allocation_review', false)->json('data.id');
        $this->postJson($refunds, $selection)->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.id', $refund);
        $this->postJson($refunds, array_replace($selection, ['allocations' => [['allocation_id' => $sep, 'amount_paisa' => 25000]]]))
            ->assertConflict();
        $this->getJson(self::API.'/fee-payments/'.$payment['id'])->assertOk()
            ->assertJsonPath('data.allocations.0.refundable_paisa', 100000)
            ->assertJsonPath('data.allocations.1.reserved_paisa', 25000)
            ->assertJsonPath('data.allocations.1.refundable_paisa', 75000);
        $this->postJson($refunds, array_replace($selection, ['client_key' => $this->key(), 'amount_paisa' => 75001,
            'allocations' => [['allocation_id' => $oct, 'amount_paisa' => 75001]]]))->assertUnprocessable()
            ->assertJsonValidationErrors('allocations');
        $this->postJson($refunds.'/'.$refund.'/approve')->assertForbidden();
        $this->assertDatabaseCount('fee_refunds', 1);
        $this->assertDatabaseCount('fee_refund_allocations', 1);
        $this->assertDatabaseHas('fee_invoices', ['id' => $september, 'balance_paisa' => 0]);
        $this->assertDatabaseHas('fee_invoices', ['id' => $october, 'balance_paisa' => 0]);

        $reviewer = $this->makeActor('SplitReviewer', ['fees.view', 'fees.refunds.approve']);
        $this->signIn($reviewer);
        $this->getJson($refunds.'?payment_id='.$payment['id'])->assertOk()
            ->assertJsonPath('data.0.allocations.0.invoice_no', $payment['allocations'][1]['invoice_no']);
        $this->postJson($refunds.'/'.$refund.'/approve')->assertOk()->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.allocations.0.allocation_id', $oct);
        $this->signIn($this->admin);
        $settlement = ['settlement_reference' => 'Synthetic-Split-Out', 'client_key' => $this->key()];
        $this->postJson($refunds.'/'.$refund.'/settle', $settlement)->assertOk()
            ->assertJsonPath('data.status', 'settled')->assertJsonPath('data.allocations.0.invoice_id', $october);
        $this->postJson($refunds.'/'.$refund.'/settle', $settlement)->assertOk()->assertJsonPath('data.replayed', true);
        $this->assertDatabaseHas('fee_invoices', ['id' => $september, 'net_paid_paisa' => 100000, 'balance_paisa' => 0]);
        $this->assertDatabaseHas('fee_invoices', ['id' => $october, 'net_paid_paisa' => 75000, 'balance_paisa' => 25000]);
        $this->assertDatabaseCount('fee_reversals', 1);
        $this->assertDatabaseCount('fee_allocation_reversals', 1);
        $this->assertDatabaseHas('fee_allocation_reversals', ['allocation_id' => $oct, 'amount_paisa' => 25000]);
        $this->assertDatabaseHas('fee_payments', ['id' => $payment['id'], 'amount_paisa' => 200000]);
        $this->assertDatabaseCount('fee_receipts', 1);
        $this->getJson(self::API.'/fee-payments/'.$payment['id'])->assertOk()->assertJsonPath('data.remaining_paisa', 175000)
            ->assertJsonPath('data.allocations.1.reserved_paisa', 0)->assertJsonPath('data.allocations.1.refundable_paisa', 75000);
    }

    public function test_refund_selection_order_is_idempotent_and_pending_allocations_can_settle_in_either_order(): void
    {
        $payment = $this->postJson(self::API.'/fee-payments', [
            'student_id' => $this->student, 'amount_paisa' => 100000, 'method' => 'bank', 'confirmed' => true,
            'bank_channel' => 'Fixture Bank', 'bank_reference' => 'ORDER-0042', 'client_key' => $this->key(),
            'allocations' => [
                ['invoice_id' => $this->invoice, 'amount_paisa' => 50000],
                ['invoice_id' => $this->secondInvoice, 'amount_paisa' => 50000],
            ],
        ])->assertCreated()->json('data');
        [$a, $b] = array_column($payment['allocations'], 'allocation_id');
        $base = self::API.'/fee-refunds';
        $original = ['payment_id' => $payment['id'], 'reason' => 'Fictional adjustment evidence one'];
        $one = $original + ['amount_paisa' => 30000, 'client_key' => $this->key(), 'allocations' => [
            ['allocation_id' => $a, 'amount_paisa' => 10000],
            ['allocation_id' => $b, 'amount_paisa' => 20000],
        ]];
        $first = $this->postJson($base, $one)->assertCreated()->json('data.id');
        $this->postJson($base, array_replace($one, ['allocations' => array_reverse($one['allocations'])]))
            ->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.id', $first);
        $second = $this->postJson($base, $original + ['amount_paisa' => 40000, 'client_key' => $this->key(), 'allocations' => [
            ['allocation_id' => $a, 'amount_paisa' => 40000],
        ]])->assertCreated()->json('data.id');
        $this->postJson($base, $original + ['amount_paisa' => 1, 'client_key' => $this->key(), 'allocations' => [
            ['allocation_id' => $a, 'amount_paisa' => 1],
        ]])->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $this->getJson(self::API.'/fee-payments/'.$payment['id'])->assertOk()
            ->assertJsonPath('data.allocations.0.refundable_paisa', 0)->assertJsonPath('data.allocations.1.refundable_paisa', 30000);

        $reviewer = $this->makeActor('SplitOrderReviewer', ['fees.view', 'fees.refunds.approve']);
        $this->signIn($reviewer);
        foreach ([$first, $second] as $id) {
            $this->postJson($base.'/'.$id.'/approve')->assertOk()->assertJsonPath('data.status', 'approved');
        }
        $this->signIn($this->admin);
        foreach ([$second, $first] as $id) {
            $this->postJson($base.'/'.$id.'/settle', ['settlement_reference' => 'Synthetic-Order-'.$id, 'client_key' => $this->key()])
                ->assertOk()->assertJsonPath('data.status', 'settled');
        }
        $this->assertDatabaseCount('fee_refunds', 2);
        $this->assertDatabaseCount('fee_refund_allocations', 3);
        $this->assertDatabaseCount('fee_allocation_reversals', 3);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'net_paid_paisa' => 0, 'balance_paisa' => 300000]);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->secondInvoice, 'net_paid_paisa' => 30000, 'balance_paisa' => 170000]);
        $this->getJson(self::API.'/fee-payments/'.$payment['id'])->assertOk()
            ->assertJsonPath('data.remaining_paisa', 30000)->assertJsonPath('data.allocations.0.reversed_paisa', 50000)
            ->assertJsonPath('data.allocations.1.reversed_paisa', 20000);
    }

    public function test_refund_selection_db_link_cannot_retarget_to_another_receipt(): void
    {
        $cash = $this->paymentInput('cash', $this->invoice, 100000);
        $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => 0])->assertCreated();
        $first = $this->postJson(self::API.'/fee-payments', $cash)->assertCreated()->json('data');
        $other = $this->postJson(self::API.'/fee-payments', $this->paymentInput('bank', $this->secondInvoice, 100000))
            ->assertCreated()->json('data');
        $request = ['payment_id' => $first['id'], 'amount_paisa' => 25000, 'reason' => 'Fictional selection scope',
            'client_key' => $this->key()];
        $base = self::API.'/fee-refunds';
        $this->postJson($base, $request + ['allocations' => [
            ['allocation_id' => $other['allocations'][0]['allocation_id'], 'amount_paisa' => 25000],
        ]])->assertUnprocessable()->assertJsonValidationErrors('allocations');
        $refund = $this->postJson($base, $request)->assertCreated()->json('data.id');
        $this->expectException(QueryException::class);
        DB::table('fee_refund_allocations')->insert([
            'school_id' => $this->school->id, 'payment_id' => $first['id'], 'refund_id' => $refund,
            'allocation_id' => $other['allocations'][0]['allocation_id'], 'amount_paisa' => 1,
        ]);
    }

    public function test_unpinned_legacy_approval_does_not_settle_or_silently_target_an_invoice(): void
    {
        $payment = $this->postJson(self::API.'/fee-payments', $this->paymentInput('bank', $this->invoice, 100000))
            ->assertCreated()->json('data');
        $reviewer = $this->makeActor('LegacyReviewer', ['fees.view', 'fees.refunds.approve']);
        $amount = 25000;
        $reason = 'Fictional legacy request';
        $client = $this->key();
        // This is the exact pre-audit record format: no invoice selection was reviewed.
        $legacy = DB::table('fee_refunds')->insertGetId([
            'school_id' => $this->school->id, 'payment_id' => $payment['id'], 'status' => 'approved',
            'amount_paisa' => $amount, 'reason' => $reason, 'requested_by' => $this->admin->id,
            'approved_by' => $reviewer->id, 'reviewed_by' => $reviewer->id,
            'reviewed_at' => now(), 'client_key' => $client,
            'request_hash' => hash('sha256', json_encode([$this->admin->id, $payment['id'], $amount, $reason], JSON_THROW_ON_ERROR)),
        ]);

        $path = self::API.'/fee-refunds';
        $legacyInput = ['payment_id' => $payment['id'], 'amount_paisa' => $amount, 'reason' => $reason, 'client_key' => $client];
        $this->postJson($path, $legacyInput)->assertOk()->assertJsonPath('data.id', $legacy)
            ->assertJsonPath('data.replayed', true)->assertJsonPath('data.requires_allocation_review', true);
        $this->postJson($path.'/'.$legacy.'/settle', ['settlement_reference' => 'Fictional-Legacy-Out', 'client_key' => $this->key()])
            ->assertConflict();
        $recapture = array_replace($legacyInput, ['client_key' => $this->key()]) + [
            'allocations' => [['allocation_id' => $payment['allocations'][0]['allocation_id'], 'amount_paisa' => $amount]],
        ];
        $this->postJson($path, $recapture)->assertConflict();
        $this->getJson(self::API.'/fee-payments/'.$payment['id'])->assertOk()->assertJsonPath('data.legacy_refund_pending', true)
            ->assertJsonPath('data.allocations.0.refundable_paisa', 0);
        $this->assertDatabaseCount('fee_reversals', 0);
        $this->assertDatabaseCount('fee_refund_allocations', 0);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'net_paid_paisa' => 100000]);
        $this->signIn($reviewer);
        $this->postJson($path.'/'.$legacy.'/reject', ['reason' => 'No external money was sent; resubmit with selected invoices.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.approved_by', $reviewer->id)
            ->assertJsonPath('data.requires_allocation_review', false);
        $this->signIn($this->admin);
        $this->postJson($path, $recapture)->assertCreated()->assertJsonPath('data.allocations.0.invoice_id', $this->invoice);
    }

    public function test_amount_rules_reject_non_integer_json_money_without_posting_ledger_entries(): void
    {
        $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => true])->assertUnprocessable()->assertJsonValidationErrors('opening_paisa');
        $shift = $this->postJson(self::API.'/fees/shifts', ['opening_paisa' => 100])->assertCreated()->json('data.id');
        $this->json('POST', self::API.'/fees/shifts/'.$shift.'/close', ['counted_paisa' => 100.0], [], JSON_PRESERVE_ZERO_FRACTION)
            ->assertUnprocessable()->assertJsonValidationErrors('counted_paisa');
        $payload = $this->paymentInput('cash', $this->invoice, 1000);
        foreach ([true, 1000.0, '1000', 1000.25] as $invalid) {
            $this->json('POST', self::API.'/fee-payments', array_replace($payload, ['amount_paisa' => $invalid]), [], JSON_PRESERVE_ZERO_FRACTION)
                ->assertUnprocessable()->assertJsonValidationErrors('amount_paisa');
        }
        $this->postJson(self::API.'/fee-payments', array_replace($payload, ['allocations' => [
            ['invoice_id' => $this->invoice, 'amount_paisa' => 999.25],
        ]]))->assertUnprocessable()->assertJsonValidationErrors('allocations.0.amount_paisa');
        $this->postJson(self::API.'/fee-adjustments', ['invoice_id' => $this->invoice, 'amount_paisa' => true,
            'reason' => 'Fictional adjustment', 'client_key' => $this->key()])->assertUnprocessable()->assertJsonValidationErrors('amount_paisa');

        $this->assertDatabaseCount('fee_payments', 0);
        $this->assertDatabaseCount('fee_receipts', 0);
        $this->assertDatabaseCount('fee_payment_allocations', 0);
        $this->assertDatabaseCount('fee_adjustments', 0);
        $this->assertDatabaseCount('cashier_reconciliations', 0);
        $this->assertDatabaseHas('fee_invoices', ['id' => $this->invoice, 'balance_paisa' => 300000]);
    }

    private function signIn(User $user): void
    {
        if (auth('web')->check()) {
            $this->postJson('/logout')->assertNoContent();
        }
        $user->refresh();
        $this->withSession([Sessions::EPOCH_KEY => $user->session_epoch])->actingAs($user, 'web');
    }

    private function makeActor(string $label, array $grants, bool $admin = false, ?School $school = null): User
    {
        $school ??= $this->school;
        $user = $school->users()->create(['name' => 'Fixture '.$label, 'email' => strtolower($label).'@phase4-tests.example.test',
            'password' => 'Synthetic Testing Password 42!', 'is_active' => true])->refresh();
        $role = $admin ? $school->roles()->where('slug', Role::ADMINISTRATOR)->firstOrFail()
            : $school->roles()->create(['slug' => strtolower($label), 'name' => 'Fixture Role '.$label]);
        if (! $admin) {
            $role->permissions()->attach(Permission::query()->whereIn('name', $grants)->pluck('id'));
        }
        $user->roles()->attach($role);

        return $user;
    }

    private function makeStudent(School $school, string $name, string $admission): int
    {
        return DB::table('students')->insertGetId(['school_id' => $school->id, 'name' => $name, 'admission_no' => $admission,
            'identity_fingerprint' => hash('sha256', $admission), 'date_of_birth' => '2018-01-01']);
    }

    private function makeInvoice(School $school, int $student, string $month, int $amount): int
    {
        $scope = ['school_id' => $school->id];
        $year = DB::table('academic_years')->where($scope)->where('code', 'FIX')->value('id')
            ?? DB::table('academic_years')->insertGetId($scope + [
                'code' => 'FIX', 'name' => 'Fictional Year', 'starts_on' => '2027-08-01', 'ends_on' => '2028-08-01', 'status' => 'open',
            ]);
        $class = DB::table('classes')->where($scope)->where('code', 'C')->value('id')
            ?? DB::table('classes')->insertGetId($scope + ['code' => 'C', 'name' => 'Fictional Class']);
        $offering = DB::table('year_classes')->where($scope)->where('year_id', $year)->value('id')
            ?? DB::table('year_classes')->insertGetId($scope + ['year_id' => $year, 'class_id' => $class]);
        $section = DB::table('sections')->where($scope)->where('year_id', $year)->value('id')
            ?? DB::table('sections')->insertGetId($scope + [
                'year_id' => $year, 'year_class_id' => $offering, 'name' => 'Fictional Section', 'code' => 'FS',
            ]);
        $enrollment = DB::table('enrollments')->where($scope)->where('year_id', $year)->where('student_id', $student)->value('id')
            ?? DB::table('enrollments')->insertGetId($scope + ['year_id' => $year, 'student_id' => $student, 'starts_on' => '2027-08-01']);
        $period = DB::table('fee_periods')->where($scope)->where('month', $month)->value('id')
            ?? DB::table('fee_periods')->insertGetId($scope + [
                'year_id' => $year, 'month' => $month, 'cutoff_on' => $month.'-01', 'due_on' => $month.'-10', 'created_by' => $this->admin->id,
            ]);

        $invoice = DB::table('fee_invoices')->insertGetId($scope + [
            'year_id' => $year, 'year_class_id' => $offering, 'section_id' => $section, 'enrollment_id' => $enrollment,
            'student_id' => $student, 'period_id' => $period, 'invoice_no' => 'FIX-'.$student.'-'.$month, 'month' => $month,
            'cutoff_on' => $month.'-01', 'due_on' => $month.'-10', 'student_name' => 'Fictional Child',
            'admission_no' => 'ADM-'.$student, 'class_name' => 'Fictional Class', 'section_name' => 'Fictional Section',
            'school_name' => 'Fictional School', 'base_paisa' => $amount, 'issued_paisa' => $amount, 'balance_paisa' => $amount,
            'created_by' => $this->admin->id,
        ]);
        DB::table('fee_invoice_items')->insert($scope + [
            'invoice_id' => $invoice, 'position' => 1, 'label' => 'Fictional collection fixture', 'amount_paisa' => $amount,
        ]);

        return $invoice;
    }

    private function key(): string
    {
        return (string) Str::uuid();
    }

    private function paymentInput(string $method, int $invoiceId, int $amount): array
    {
        return [
            'student_id' => $this->student, 'amount_paisa' => $amount, 'method' => $method, 'client_key' => $this->key(),
            'allocations' => [['invoice_id' => $invoiceId, 'amount_paisa' => $amount]],
        ] + ($method === 'bank' ? ['bank_channel' => 'fixture  Bank', 'bank_reference' => 'syn- 001', 'confirmed' => true] : []);
    }
}
