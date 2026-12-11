<?php

namespace App\Domain\Fees;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class FeeCashierShifts
{
    private const SHIFTS = 'cashier_shifts';

    public function __construct(private readonly AccessAdministration $access) {}

    public function list(User $actor, array $filter): array
    {
        FeeAccess::require($actor, 'fees.view');
        $canReconcile = $actor->allows('fees.reconcile');
        abort_unless($canReconcile || $actor->allows('fees.collect') || $actor->allows('fees.reverse')
            || $actor->allows('fees.refunds.settle'), 403, 'You do not have access to cashier shifts.');
        $school = $actor->school_id;
        $query = $this->query($school)
            ->when(! $canReconcile || ($filter['own'] ?? false), fn (Builder $q) => $q->where('cashier_shifts.cashier_id', $actor->id))
            ->when(isset($filter['date']), fn (Builder $q) => $q->where('cashier_shifts.business_date', $filter['date']))
            ->when(isset($filter['status']), fn (Builder $q) => $q->where('cashier_shifts.status', $filter['status']))
            ->orderByDesc('cashier_shifts.id');

        return StudentData::page($query, $filter, fn (array $rows) => array_map($this->project(...), $rows));
    }

    public function open(User $actor, array $input): array
    {
        FeeAccess::require($actor, 'fees.view', 'fees.collect');
        $data = StudentData::validate($input, ['opening_paisa' => FeeCollectionData::money(0)]);
        $opening = (int) $data['opening_paisa'];

        return $this->access->write($actor, function (School $school, User $current) use ($opening) {
            FeeAccess::require($current, 'fees.view', 'fees.collect');
            $date = StudentData::today($school);
            $existing = FeeCollectionData::table(self::SHIFTS, $school->id)
                ->where('cashier_id', $current->id)->where('status', 'open')->first();
            if ($existing) {
                abort_unless($existing->business_date === $date && (int) $existing->opening_paisa === $opening,
                    409, 'Close the existing shift before opening another shift.');

                return $this->detail($school->id, (int) $existing->id) + ['replayed' => true];
            }

            $id = FeeCollectionData::insert(self::SHIFTS, $school->id, [
                'cashier_id' => $current->id, 'business_date' => $date, 'opening_paisa' => $opening, 'status' => 'open',
            ]);
            Audit::record($school->id, $current->id, 'fees.shift_opened', self::SHIFTS, $id);

            return $this->detail($school->id, $id) + ['replayed' => false];
        });
    }

    public function close(User $actor, int $id, array $input): array
    {
        $this->requireCloseGrant($actor);
        $data = StudentData::validate($input, [
            'counted_paisa' => FeeCollectionData::money(0),
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $data) {
            $this->requireCloseGrant($current);
            $row = StudentData::find(self::SHIFTS, $school->id, $id);
            abort_unless($current->allows('fees.reconcile')
                || ((int) $row->cashier_id === (int) $current->id && $current->allows('fees.collect')),
                403, 'You cannot close this cashier shift.');
            $counted = (int) $data['counted_paisa'];
            $reason = $data['reason'] ?? null;

            if ($row->status === 'closed') {
                $saved = FeeCollectionData::table('cashier_reconciliations', $school->id)->where('shift_id', $id)->first();
                abort_unless($saved && (int) $saved->counted_paisa === $counted && $saved->reason === $reason,
                    409, 'The closed shift snapshot is final.');

                return $this->detail($school->id, $id) + ['replayed' => true];
            }
            $totals = $this->running($school->id, $id, (int) $row->opening_paisa);
            $variance = $counted - $totals['expected_paisa'];
            StudentData::require($variance === 0 || ($reason !== null && trim($reason) !== ''),
                'reason', 'Provide a reason when counted cash differs from expected cash.');
            FeeCollectionData::insert('cashier_reconciliations', $school->id, $totals + [
                'shift_id' => $id, 'counted_paisa' => $counted, 'variance_paisa' => $variance,
                'reason' => $reason, 'created_by' => $current->id,
            ]);
            FeeCollectionData::table(self::SHIFTS, $school->id)->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
            Audit::record($school->id, $current->id, 'fees.shift_closed', self::SHIFTS, $id, ['has_variance' => $variance !== 0]);

            return $this->detail($school->id, $id) + ['replayed' => false];
        });
    }

