<?php

namespace App\Domain\Payroll;

use App\Domain\Access\AccessAdministration;
use App\Domain\Operations\OperatingExpenses;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Str;

final class PayrollLedger
{
    public const VIEW = 'payroll.ledger.view';

    public const ADVANCE_RECORD = 'payroll.advance.record';

    public const ADJUSTMENT_REQUEST = 'payroll.adjustment.request';

    public const ADJUSTMENT_APPROVE = 'payroll.adjustment.approve';

    private const RUN_LIMIT = 100;

    public function __construct(private readonly AccessAdministration $writes) {}

    /** Legacy settlement guards call this under the same school lock as these writes. */
    public static function usesExtendedSettlement(int $schoolId, int $runId): bool
    {
        return self::hasPending($schoolId, $runId)
            || PayrollLedgerRead::adjustments($schoolId)->where('a.run_id', $runId)->where('d.decision', 'approved')->exists()
            || StudentData::scoped('payroll_settlements', $schoolId)->where('run_id', $runId)->exists();
    }

    /** Batch projection for payroll index; the actual legacy write still rechecks under lock. */
    public static function extendedRunIds(int $schoolId, array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $adjusted = PayrollLedgerRead::adjustments($schoolId)->whereIn('a.run_id', $runIds)
            ->where(fn ($q) => $q->whereNull('d.decision')->orWhere('d.decision', 'approved'))
            ->distinct()->pluck('a.run_id')->all();
        $settled = StudentData::scoped('payroll_settlements', $schoolId)->whereIn('run_id', $runIds)
            ->distinct()->pluck('run_id')->all();

        return array_fill_keys(array_map('intval', [...$adjusted, ...$settled]), true);
    }

    public static function externalReferenceUsed(int $schoolId, string $reference): bool
    {
        $reference = strtoupper(trim($reference));
        foreach (['payroll_payment_records', 'payroll_advances', 'payroll_settlements'] as $table) {
            if (StudentData::scoped($table, $schoolId)->where('reference', $reference)->exists()) {
                return true;
            }
        }

        return false;
    }

    public static function referenceUnavailable(int $school, string $reference): bool
    {
        return self::externalReferenceUsed($school, $reference) || OperatingExpenses::externalReferenceUsed($school, $reference);
    }

