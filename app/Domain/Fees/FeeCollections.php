<?php

namespace App\Domain\Fees;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FeeCollections
{
    private const PAYMENTS = 'fee_payments';

    private const INVOICES = 'fee_invoices';

    private const ADJUSTMENTS = 'fee_adjustments';

    private const REFUNDS = 'fee_refunds';

    private const REVERSALS = 'fee_reversals';

    public function __construct(
        private readonly AccessAdministration $access,
        private readonly FeeCashierShifts $shifts,
    ) {}

    public function payments(User $actor, array $filter): array
    {
        FeeAccess::require($actor, 'fees.view');
        $query = $this->paymentQuery($actor->school_id)
            ->when(isset($filter['student_id']), fn (Builder $q) => $q->where('fee_payments.student_id', $filter['student_id']))
            ->when(isset($filter['date']), fn (Builder $q) => $q->where('fee_payments.business_date', $filter['date']))
            ->when(isset($filter['method']), fn (Builder $q) => $q->where('fee_payments.method', $filter['method']))
            ->orderByDesc('fee_payments.id');

        return StudentData::page($query, $filter, fn (array $rows) => array_map(fn (object $row) => $this->projectPayment($row, $actor), $rows));
    }

    public function payment(User $actor, int $id): array
    {
        FeeAccess::require($actor, 'fees.view');
        $school = $actor->school_id;
        $row = $this->paymentQuery($school)->where('fee_payments.id', $id)->first();
        abort_unless($row, 404, 'Payment not found in this school.');

        $allocations = FeeCollectionData::table('fee_payment_allocations', $school)
            ->join('fee_invoices', function ($join): void {
                $join->on('fee_invoices.id', '=', 'fee_payment_allocations.invoice_id')
                    ->on('fee_invoices.school_id', '=', 'fee_payment_allocations.school_id');
            })
            ->where('fee_payment_allocations.payment_id', $id)
            ->select('fee_payment_allocations.id', 'fee_payment_allocations.invoice_id', 'fee_invoices.invoice_no', 'fee_payment_allocations.amount_paisa')
            ->selectSub(DB::table('fee_allocation_reversals')->selectRaw('COALESCE(SUM(amount_paisa), 0)')
                ->whereColumn('fee_allocation_reversals.school_id', 'fee_payment_allocations.school_id')
                ->whereColumn('fee_allocation_reversals.allocation_id', 'fee_payment_allocations.id'), 'reversed_paisa')
            ->orderBy('fee_payment_allocations.id')->get();
        $reversals = FeeCollectionData::table(self::REVERSALS, $school)->where('payment_id', $id)
            ->orderBy('id')->get();

        return $this->projectPayment($row, $actor) + [
            'allocations' => $allocations->map(fn (object $line) => FeeCollectionData::project($line, [
                'id', 'invoice_id', 'invoice_no', 'amount_paisa', 'reversed_paisa',
            ]))->all(),
            'reversals' => $reversals->map($this->projectReversal(...))->all(),
        ];
    }

