<?php

namespace App\Domain\Payroll;

use App\Domain\Students\StudentData;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class PayrollLedgerRead
{
    public static function adjustments(int $schoolId): Builder
    {
        return DB::table('payroll_adjustments as a')->leftJoin('payroll_adjustment_decisions as d', fn (JoinClause $join) => $join
            ->on('d.school_id', '=', 'a.school_id')->on('d.adjustment_id', '=', 'a.id'))->where('a.school_id', $schoolId);
    }

    public static function decisionProjection(object $row): array
    {
        return [
            'id' => (int) $row->id, 'run_id' => (int) $row->run_id, 'staff_id' => (int) $row->staff_id,
            'kind' => $row->kind, 'amount_paisa' => (int) $row->amount_paisa, 'advance_id' => $row->advance_id === null ? null : (int) $row->advance_id,
            'reason' => $row->reason, 'status' => $row->decision ?? 'pending', 'requested_on' => $row->requested_on,
            'decided_on' => $row->decided_on, 'decision_reason' => $row->decision_reason,
        ];
    }

    public static function adjustment(int $schoolId, int $id): array
    {
        $found = self::adjustments($schoolId)->where('a.id', $id)->first(self::adjustmentFields());
        abort_if($found === null, 404, 'Payroll adjustment not found.');

        return self::decisionProjection($found);
    }

    private static function adjustmentFields(): array
    {
        return ['a.id', 'a.run_id', 'a.staff_id', 'a.kind', 'a.amount_paisa', 'a.advance_id', 'a.reason', 'a.requested_on',
            'd.decision', 'd.decided_on', 'd.reason as decision_reason'];
    }

    public static function settlement(object $row): array
    {
        return ['id' => (int) $row->id, 'run_id' => (int) $row->run_id, 'staff_id' => (int) $row->staff_id,
            'amount_paisa' => (int) $row->amount_paisa, 'paid_on' => $row->paid_on, 'reference' => $row->reference];
    }

    public static function advance(int $schoolId, object $row, ?int $recovered = null): array
    {
        $recovered ??= self::recoveredByAdvance($schoolId, (int) $row->id);

        return ['id' => (int) $row->id, 'staff_id' => (int) $row->staff_id, 'amount_paisa' => (int) $row->amount_paisa,
            'disbursed_on' => $row->disbursed_on, 'reference' => $row->reference, 'recovered_paisa' => $recovered,
            'outstanding_paisa' => (int) $row->amount_paisa - $recovered];
    }

    public static function recoveredByAdvance(int $schoolId, int $id): int
    {
        return (int) self::adjustments($schoolId)->where('a.advance_id', $id)->where('a.kind', 'advance_recovery')
            ->where('d.decision', 'approved')->sum('a.amount_paisa');
    }

    public function advances(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollLedger::VIEW);
        $filter = StudentData::validate($input, PayrollAccess::paging() + ['staff_id' => ['sometimes', 'integer', 'min:1']]);
        if (isset($filter['staff_id'])) {
            StudentData::find('staff', $actor->school_id, $filter['staff_id']);
        }
        $query = StudentData::scoped('payroll_advances', $actor->school_id)
            ->when(isset($filter['staff_id']), fn (Builder $q) => $q->where('staff_id', $filter['staff_id']))
            ->orderByDesc('disbursed_on')->orderByDesc('id');

        return StudentData::page($query, $filter, function (array $rows) use ($actor): array {
            if ($rows === []) {
                return [];
            }
            $recoveries = self::adjustments($actor->school_id)->where('d.decision', 'approved')->where('a.kind', 'advance_recovery')
                ->whereIn('a.advance_id', array_column($rows, 'id'))->groupBy('a.advance_id')
                ->selectRaw('a.advance_id, SUM(a.amount_paisa) as recovered')->pluck('recovered', 'advance_id');

            return array_map(fn ($row) => self::advance($actor->school_id, $row, (int) ($recoveries[$row->id] ?? 0)), $rows);
        });
    }

    /** Called only from within an already scoped/authorized operation (including the payslip). */
    public static function summary(int $schoolId, int $runId): array
    {
        $row = self::runQuery($schoolId)->where('r.id', $runId)
            ->select('r.id as run_id', 'r.staff_id', 'r.month')
            ->selectRaw(self::selectTotals())->first();
        abort_if($row === null, 404, 'Finalized payroll was not found in this school.');

        return [
            'run_id' => (int) $row->run_id, 'staff_id' => (int) $row->staff_id, 'month' => $row->month, 'currency' => 'PKR',
        ] + self::numeric($row, ['original_expense_paisa', 'correction_increase_paisa', 'correction_decrease_paisa',
            'adjusted_expense_paisa', 'advance_recovered_paisa', 'legacy_cash_paid_paisa', 'settlement_cash_paid_paisa',
            'cash_paid_paisa', 'outstanding_paisa', 'credit_paisa']);
    }

    public function run(User $actor, int $runId): array
    {
        PayrollAccess::require($actor, PayrollLedger::VIEW);
        $schoolId = (int) $actor->school_id;

        return DB::transaction(function () use ($schoolId, $runId): array {
            return self::summary($schoolId, $runId) + [
                'adjustments' => self::adjustments($schoolId)->where('a.run_id', $runId)->orderByDesc('a.id')
                    ->get(self::adjustmentFields())->map(self::decisionProjection(...))->all(),
                'settlements' => StudentData::scoped('payroll_settlements', $schoolId)->where('run_id', $runId)
                    ->orderByDesc('paid_on')->orderByDesc('id')->get()->map(self::settlement(...))->all(),
            ];
        });
    }

    public function report(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollLedger::VIEW);
        $filter = StudentData::validate($input, ['month' => PayrollAccess::month(), 'staff_id' => ['sometimes', 'integer', 'min:1']]);
        $school = (int) $actor->school_id;
        $staff = $filter['staff_id'] ?? null;
        if ($staff !== null) {
            StudentData::find('staff', $school, $staff);
        }
        $start = $filter['month'].'-01';
        $end = CarbonImmutable::parse($start, 'UTC')->addMonth()->toDateString();

        return DB::transaction(function () use ($school, $staff, $filter, $start, $end): array {
            $runs = self::runQuery($school)->where('r.month', $filter['month'])
                ->when($staff !== null, fn (Builder $q) => $q->where('r.staff_id', $staff));
            $totals = ['original_expense_paisa', 'correction_increase_paisa', 'correction_decrease_paisa', 'adjusted_expense_paisa',
                'advance_recovered_paisa', 'cash_paid_paisa', 'outstanding_paisa', 'credit_paisa'];
            $stats = DB::query()->fromSub($runs->selectRaw(self::selectTotals()), 'recognized')
                ->selectRaw('COUNT(*) as run_count, '.implode(', ', array_map(fn (string $name) => "COALESCE(SUM({$name}), 0) as {$name}", $totals)))->first();
            $disbursed = StudentData::scoped('payroll_advances', $school)
                ->when($staff !== null, fn (Builder $q) => $q->where('staff_id', $staff))
                ->where('disbursed_on', '>=', $start)->where('disbursed_on', '<', $end)->sum('amount_paisa');
            $recovered = self::adjustments($school)->where('d.decision', 'approved')->where('a.kind', 'advance_recovery')
                ->when($staff !== null, fn (Builder $q) => $q->where('a.staff_id', $staff))
                ->where('d.decided_on', '>=', $start)->where('d.decided_on', '<', $end)->sum('a.amount_paisa');
            $cash = StudentData::scoped('payroll_settlements', $school)
                ->when($staff !== null, fn (Builder $q) => $q->where('staff_id', $staff))
                ->where('paid_on', '>=', $start)->where('paid_on', '<', $end)->sum('amount_paisa');
            $legacy = self::runQuery($school)->whereNotNull('p.id')
                ->when($staff !== null, fn (Builder $q) => $q->where('r.staff_id', $staff))
                ->where('p.paid_on', '>=', $start)->where('p.paid_on', '<', $end)->sum('o.net_paisa');

            return ['currency' => 'PKR', 'month' => $filter['month'], 'run_count' => (int) $stats->run_count,
                'advance_disbursed_in_month_paisa' => (int) $disbursed, 'advance_recovered_in_month_paisa' => (int) $recovered,
                'salary_cash_paid_in_month_paisa' => (int) $cash + (int) $legacy] + self::numeric($stats, $totals);
        });
    }

    private static function runQuery(int $school): Builder
    {
        $amendments = self::adjustments($school)->where('d.decision', 'approved')->groupBy('a.school_id', 'a.run_id')
            ->select('a.school_id', 'a.run_id')
            ->selectRaw("SUM(CASE WHEN a.kind = 'increase' THEN a.amount_paisa ELSE 0 END) as increases")
            ->selectRaw("SUM(CASE WHEN a.kind = 'decrease' THEN a.amount_paisa ELSE 0 END) as decreases")
            ->selectRaw("SUM(CASE WHEN a.kind = 'advance_recovery' THEN a.amount_paisa ELSE 0 END) as recoveries");
        $settlements = StudentData::scoped('payroll_settlements', $school)->groupBy('school_id', 'run_id')
            ->select('school_id', 'run_id')->selectRaw('SUM(amount_paisa) as cash_paid');

        return DB::table('payroll_runs as r')->join('payroll_amount_revisions as o', fn (JoinClause $j) => $j
            ->on('o.school_id', '=', 'r.school_id')->on('o.run_id', '=', 'r.id')
            ->on('o.staff_id', '=', 'r.staff_id')->on('o.revision', '=', 'r.amount_revision'))
            ->leftJoin('payroll_payment_records as p', fn (JoinClause $j) => $j->on('p.school_id', '=', 'r.school_id')->on('p.run_id', '=', 'r.id'))
            ->leftJoinSub($amendments, 'm', fn (JoinClause $j) => $j->on('m.school_id', '=', 'r.school_id')->on('m.run_id', '=', 'r.id'))
            ->leftJoinSub($settlements, 's', fn (JoinClause $j) => $j->on('s.school_id', '=', 'r.school_id')->on('s.run_id', '=', 'r.id'))
            ->where('r.school_id', $school)->where('r.status', 'finalized');
    }

    private static function selectTotals(): string
    {
        // Cast unsigned MySQL values to signed before subtraction; credits are valid after downward corrections.
        $expense = '(CAST(o.net_paisa AS SIGNED) + CAST(COALESCE(m.increases, 0) AS SIGNED) - CAST(COALESCE(m.decreases, 0) AS SIGNED))';
        $legacy = '(CASE WHEN p.id IS NULL THEN 0 ELSE CAST(o.net_paisa AS SIGNED) END)';
        $paid = "({$legacy} + CAST(COALESCE(s.cash_paid, 0) AS SIGNED))";
        $balance = "({$expense} - CAST(COALESCE(m.recoveries, 0) AS SIGNED) - {$paid})";

        return "o.net_paisa as original_expense_paisa, COALESCE(m.increases, 0) as correction_increase_paisa,
            COALESCE(m.decreases, 0) as correction_decrease_paisa, {$expense} as adjusted_expense_paisa,
            COALESCE(m.recoveries, 0) as advance_recovered_paisa, {$legacy} as legacy_cash_paid_paisa,
            COALESCE(s.cash_paid, 0) as settlement_cash_paid_paisa, {$paid} as cash_paid_paisa,
            CASE WHEN {$balance} > 0 THEN {$balance} ELSE 0 END as outstanding_paisa,
            CASE WHEN {$balance} < 0 THEN -{$balance} ELSE 0 END as credit_paisa";
    }

    private static function numeric(object $row, array $keys): array
    {
        $data = [];
        foreach ($keys as $key) {
            $data[$key] = (int) $row->{$key};
        }

        return $data;
    }
}