    /** Requires the shared school write lock. No operator may post to a closed or prior-day shift. */
    public function requireOpen(School $school, User $actor, string $date, int $outflow = 0): int
    {
        $open = FeeCollectionData::table(self::SHIFTS, $school->id)
            ->where('cashier_id', $actor->id)->where('status', 'open')->where('business_date', $date)->first();
        abort_unless($open, 409, 'Open your cashier shift for the current school date before recording cash.');
        if ($outflow > 0) {
            $totals = $this->running($school->id, (int) $open->id, (int) $open->opening_paisa);
            abort_unless($totals['expected_paisa'] >= $outflow, 409, 'The open cashier shift does not have enough expected cash for this outflow.');
        }

        return (int) $open->id;
    }

    private function requireCloseGrant(User $actor): void
    {
        FeeAccess::require($actor, 'fees.view');
        abort_unless($actor->allows('fees.reconcile') || $actor->allows('fees.collect'), 403, 'You cannot close cashier shifts.');
    }

    private function detail(int $school, int $id): array
    {
        $row = $this->query($school)->where('cashier_shifts.id', $id)->first();
        abort_unless($row, 404, 'Cashier shift not found.');

        return $this->project($row);
    }

    private function query(int $school): Builder
    {
        return FeeCollectionData::table(self::SHIFTS, $school)
            ->join('users', function ($join): void {
                $join->on('users.school_id', '=', 'cashier_shifts.school_id')->on('users.id', '=', 'cashier_shifts.cashier_id');
            })
            ->leftJoin('cashier_reconciliations as reconciliation', function ($join): void {
                $join->on('reconciliation.school_id', '=', 'cashier_shifts.school_id')
                    ->on('reconciliation.shift_id', '=', 'cashier_shifts.id');
            })
            ->select('cashier_shifts.*', 'users.name as cashier_name', 'reconciliation.cash_collected_paisa',
                'reconciliation.cash_corrected_paisa', 'reconciliation.cash_refunded_paisa', 'reconciliation.expected_paisa',
                'reconciliation.counted_paisa', 'reconciliation.variance_paisa', 'reconciliation.reason',
                'reconciliation.created_by as closed_by', 'reconciliation.created_at as closed_at');
    }

    private function running(int $school, int $shift, int $opening): array
    {
        $collected = (int) FeeCollectionData::table('fee_payments', $school)->where('shift_id', $shift)->sum('amount_paisa');
        $outflows = FeeCollectionData::table('fee_reversals', $school)->where('shift_id', $shift)
            ->select('kind', DB::raw('SUM(amount_paisa) AS total'))->groupBy('kind')->pluck('total', 'kind');
        $corrected = (int) ($outflows['correction'] ?? 0);
        $refunded = (int) ($outflows['refund'] ?? 0);

        return [
            'cash_collected_paisa' => $collected, 'cash_corrected_paisa' => $corrected, 'cash_refunded_paisa' => $refunded,
            'expected_paisa' => $opening + $collected - $corrected - $refunded,
        ];
    }

    private function project(object $row): array
    {
        $data = FeeCollectionData::project($row, [
            'id', 'cashier_id', 'cashier_name', 'business_date', 'status', 'opening_paisa', 'created_at',
            'counted_paisa', 'variance_paisa', 'reason', 'closed_by', 'closed_at', 'expected_paisa',
            'cash_collected_paisa', 'cash_corrected_paisa', 'cash_refunded_paisa',
        ]);

        return $data['status'] === 'open'
            ? array_replace($data, $this->running((int) $row->school_id, $data['id'], $data['opening_paisa']))
            : $data;
    }
}