    public function postPayment(User $actor, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.collect');
        $data = StudentData::validate($input, [
            'student_id' => StudentData::id(),
            'amount_paisa' => FeeCollectionData::money(),
            'method' => ['required', 'in:cash,bank'],
            'bank_channel' => ['nullable', 'string', 'max:50', 'regex:/\A[A-Za-z0-9 ._\-]+\z/D'],
            'bank_reference' => ['nullable', 'string', 'max:80', 'regex:/\A[A-Za-z0-9 ._\/\-]+\z/D'],
            'confirmed' => ['sometimes', 'boolean'],
            'allocations' => ['required', 'array', 'list', 'min:1', 'max:25'],
            'allocations.*' => ['required', 'array:invoice_id,amount_paisa'],
            'allocations.*.invoice_id' => ['required', 'integer', 'min:1', 'distinct'],
            'allocations.*.amount_paisa' => FeeCollectionData::money(),
            'client_key' => FeeCollectionData::key(),
        ]);
        $method = $data['method'];
        $amount = (int) $data['amount_paisa'];
        $studentId = (int) $data['student_id'];
        $bankChannel = $bankReference = null;
        if ($method === 'bank') {
            FeeAccess::require($actor, 'fees.bank.record');
            StudentData::require((bool) ($data['confirmed'] ?? false), 'confirmed', 'Confirm the transfer was independently verified.');
            $bankChannel = FeeCollectionData::bankChannel($data['bank_channel'] ?? '');
            $bankReference = FeeCollectionData::reference($data['bank_reference'] ?? '');
            StudentData::require($bankChannel !== '', 'bank_channel', 'Enter the verified bank or deposit channel.');
            StudentData::require($bankReference !== '', 'bank_reference', 'Enter the verified bank reference.');
        } else {
            StudentData::require(empty($data['bank_channel']) && empty($data['bank_reference']) && empty($data['confirmed']),
                'method', 'Remove bank verification data before recording cash.');
        }

        $allocations = [];
        foreach ($data['allocations'] as $line) {
            $invoice = (int) $line['invoice_id'];
            StudentData::require(! isset($allocations[$invoice]), 'allocations', 'Allocate to each invoice at most once.');
            $allocations[$invoice] = (int) $line['amount_paisa'];
        }
        StudentData::require(array_sum($allocations) === $amount, 'allocations', 'Allocate exactly the amount received; unallocated credit is not supported.');
        ksort($allocations, SORT_NUMERIC);
        $key = strtolower($data['client_key']);

        return $this->access->write($actor, function (School $school, User $current) use (
            $key, $studentId, $method, $bankChannel, $bankReference, $amount, $allocations
        ) {
            FeeAccess::require($current, 'fees.view', 'fees.collect');
            if ($method === 'bank') {
                FeeAccess::require($current, 'fees.bank.record');
            }
            $hash = FeeCollectionData::hash([$current->id, $studentId, $method, $bankChannel, $bankReference, $amount, $allocations]);
            $existing = FeeCollectionData::saved(self::PAYMENTS, $school->id, $key, $hash);
            if ($existing) {
                return $this->payment($current, (int) $existing->id) + ['replayed' => true];
            }
            if ($method === 'bank') {
                $used = FeeCollectionData::table(self::PAYMENTS, $school->id)->where('bank_channel', $bankChannel)
                    ->where('bank_reference', $bankReference)->exists();
                abort_if($used, 409, 'This verified bank reference has already been recorded.');
            }

            $student = StudentData::find('students', $school->id, $studentId);
            $invoices = FeeCollectionData::table(self::INVOICES, $school->id)->where('student_id', $studentId)
                ->whereIn('id', array_keys($allocations))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            StudentData::require($invoices->count() === count($allocations), 'allocations', 'Choose invoices belonging to this student and school.');
            foreach ($allocations as $invoice => $line) {
                $this->checkBalance($invoices[$invoice]);
                StudentData::require($line <= (int) $invoices[$invoice]->balance_paisa, 'allocations',
                    'A selected invoice has a smaller current outstanding balance. Refresh and allocate again.');
            }

            $date = StudentData::today($school);
            $shift = $method === 'cash' ? $this->shifts->requireOpen($school, $current, $date) : null;
            $id = FeeCollectionData::insert(self::PAYMENTS, $school->id, [
                'student_id' => $studentId, 'amount_paisa' => $amount, 'method' => $method, 'currency' => 'PKR',
                'bank_channel' => $bankChannel, 'bank_reference' => $bankReference, 'shift_id' => $shift, 'business_date' => $date,
                'created_by' => $current->id, 'client_key' => $key, 'request_hash' => $hash,
            ]);
            foreach ($allocations as $invoice => $line) {
                FeeCollectionData::insert('fee_payment_allocations', $school->id, [
                    'payment_id' => $id, 'student_id' => $studentId, 'invoice_id' => $invoice, 'amount_paisa' => $line,
                ]);
                $this->moveInvoice($school->id, $invoices[$invoice], $line);
            }
            FeeCollectionData::insert('fee_receipts', $school->id, [
                'payment_id' => $id, 'receipt_no' => StudentData::reference($school, 'fee_receipt', 'RCP-'),
                'school_name' => $school->name, 'student_name' => $student->name, 'admission_no' => $student->admission_no,
            ]);
            Audit::record($school->id, $current->id, 'fees.payment_recorded', self::PAYMENTS, $id, ['method' => $method, 'invoice_count' => count($allocations)]);

            return $this->payment($current, $id) + ['replayed' => false];
        });
    }

