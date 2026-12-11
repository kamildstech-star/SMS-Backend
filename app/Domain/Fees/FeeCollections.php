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

    private const ALLOCATIONS = 'fee_payment_allocations';

    private const REFUND_ALLOCATIONS = 'fee_refund_allocations';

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

        $allocations = $this->paymentAllocations($school, $id)->get();
        $needsLegacyReview = $this->legacyRefundPending($school, $id);
        $reversals = FeeCollectionData::table(self::REVERSALS, $school)->where('payment_id', $id)
            ->orderBy('id')->get();

        return $this->projectPayment($row, $actor) + [
            'allocations' => $allocations->map(function (object $line) use ($needsLegacyReview): array {
                $remaining = (int) $line->amount_paisa - (int) $line->reversed_paisa;

                return FeeCollectionData::project($line, [
                    'id', 'invoice_id', 'invoice_no', 'month', 'amount_paisa', 'reversed_paisa', 'reserved_paisa',
                ]) + [
                    'allocation_id' => (int) $line->id,
                    'remaining_paisa' => $remaining,
                    'refundable_paisa' => $needsLegacyReview ? 0 : max(0, $remaining - (int) $line->reserved_paisa),
                ];
            })->all(),
            'legacy_refund_pending' => $needsLegacyReview,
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
                FeeLedgerIntegrity::assertInvoice($school->id, $invoices[$invoice]);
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
            FeeLedgerIntegrity::assertInvoice($school->id, $invoice);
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

        return StudentData::page($query, $filter, function (array $rows) use ($actor): array {
            $lines = $this->refundLines($actor->school_id, $rows);

            return array_map(fn (object $row) => $this->projectRefund($row, $lines[$row->id] ?? []), $rows);
        });
    }

    public function requestRefund(User $actor, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.refunds.request');
        $data = StudentData::validate($input, [
            'payment_id' => StudentData::id(), 'amount_paisa' => FeeCollectionData::money(),
            'reason' => ['required', 'string', 'max:500'], 'client_key' => FeeCollectionData::key(),
            'allocations' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:25'],
            'allocations.*' => ['required', 'array:allocation_id,amount_paisa'],
            'allocations.*.allocation_id' => ['required', 'integer:strict', 'min:1', 'distinct'],
            'allocations.*.amount_paisa' => FeeCollectionData::money(),
        ]);
        $amount = (int) $data['amount_paisa'];
        $selection = [];
        foreach ($data['allocations'] ?? [] as $line) {
            $id = (int) $line['allocation_id'];
            StudentData::require(! isset($selection[$id]), 'allocations', 'Select each original allocation only once.');
            $selection[$id] = (int) $line['amount_paisa'];
        }
        StudentData::require($selection === [] || array_sum($selection) === $amount, 'allocations',
            'Selected refund allocations must add to the exact refund amount.');
        ksort($selection, SORT_NUMERIC);
        $key = strtolower($data['client_key']);

        return $this->access->write($actor, function (School $school, User $current) use ($data, $amount, $key, $selection) {
            FeeAccess::require($current, 'fees.view', 'fees.refunds.request');
            $schoolId = $school->id;
            $paymentId = $data['payment_id'];
            $inputHash = [$current->id, $paymentId, $amount, $data['reason']];
            $hash = FeeCollectionData::hash([...$inputHash, $selection]);
            $existing = FeeCollectionData::table(self::REFUNDS, $schoolId)->where('client_key', $key)->first();
            if ($existing) {
                // An exact pre-audit retry can retrieve its existing record, but cannot pin or post anything.
                $legacyRetry = $selection === [] && hash_equals((string) $existing->request_hash, FeeCollectionData::hash($inputHash));
                abort_unless($legacyRetry || hash_equals((string) $existing->request_hash, $hash), 409,
                    'This operation key was already used for a different request.');

                return $this->refund($schoolId, (int) $existing->id) + ['replayed' => true];
            }
            $payment = StudentData::find(self::PAYMENTS, $schoolId, $paymentId);
            abort_if($this->legacyRefundPending($schoolId, $paymentId), 409,
                'Review the previous refund request before requesting another refund against this payment.');
            $available = $this->remaining($schoolId, $payment) - $this->pending($schoolId, $paymentId);
            StudentData::require($amount <= $available, 'amount_paisa',
                'The requested refund exceeds funds remaining after existing refunds and reservations.');

            $original = $this->paymentAllocations($schoolId, $paymentId)->get()->keyBy('id');
            if ($selection === []) {
                StudentData::require($original->count() === 1, 'allocations',
                    'Choose which original invoice allocations this refund should reopen.');
                $selection = [(int) $original->first()->id => $amount];
            }
            foreach ($selection as $allocationId => $portion) {
                $allocation = $original->get($allocationId);
                StudentData::require($allocation !== null, 'allocations', 'Choose allocations from this original payment.');
                $capacity = (int) $allocation->amount_paisa - (int) $allocation->reversed_paisa - (int) $allocation->reserved_paisa;
                StudentData::require($portion <= $capacity, 'allocations',
                    'A selected allocation no longer has enough refundable funds after other refunds and reservations.');
                FeeLedgerIntegrity::assertInvoice($schoolId, StudentData::find(self::INVOICES, $schoolId, (int) $allocation->invoice_id));
            }
            $id = FeeCollectionData::insert(self::REFUNDS, $schoolId, [
                'payment_id' => $paymentId, 'amount_paisa' => $amount, 'reason' => $data['reason'], 'status' => 'requested',
                'requested_by' => $current->id, 'client_key' => $key, 'request_hash' => $hash,
            ]);
            foreach ($selection as $allocationId => $portion) {
                FeeCollectionData::insert(self::REFUND_ALLOCATIONS, $schoolId, [
                    'payment_id' => $paymentId, 'refund_id' => $id, 'allocation_id' => $allocationId, 'amount_paisa' => $portion,
                ]);
            }
            Audit::record($schoolId, $current->id, 'fees.refund_requested', self::REFUNDS, $id, [
                'payment_id' => $paymentId, 'allocation_count' => count($selection),
            ]);

            return $this->refund($schoolId, $id) + ['replayed' => false];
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
            // Approvals from before allocation pinning require explicit rejection and a newly reviewed request.
            $legacyApproved = $refund->status === 'approved' && $target === 'rejected'
                && ! FeeCollectionData::table(self::REFUND_ALLOCATIONS, $school->id)->where('refund_id', $id)->exists()
                && ! FeeCollectionData::table(self::REVERSALS, $school->id)->where('refund_id', $id)->exists();
            abort_unless($refund->status === 'requested' || $legacyApproved, 409, 'Only a requested refund can be reviewed.');
            if ($target === 'approved') {
                $this->verifiedSelection($school->id, $refund, checkInvoices: true);
                $payment = StudentData::find(self::PAYMENTS, $school->id, (int) $refund->payment_id);
                abort_unless($this->remaining($school->id, $payment) >= $this->pending($school->id, (int) $payment->id),
                    409, 'Refund reservations exceed the remaining original payment.');
            }
            FeeCollectionData::table(self::REFUNDS, $school->id)->where('id', $id)->update([
                'status' => $target, 'approved_by' => $target === 'approved' ? $current->id : $refund->approved_by,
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
            $selection = $this->verifiedSelection($school->id, $refund);
            $this->writeReversal($school, $current, $payment, 'refund', $amount, $refund->reason, $key, $hash, $id, $selection);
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
        array $selection = [],
    ): array {
        $schoolId = $school->id;
        $paymentId = (int) $payment->id;
        abort_unless($payment->currency === 'PKR', 409, 'Phase 4 can only record PKR.');
        $date = StudentData::today($school);
        $shift = $payment->method === 'cash' ? $this->shifts->requireOpen($school, $actor, $date, $amount) : null;
        abort_if($refund !== null && $selection === [], 409, 'This refund requires a reviewed allocation selection.');
        $allocations = $this->paymentAllocations($schoolId, $paymentId)
            ->when($refund !== null, fn (Builder $query) => $query->whereIn(self::ALLOCATIONS.'.id', array_keys($selection)))
            ->get();
        $left = $amount;
        $unwinds = [];
        foreach ($allocations as $allocation) {
            $available = (int) $allocation->amount_paisa - (int) $allocation->reversed_paisa;
            abort_if($available < 0, 409, 'The original allocation ledger requires review.');
            // A targeted refund may reopen only the reviewed amounts on the selected original invoices.
            $portion = $refund === null ? $available : $selection[$allocation->id];
            abort_unless($portion <= $available && $portion <= $left, 409, 'The reviewed refund allocations no longer reconcile.');
            if ($portion > 0) {
                $invoice = StudentData::find(self::INVOICES, $schoolId, (int) $allocation->invoice_id);
                abort_unless((int) $invoice->student_id === (int) $payment->student_id, 409, 'The original allocation scope requires review.');
                FeeLedgerIntegrity::assertInvoice($schoolId, $invoice);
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

    private function paymentAllocations(int $school, int $payment): Builder
    {
        $original = self::ALLOCATIONS;
        $pins = self::REFUND_ALLOCATIONS;

        return FeeCollectionData::table($original, $school)
            ->join(self::INVOICES, function ($join) use ($original): void {
                $join->on('fee_invoices.id', '=', $original.'.invoice_id')
                    ->on('fee_invoices.school_id', '=', $original.'.school_id');
            })
            ->where($original.'.payment_id', $payment)
            ->select($original.'.id', $original.'.invoice_id', 'fee_invoices.invoice_no', 'fee_invoices.month', $original.'.amount_paisa')
            ->selectSub(DB::table('fee_allocation_reversals')->selectRaw('COALESCE(SUM(amount_paisa), 0)')
                ->whereColumn('fee_allocation_reversals.school_id', $original.'.school_id')
                ->whereColumn('fee_allocation_reversals.payment_id', $original.'.payment_id')
                ->whereColumn('fee_allocation_reversals.allocation_id', $original.'.id'), 'reversed_paisa')
            ->selectSub(DB::table($pins)->selectRaw('COALESCE(SUM(fee_refund_allocations.amount_paisa), 0)')
                ->join(self::REFUNDS, function ($join) use ($pins): void {
                    $join->on('fee_refunds.school_id', '=', $pins.'.school_id')
                        ->on('fee_refunds.payment_id', '=', $pins.'.payment_id')
                        ->on('fee_refunds.id', '=', $pins.'.refund_id');
                })
                ->whereColumn($pins.'.school_id', $original.'.school_id')
                ->whereColumn($pins.'.payment_id', $original.'.payment_id')
                ->whereColumn($pins.'.allocation_id', $original.'.id')
                ->whereIn('fee_refunds.status', ['requested', 'approved']), 'reserved_paisa')
            ->orderBy($original.'.id');
    }

    private function legacyRefundPending(int $school, int $payment): bool
    {
        return FeeCollectionData::table(self::REFUNDS, $school)->where('payment_id', $payment)
            ->whereIn('status', ['requested', 'approved'])
            ->whereNotExists(DB::table(self::REFUND_ALLOCATIONS)->selectRaw('1')
                ->whereColumn('fee_refund_allocations.school_id', 'fee_refunds.school_id')
                ->whereColumn('fee_refund_allocations.payment_id', 'fee_refunds.payment_id')
                ->whereColumn('fee_refund_allocations.refund_id', 'fee_refunds.id'))->exists();
    }

    private function verifiedSelection(int $school, object $refund, bool $checkInvoices = false): array
    {
        $selection = FeeCollectionData::table(self::REFUND_ALLOCATIONS, $school)
            ->where('refund_id', $refund->id)->where('payment_id', $refund->payment_id)
            ->pluck('amount_paisa', 'allocation_id')->map(fn ($paisa) => (int) $paisa)->all();
        abort_unless($selection !== [] && array_sum($selection) === (int) $refund->amount_paisa, 409,
            'This refund requires a reviewed allocation selection. Reject the old request and request it again for specific invoices.');
        $original = $this->paymentAllocations($school, (int) $refund->payment_id)->get()->keyBy('id');
        foreach ($selection as $allocationId => $portion) {
            $allocation = $original->get($allocationId);
            abort_unless($allocation && $portion > 0 && $portion <= (int) $allocation->reserved_paisa
                && (int) $allocation->reserved_paisa <= (int) $allocation->amount_paisa - (int) $allocation->reversed_paisa,
                409, 'The reviewed refund allocations no longer reconcile.');
            if ($checkInvoices) {
                FeeLedgerIntegrity::assertInvoice($school, StudentData::find(self::INVOICES, $school, (int) $allocation->invoice_id));
            }
        }

        return $selection;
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

        return $this->projectRefund($refund, $this->refundLines($school, [$refund])[$id] ?? []);
    }

    private function refundLines(int $school, array $refunds): array
    {
        if ($refunds === []) {
            return [];
        }
        $pins = self::REFUND_ALLOCATIONS;
        $rows = FeeCollectionData::table($pins, $school)->whereIn($pins.'.refund_id', array_column($refunds, 'id'))
            ->join(self::ALLOCATIONS, function ($join) use ($pins): void {
                $join->on('fee_payment_allocations.school_id', '=', $pins.'.school_id')
                    ->on('fee_payment_allocations.payment_id', '=', $pins.'.payment_id')
                    ->on('fee_payment_allocations.id', '=', $pins.'.allocation_id');
            })
            ->join(self::INVOICES, function ($join): void {
                $join->on('fee_invoices.school_id', '=', 'fee_payment_allocations.school_id')
                    ->on('fee_invoices.id', '=', 'fee_payment_allocations.invoice_id');
            })
            ->orderBy($pins.'.allocation_id')
            ->get([$pins.'.refund_id', $pins.'.allocation_id', $pins.'.amount_paisa', 'fee_invoices.id as invoice_id',
                'fee_invoices.invoice_no', 'fee_invoices.month']);
        $result = [];
        foreach ($rows as $row) {
            $result[$row->refund_id][] = $this->projectRefundLine($row);
        }

        // Do not synthesize future targets from legacy data. For settled legacy records, show only what was actually posted.
        $legacy = [];
        foreach ($refunds as $refund) {
            if ($refund->status === 'settled' && $refund->reversal_id !== null && ! isset($result[$refund->id])) {
                $legacy[(int) $refund->reversal_id] = (int) $refund->id;
            }
        }
        if ($legacy !== []) {
            $reversals = FeeCollectionData::table('fee_allocation_reversals', $school)
                ->whereIn('fee_allocation_reversals.reversal_id', array_keys($legacy))
                ->join(self::ALLOCATIONS, function ($join): void {
                    $join->on('fee_payment_allocations.school_id', '=', 'fee_allocation_reversals.school_id')
                        ->on('fee_payment_allocations.payment_id', '=', 'fee_allocation_reversals.payment_id')
                        ->on('fee_payment_allocations.id', '=', 'fee_allocation_reversals.allocation_id');
                })
                ->join(self::INVOICES, function ($join): void {
                    $join->on('fee_invoices.school_id', '=', 'fee_payment_allocations.school_id')
                        ->on('fee_invoices.id', '=', 'fee_payment_allocations.invoice_id');
                })->orderBy('fee_allocation_reversals.allocation_id')
                ->get(['fee_allocation_reversals.reversal_id', 'fee_allocation_reversals.allocation_id',
                    'fee_allocation_reversals.amount_paisa', 'fee_invoices.id as invoice_id', 'fee_invoices.invoice_no', 'fee_invoices.month']);
            foreach ($reversals as $row) {
                $result[$legacy[$row->reversal_id]][] = $this->projectRefundLine($row);
            }
        }

        return $result;
    }

    private function projectRefundLine(object $row): array
    {
        return FeeCollectionData::project($row, ['allocation_id', 'invoice_id', 'invoice_no', 'month', 'amount_paisa']);
    }

    private function projectRefund(object $row, array $allocations): array
    {
        return FeeCollectionData::project($row, [
            'id', 'payment_id', 'student_id', 'student_name', 'receipt_no', 'method', 'amount_paisa', 'status', 'reason',
            'decision_reason', 'requested_by', 'approved_by', 'reviewed_by', 'settled_by', 'settlement_reference', 'reversal_id',
            'reviewed_at', 'settled_at', 'created_at',
        ]) + [
            'allocations' => $allocations,
            'requires_allocation_review' => $allocations === [] && in_array($row->status, ['requested', 'approved'], true),
        ];
    }
}