    public function recordAdvance(User $actor, array $input): array
    {
        PayrollAccess::require($actor, self::ADVANCE_RECORD);
        $data = StudentData::validate($input, [
            'staff_id' => StudentData::id(), 'amount_paisa' => ['required'], 'disbursed_on' => StudentData::date(),
            'reference' => self::reference(), 'idempotency_key' => self::key(),
        ]);
        PayrollAccess::amount($data['amount_paisa'], 'amount_paisa', 1);
        $data = self::normalize($data);

        return $this->writes->write($actor, function (School $school, User $current) use ($data): array {
            PayrollAccess::require($current, self::ADVANCE_RECORD);
            $staff = StudentData::find('staff', $school->id, $data['staff_id']);
            PayrollAccess::requireDifferentStaff($current, $staff);
            if ($prior = self::replay('payroll_advances', $school, $current, $data, 'recorded_by')) {
                return ['data' => PayrollLedgerRead::advance($school->id, $prior), 'created' => false];
            }
            StudentData::require($data['disbursed_on'] <= StudentData::today($school), 'disbursed_on', 'Enter the actual disbursement date no later than today.');
            StudentData::require(! self::referenceUnavailable($school->id, $data['reference']), 'reference', 'This payroll voucher reference is already recorded.');
            $id = StudentData::insert('payroll_advances', $school->id, $data + [
                'request_hash' => self::fingerprint($data), 'recorded_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'payroll.advance_recorded', 'payroll_advance', $id);

            return ['data' => PayrollLedgerRead::advance($school->id, StudentData::find('payroll_advances', $school->id, $id)), 'created' => true];
        });
    }

    public function requestAdjustment(User $actor, int $runId, array $input): array
    {
        PayrollAccess::require($actor, self::ADJUSTMENT_REQUEST);
        $data = StudentData::validate($input, [
            'kind' => ['required', 'in:advance_recovery,increase,decrease'], 'amount_paisa' => ['required'],
            'advance_id' => ['sometimes', 'integer', 'min:1'], 'reason' => self::reason(), 'idempotency_key' => self::key(),
        ]);
        PayrollAccess::amount($data['amount_paisa'], 'amount_paisa', 1);
        StudentData::require(array_key_exists('advance_id', $data) === ($data['kind'] === 'advance_recovery'), 'advance_id',
            'Choose a staff advance for a recovery only.');
        $data = self::normalize($data);

        return $this->writes->write($actor, function (School $school, User $current) use ($data, $runId): array {
            PayrollAccess::require($current, self::ADJUSTMENT_REQUEST);
            $run = self::finalized($school, $current, $runId);
            $fields = $data + ['run_id' => $runId, 'staff_id' => (int) $run->staff_id];
            if ($prior = self::replay('payroll_adjustments', $school, $current, $fields, 'requested_by')) {
                return ['data' => PayrollLedgerRead::adjustment($school->id, $prior->id), 'created' => false];
            }
            if (isset($fields['advance_id'])) {
                $advance = self::staffAdvance($school->id, $fields['advance_id'], $run->staff_id);
                StudentData::require($data['amount_paisa'] <= (int) $advance->amount_paisa, 'amount_paisa', 'The recovery exceeds the original disbursement.');
            }
            self::belowRunLimit('payroll_adjustments', $school->id, $runId);
            $id = StudentData::insert('payroll_adjustments', $school->id, $fields + [
                'request_hash' => self::fingerprint($fields), 'requested_by' => $current->id, 'requested_on' => StudentData::today($school),
            ]);
            Audit::record($school->id, $current->id, 'payroll.adjustment_requested', 'payroll_adjustment', $id,
                ['kind' => $data['kind'], 'run_id' => $runId]);

            return ['data' => PayrollLedgerRead::adjustment($school->id, $id), 'created' => true];
        });
    }

    public function decision(User $actor, int $adjustment, array $input): array
    {
        PayrollAccess::require($actor, self::ADJUSTMENT_APPROVE);
        $data = self::normalize(StudentData::validate($input, ['decision' => ['required', 'in:approve,reject'], 'reason' => self::reason()]));
        $decision = $data['decision'] === 'approve' ? 'approved' : 'rejected';

        return $this->writes->write($actor, function (School $school, User $current) use ($adjustment, $data, $decision): array {
            PayrollAccess::require($current, self::ADJUSTMENT_APPROVE);
            $requested = StudentData::find('payroll_adjustments', $school->id, $adjustment);
            $run = self::finalized($school, $current, $requested->run_id);
            abort_if((int) $requested->requested_by === (int) $current->id, 403, 'A different authorized member must decide this adjustment.');
            $prior = StudentData::scoped('payroll_adjustment_decisions', $school->id)->where('adjustment_id', $adjustment)->first();
            if ($prior !== null) {
                abort_unless($prior->decision === $decision && (int) $prior->decided_by === (int) $current->id
                    && hash_equals($prior->reason, $data['reason']), 409, 'An adjustment decision was already recorded.');

                return PayrollLedgerRead::adjustment($school->id, $adjustment);
            }
            if ($decision === 'approved') {
                $amount = (int) $requested->amount_paisa;
                $balance = PayrollLedgerRead::summary($school->id, $run->id);
                if ($requested->kind === 'advance_recovery') {
                    $advance = self::staffAdvance($school->id, $requested->advance_id, $run->staff_id);
                    $unrecovered = (int) $advance->amount_paisa - PayrollLedgerRead::recoveredByAdvance($school->id, $advance->id);
                    abort_if($amount > min($balance['outstanding_paisa'], $unrecovered), 409,
                        'The recovery exceeds the remaining advance or payroll balance. Return to the ledger before deciding.');
                } elseif ($requested->kind === 'increase') {
                    abort_if($balance['adjusted_expense_paisa'] + $amount > PayrollAccess::MAX_PAISA, 409,
                        'The correction would exceed the maximum payroll expense.');
                } else {
                    abort_if($balance['advance_recovered_paisa'] > $balance['adjusted_expense_paisa'] - $amount, 409,
                        'The correction cannot make payroll negative or smaller than existing advance recovery.');
                }
            }
            StudentData::insert('payroll_adjustment_decisions', $school->id, ['adjustment_id' => $adjustment,
                'decided_by' => $current->id, 'decision' => $decision, 'decided_on' => StudentData::today($school), 'reason' => $data['reason']]);
            Audit::record($school->id, $current->id, 'payroll.adjustment_'.$decision, 'payroll_adjustment', $adjustment,
                ['kind' => $requested->kind, 'run_id' => (int) $run->id]);

            return PayrollLedgerRead::adjustment($school->id, $adjustment);
        });
    }

    public function settle(User $actor, int $runId, array $input): array
    {
        self::requireSettlement($actor);
        $data = StudentData::validate($input, [
            'amount_paisa' => ['required'], 'paid_on' => StudentData::date(), 'reference' => self::reference(), 'idempotency_key' => self::key(),
        ]);
        PayrollAccess::amount($data['amount_paisa'], 'amount_paisa', 1);
        $data = self::normalize($data);

        return $this->writes->write($actor, function (School $school, User $current) use ($runId, $data): array {
            self::requireSettlement($current);
            $run = self::finalized($school, $current, $runId);
            $fields = $data + ['run_id' => $runId, 'staff_id' => (int) $run->staff_id];
            if ($prior = self::replay('payroll_settlements', $school, $current, $fields, 'recorded_by')) {
                return ['data' => PayrollLedgerRead::settlement($prior), 'created' => false];
            }
            abort_if(self::hasPending($school->id, $runId), 409, 'Decide all pending payroll adjustments before recording a new payment.');
            $balance = PayrollLedgerRead::summary($school->id, $runId);
            abort_if($data['amount_paisa'] > $balance['outstanding_paisa'], 409, 'The payment exceeds the outstanding payroll balance.');
            StudentData::require($data['paid_on'] >= $run->finalized_on && $data['paid_on'] <= StudentData::today($school),
                'paid_on', 'Enter the actual payment date on or after finalization and no later than today.');
            StudentData::require(! self::referenceUnavailable($school->id, $data['reference']), 'reference', 'This payroll voucher reference is already recorded.');
            self::belowRunLimit('payroll_settlements', $school->id, $runId);
            $id = StudentData::insert('payroll_settlements', $school->id, $fields + [
                'request_hash' => self::fingerprint($fields), 'recorded_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'payroll.partial_payment_recorded', 'payroll_settlement', $id, ['run_id' => $runId]);

            return ['data' => PayrollLedgerRead::settlement(StudentData::find('payroll_settlements', $school->id, $id)), 'created' => true];
        });
    }

    private static function hasPending(int $school, int $run): bool
    {
        return PayrollLedgerRead::adjustments($school)->where('a.run_id', $run)->whereNull('d.id')->exists();
    }

    private static function requireSettlement(User $actor): void
    {
        PayrollAccess::require($actor, self::VIEW);
        PayrollAccess::require($actor, PayrollAccess::RECORD_PAYMENT);
    }

    private static function staffAdvance(int $school, int $id, int $staff): object
    {
        $advance = StudentData::scoped('payroll_advances', $school)->where('id', $id)->where('staff_id', $staff)->first();
        abort_if($advance === null, 404, 'Advance not found for this payroll staff member.');

        return $advance;
    }

    private static function finalized(School $school, User $actor, int $run): object
    {
        $record = StudentData::find('payroll_runs', $school->id, $run);
        abort_unless($record->status === 'finalized', 409, 'Finalize payroll before using the settlement ledger.');
        PayrollAccess::requireDifferentStaff($actor, StudentData::find('staff', $school->id, $record->staff_id));

        return $record;
    }

    private static function belowRunLimit(string $table, int $school, int $run): void
    {
        abort_if(StudentData::scoped($table, $school)->where('run_id', $run)->count() >= self::RUN_LIMIT, 409,
            'This payroll reached its event limit. Contact payroll support for reviewed reconciliation.');
    }

    private static function key(): array
    {
        return ['required', 'string', 'uuid'];
    }

    private static function reason(): array
    {
        return ['required', 'string', 'max:500'];
    }

    private static function reference(): array
    {
        return ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_\/. -]{0,63}\z/D'];
    }

    private static function normalize(array $data): array
    {
        if (isset($data['reason'])) {
            $data['reason'] = Str::squish($data['reason']);
            StudentData::require($data['reason'] !== '', 'reason', 'Enter a reason.');
        }
        if (isset($data['reference'])) {
            $data['reference'] = strtoupper(trim($data['reference']));
        }
        if (isset($data['idempotency_key'])) {
            $data['idempotency_key'] = strtolower($data['idempotency_key']);
        }

        return $data;
    }

    private static function fingerprint(array $data): string
    {
        unset($data['idempotency_key']);
        ksort($data);

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private static function replay(string $table, School $school, User $actor, array $data, string $actorColumn): ?object
    {
        $prior = StudentData::scoped($table, $school->id)->where('idempotency_key', $data['idempotency_key'])->first();
        if ($prior !== null) {
            abort_unless((int) $prior->{$actorColumn} === (int) $actor->id && hash_equals($prior->request_hash, self::fingerprint($data)),
                409, 'This request key already belongs to a different payroll write.');
        }

        return $prior;
    }
}