    public function adjustments(User $actor, array $filter): array
    {
        FeeAccess::require($actor, 'fees.view');
        $query = FeeCollectionData::table(self::ADJUSTMENTS, $actor->school_id)
            ->when(isset($filter['invoice_id']), fn (Builder $q) => $q->where('invoice_id', $filter['invoice_id']))
            ->orderByDesc('id');

        return StudentData::page($query, $filter, fn (array $rows) => array_map($this->projectAdjustment(...), $rows));
    }

    public function adjust(User $actor, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.adjust');
        $data = StudentData::validate($input, [
            'invoice_id' => StudentData::id(),
            'amount_paisa' => FeeCollectionData::money(-FeeCollectionData::MAX_PAISA),
            'reason' => ['required', 'string', 'max:500'],
            'client_key' => FeeCollectionData::key(),
        ]);
        $amount = (int) $data['amount_paisa'];
        StudentData::require($amount !== 0, 'amount_paisa', 'An adjustment must change the invoice total.');
        $key = strtolower($data['client_key']);

        return $this->access->write($actor, function (School $school, User $current) use ($data, $amount, $key) {
            FeeAccess::require($current, 'fees.view', 'fees.adjust');
            $hash = FeeCollectionData::hash([$current->id, $data['invoice_id'], $amount, $data['reason']]);
            $previous = FeeCollectionData::saved(self::ADJUSTMENTS, $school->id, $key, $hash);
            if ($previous) {
                return $this->projectAdjustment($previous) + ['replayed' => true];
            }
            $invoice = StudentData::find(self::INVOICES, $school->id, $data['invoice_id']);
            $this->checkBalance($invoice);
            StudentData::require((int) $invoice->balance_paisa + $amount >= 0, 'amount_paisa',
                'This reduction would leave the invoice below its net collected amount. Reverse or refund the appropriate payment first.');
            StudentData::require((int) $invoice->balance_paisa + (int) $invoice->net_paid_paisa + $amount <= FeeCollectionData::MAX_PAISA,
                'amount_paisa', 'The adjusted payable exceeds the allowed maximum.');
            $id = FeeCollectionData::insert(self::ADJUSTMENTS, $school->id, [
                'kind' => 'manual', 'invoice_id' => $data['invoice_id'], 'amount_paisa' => $amount, 'reason' => $data['reason'],
                'client_key' => $key, 'request_hash' => $hash, 'created_by' => $current->id,
            ]);
            $this->moveInvoice($school->id, $invoice, 0, $amount);
            Audit::record($school->id, $current->id, 'fees.invoice_adjusted', self::INVOICES, $data['invoice_id'], ['adjustment_id' => $id]);

            return $this->projectAdjustment(StudentData::find(self::ADJUSTMENTS, $school->id, $id)) + ['replayed' => false];
        });
    }

    public function reverse(User $actor, int $paymentId, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.reverse');
        $data = StudentData::validate($input, ['reason' => ['required', 'string', 'max:500'], 'client_key' => FeeCollectionData::key()]);
        $key = strtolower($data['client_key']);

        return $this->access->write($actor, function (School $school, User $current) use ($paymentId, $data, $key) {
            FeeAccess::require($current, 'fees.view', 'fees.reverse');
            $hash = FeeCollectionData::hash([$current->id, 'correction', $paymentId, $data['reason']]);
            $existing = FeeCollectionData::saved(self::REVERSALS, $school->id, $key, $hash);
            if ($existing) {
                return $this->projectReversal($existing) + ['replayed' => true];
            }
            $payment = StudentData::find(self::PAYMENTS, $school->id, $paymentId);
            abort_if($this->pending($school->id, $paymentId) > 0, 409, 'Resolve the pending refund before reversing this payment.');
            $remaining = $this->remaining($school->id, $payment);
            abort_unless($remaining > 0, 409, 'This payment has no unreversed funds.');

            return $this->writeReversal($school, $current, $payment, 'correction', $remaining, $data['reason'], $key, $hash)
                + ['replayed' => false];
        });
    }

    public function refunds(User $actor, array $filter): array
    {
        FeeAccess::require($actor, 'fees.view');
        $query = $this->refundQuery($actor->school_id)
            ->when(isset($filter['payment_id']), fn (Builder $q) => $q->where('fee_refunds.payment_id', $filter['payment_id']))
            ->when(isset($filter['status']), fn (Builder $q) => $q->where('fee_refunds.status', $filter['status']))
            ->orderByDesc('fee_refunds.id');

        return StudentData::page($query, $filter, fn (array $rows) => array_map($this->projectRefund(...), $rows));
    }

    public function requestRefund(User $actor, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.refunds.request');
        $data = StudentData::validate($input, [
            'payment_id' => StudentData::id(), 'amount_paisa' => FeeCollectionData::money(),
            'reason' => ['required', 'string', 'max:500'], 'client_key' => FeeCollectionData::key(),
        ]);
        $amount = (int) $data['amount_paisa'];
        $key = strtolower($data['client_key']);

        return $this->access->write($actor, function (School $school, User $current) use ($data, $amount, $key) {
            FeeAccess::require($current, 'fees.view', 'fees.refunds.request');
            $paymentId = $data['payment_id'];
            $hash = FeeCollectionData::hash([$current->id, $paymentId, $amount, $data['reason']]);
            $existing = FeeCollectionData::saved(self::REFUNDS, $school->id, $key, $hash);
            if ($existing) {
                return $this->refund($school->id, (int) $existing->id) + ['replayed' => true];
            }
            $payment = StudentData::find(self::PAYMENTS, $school->id, $paymentId);
            $available = $this->remaining($school->id, $payment) - $this->pending($school->id, $paymentId);
            StudentData::require($amount <= $available, 'amount_paisa',
                'The requested refund exceeds funds remaining after existing refunds and reservations.');
            $id = FeeCollectionData::insert(self::REFUNDS, $school->id, [
                'payment_id' => $paymentId, 'amount_paisa' => $amount, 'reason' => $data['reason'], 'status' => 'requested',
                'requested_by' => $current->id, 'client_key' => $key, 'request_hash' => $hash,
            ]);
            Audit::record($school->id, $current->id, 'fees.refund_requested', self::REFUNDS, $id, ['payment_id' => $paymentId]);

            return $this->refund($school->id, $id) + ['replayed' => false];
        });
    }

    public function reviewRefund(User $actor, int $id, string $action, array $input): array
    {
        abort_unless(in_array($action, ['approve', 'reject'], true), 404);
        FeeAccess::require($actor, 'fees.view', 'fees.refunds.approve');
        $data = StudentData::validate($input, [
            'reason' => [$action === 'reject' ? 'required' : 'nullable', 'string', 'max:500'],
        ]);
        $reason = $data['reason'] ?? null;

        return $this->access->write($actor, function (School $school, User $current) use ($id, $action, $reason) {
            FeeAccess::require($current, 'fees.view', 'fees.refunds.approve');
            $refund = StudentData::find(self::REFUNDS, $school->id, $id);
            abort_if((int) $refund->requested_by === (int) $current->id, 403, 'A different authorized user must review this refund.');
            $target = $action === 'approve' ? 'approved' : 'rejected';
            $replayStatus = $target === 'approved' && $refund->status === 'settled' ? 'approved' : $refund->status;
            if ($replayStatus === $target && (int) $refund->reviewed_by === (int) $current->id && $refund->decision_reason === $reason) {
                return $this->refund($school->id, $id) + ['replayed' => true];
            }
            abort_unless($refund->status === 'requested', 409, 'Only a requested refund can be reviewed.');
            if ($target === 'approved') {
                $payment = StudentData::find(self::PAYMENTS, $school->id, (int) $refund->payment_id);
                abort_unless($this->remaining($school->id, $payment) >= $this->pending($school->id, (int) $payment->id),
                    409, 'Refund reservations exceed the remaining original payment.');
            }
            FeeCollectionData::table(self::REFUNDS, $school->id)->where('id', $id)->update([
                'status' => $target, 'approved_by' => $target === 'approved' ? $current->id : null,
                'reviewed_by' => $current->id, 'decision_reason' => $reason, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record($school->id, $current->id, 'fees.refund_'.$target, self::REFUNDS, $id);

            return $this->refund($school->id, $id) + ['replayed' => false];
        });
    }

    public function settleRefund(User $actor, int $id, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.refunds.settle');
        $data = StudentData::validate($input, [
            'settlement_reference' => ['required', 'string', 'max:80', 'regex:/\A[A-Za-z0-9 ._\/\-]+\z/D'],
            'client_key' => FeeCollectionData::key(),
        ]);
        $evidence = FeeCollectionData::reference($data['settlement_reference']);
        StudentData::require($evidence !== '', 'settlement_reference', 'Record the evidence reference for the confirmed outflow.');
        $key = strtolower($data['client_key']);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $evidence, $key) {
            FeeAccess::require($current, 'fees.view', 'fees.refunds.settle');
            $hash = FeeCollectionData::hash([$current->id, 'refund', $id, $evidence]);
            $prior = FeeCollectionData::saved(self::REVERSALS, $school->id, $key, $hash);
            if ($prior) {
                return $this->refund($school->id, $id) + ['replayed' => true];
            }
            $refund = StudentData::find(self::REFUNDS, $school->id, $id);
            abort_unless($refund->status === 'approved', 409, 'Only an approved, unsettled refund can be marked settled.');
            abort_if(FeeCollectionData::table(self::REFUNDS, $school->id)->where('settlement_reference', $evidence)->exists(),
                409, 'This settlement evidence was already recorded.');
            $payment = StudentData::find(self::PAYMENTS, $school->id, (int) $refund->payment_id);
            $amount = (int) $refund->amount_paisa;
            abort_unless($this->remaining($school->id, $payment) >= $amount, 409, 'The original payment no longer has sufficient unreversed funds.');
            $this->writeReversal($school, $current, $payment, 'refund', $amount, $refund->reason, $key, $hash, $id);
            FeeCollectionData::table(self::REFUNDS, $school->id)->where('id', $id)->update([
                'status' => 'settled', 'settlement_reference' => $evidence, 'settled_by' => $current->id,
                'settled_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record($school->id, $current->id, 'fees.refund_settled', self::REFUNDS, $id);

            return $this->refund($school->id, $id) + ['replayed' => false];
        });
    }

    private function writeReversal(
        School $school,
        User $actor,
        object $payment,
        string $kind,
        int $amount,
        string $reason,
        string $key,
        string $hash,
        ?int $refund = null,
    ): array {
        $schoolId = $school->id;
        $paymentId = (int) $payment->id;
        abort_unless($payment->currency === 'PKR', 409, 'Phase 4 can only record PKR.');
        $date = StudentData::today($school);
        $shift = $payment->method === 'cash' ? $this->shifts->requireOpen($school, $actor, $date, $amount) : null;
        $allocations = FeeCollectionData::table('fee_payment_allocations', $schoolId)->where('payment_id', $paymentId)
            ->orderBy('invoice_id')->orderBy('id')->get();
        $left = $amount;
        $unwinds = [];
        foreach ($allocations as $allocation) {
            if ($left === 0) {
                break;
            }
            $already = (int) FeeCollectionData::table('fee_allocation_reversals', $schoolId)
                ->where('allocation_id', $allocation->id)->sum('amount_paisa');
            $available = (int) $allocation->amount_paisa - $already;
            abort_if($available < 0, 409, 'The original allocation ledger requires review.');
            $portion = min($available, $left);
            if ($portion > 0) {
                $invoice = StudentData::find(self::INVOICES, $schoolId, (int) $allocation->invoice_id);
                abort_unless((int) $invoice->student_id === (int) $payment->student_id, 409, 'The original allocation scope requires review.');
                $this->checkBalance($invoice);
                abort_unless((int) $invoice->net_paid_paisa >= $portion, 409, 'The original invoice ledger requires review.');
                $unwinds[] = [$allocation, $invoice, $portion];
                $left -= $portion;
            }
        }
        abort_unless($left === 0, 409, 'The original allocation ledger does not cover the requested reversal.');

        $id = FeeCollectionData::insert(self::REVERSALS, $schoolId, [
            'payment_id' => $paymentId, 'refund_id' => $refund, 'kind' => $kind, 'amount_paisa' => $amount,
            'reason' => $reason, 'business_date' => $date, 'shift_id' => $shift, 'created_by' => $actor->id,
            'client_key' => $key, 'request_hash' => $hash,
        ]);
        foreach ($unwinds as [$allocation, $invoice, $portion]) {
            FeeCollectionData::insert('fee_allocation_reversals', $schoolId, [
                'payment_id' => $paymentId, 'reversal_id' => $id, 'allocation_id' => $allocation->id, 'amount_paisa' => $portion,
            ]);
            $this->moveInvoice($schoolId, $invoice, -$portion);
        }
        Audit::record($schoolId, $actor->id, 'fees.payment_reversed', self::PAYMENTS, $paymentId, [
            'reversal_id' => $id, 'kind' => $kind,
        ]);

        return $this->projectReversal(StudentData::find(self::REVERSALS, $schoolId, $id));
    }

    private function pending(int $school, int $payment): int
    {
        return (int) FeeCollectionData::table(self::REFUNDS, $school)->where('payment_id', $payment)
            ->whereIn('status', ['requested', 'approved'])->sum('amount_paisa');
    }

    private function remaining(int $school, object $payment): int
    {
        return (int) $payment->amount_paisa
            - (int) FeeCollectionData::table(self::REVERSALS, $school)->where('payment_id', $payment->id)->sum('amount_paisa');
    }

    private function checkBalance(object $invoice): void
    {
        $net = (int) $invoice->net_paid_paisa;
        $out = (int) $invoice->balance_paisa;
        $payable = (int) $invoice->issued_paisa + (int) $invoice->adjustments_paisa;
        abort_unless($invoice->currency === 'PKR' && $net >= 0 && $out >= 0 && $net + $out === $payable,
            409, 'This invoice balance requires review before posting.');
    }

    private function moveInvoice(int $school, object $invoice, int $paymentDelta = 0, int $adjustmentDelta = 0): void
    {
        $this->checkBalance($invoice);
        $paid = (int) $invoice->net_paid_paisa + $paymentDelta;
        $adjusted = (int) $invoice->adjustments_paisa + $adjustmentDelta;
        $balance = (int) $invoice->issued_paisa + $adjusted - $paid;
        abort_if($paid < 0 || $balance < 0, 409, 'The change would exceed the available invoice balance.');
        FeeCollectionData::table(self::INVOICES, $school)->where('id', $invoice->id)->update([
            'net_paid_paisa' => $paid, 'balance_paisa' => $balance, 'adjustments_paisa' => $adjusted, 'updated_at' => now(),
        ]);
    }

    private function paymentQuery(int $school): Builder
    {
        return FeeCollectionData::table(self::PAYMENTS, $school)
            ->join('fee_receipts', function ($join): void {
                $join->on('fee_receipts.school_id', '=', 'fee_payments.school_id')->on('fee_receipts.payment_id', '=', 'fee_payments.id');
            })
            ->select('fee_payments.*', 'fee_receipts.receipt_no', 'fee_receipts.student_name', 'fee_receipts.admission_no')
            ->selectSub(DB::table(self::REVERSALS)->selectRaw('COALESCE(SUM(amount_paisa), 0)')
                ->whereColumn('fee_reversals.school_id', 'fee_payments.school_id')
                ->whereColumn('fee_reversals.payment_id', 'fee_payments.id'), 'reversed_paisa');
    }

    private function projectPayment(object $row, User $actor): array
    {
        $fields = [
            'id', 'student_id', 'student_name', 'admission_no', 'amount_paisa', 'currency', 'method', 'reversed_paisa',
            'shift_id', 'business_date', 'created_by', 'created_at', 'receipt_no',
        ];
        if ($actor->allows('fees.bank.record') || $actor->allows('fees.reconcile')) {
            $fields = [...$fields, 'bank_channel', 'bank_reference'];
        }

        return FeeCollectionData::project($row, $fields) + ['remaining_paisa' => (int) $row->amount_paisa - (int) $row->reversed_paisa];
    }

    private function projectAdjustment(object $row): array
    {
        return FeeCollectionData::project($row, ['id', 'invoice_id', 'kind', 'amount_paisa', 'reason', 'created_by', 'created_at']);
    }

    private function projectReversal(object $row): array
    {
        return FeeCollectionData::project($row, ['id', 'payment_id', 'refund_id', 'kind', 'amount_paisa', 'reason', 'business_date',
            'shift_id', 'created_by', 'created_at']);
    }

    private function refundQuery(int $school): Builder
    {
        return FeeCollectionData::table(self::REFUNDS, $school)
            ->join('fee_payments', function ($join): void {
                $join->on('fee_payments.school_id', '=', 'fee_refunds.school_id')->on('fee_payments.id', '=', 'fee_refunds.payment_id');
            })
            ->join('fee_receipts', function ($join): void {
                $join->on('fee_receipts.school_id', '=', 'fee_refunds.school_id')->on('fee_receipts.payment_id', '=', 'fee_refunds.payment_id');
            })
            ->leftJoin('fee_reversals', function ($join): void {
                $join->on('fee_reversals.school_id', '=', 'fee_refunds.school_id')->on('fee_reversals.refund_id', '=', 'fee_refunds.id');
            })
            ->select('fee_refunds.*', 'fee_payments.method', 'fee_payments.student_id', 'fee_receipts.student_name', 'fee_receipts.receipt_no',
                'fee_reversals.id as reversal_id');
    }

    private function refund(int $school, int $id): array
    {
        $refund = $this->refundQuery($school)->where('fee_refunds.id', $id)->first();
        abort_unless($refund, 404, 'Refund not found in this school.');

        return $this->projectRefund($refund);
    }

    private function projectRefund(object $row): array
    {
        return FeeCollectionData::project($row, [
            'id', 'payment_id', 'student_id', 'student_name', 'receipt_no', 'method', 'amount_paisa', 'status', 'reason',
            'decision_reason', 'requested_by', 'approved_by', 'reviewed_by', 'settled_by', 'settlement_reference', 'reversal_id',
            'reviewed_at', 'settled_at', 'created_at',
        ]);
    }
}
