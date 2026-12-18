<?php

namespace App\Domain\Transport;

use App\Domain\Fees\FeeAccess;
use App\Domain\Students\StudentData;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class TransportReconciliation
{
    public function options(User $actor, string $kind, array $input): array
    {
        self::authorize($actor);
        $school = (int) $actor->school_id;
        $filter = StudentData::validate($input, TransportAccess::paging());
        $query = match ($kind) {
            'fee-heads' => StudentData::scoped('fee_heads', $school)->select('id', 'name', 'code')->orderBy('name'),
            'periods' => StudentData::scoped('fee_periods', $school)
                ->join('academic_years', fn (JoinClause $j) => $j->on('academic_years.school_id', '=', 'fee_periods.school_id')
                    ->on('academic_years.id', '=', 'fee_periods.year_id'))
                ->select('fee_periods.id', 'fee_periods.month', 'fee_periods.cutoff_on', 'academic_years.name as year_name')
                ->orderByDesc('fee_periods.month')->orderByDesc('fee_periods.id'),
        };
        StudentData::search($query, $kind === 'fee-heads' ? ['name', 'code'] : ['fee_periods.month', 'academic_years.name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => array_map(fn (object $r) => StudentData::fields($r,
            ['id', 'name', 'code', 'month', 'cutoff_on', 'year_name']), $rows));
    }

    public function report(User $actor, array $input): array
    {
        self::authorize($actor);
        $scope = (int) $actor->school_id;
        $data = StudentData::validate($input, TransportAccess::paging() + [
            'period_id' => StudentData::id(), 'fee_head_id' => StudentData::id(),
        ]);

        return DB::transaction(function () use ($scope, $data): array {
            $head = StudentData::find('fee_heads', $scope, $data['fee_head_id']);
            $period = StudentData::find('fee_periods', $scope, $data['period_id']);
            $seats = TransportSchedule::effective(TransportSchedule::seatQuery($scope), $period->cutoff_on)
                ->where('seat.year_id', $period->year_id)->groupBy('seat.enrollment_id')
                ->selectRaw('seat.enrollment_id, COUNT(*) AS seat_count, SUM(seat.monthly_fee_paisa) AS expected_paisa');

            $items = DB::table('fee_invoice_items as item')->where('item.school_id', $scope)->where('item.fee_head_id', $head->id)
                ->groupBy('item.invoice_id')->selectRaw('item.invoice_id, COUNT(*) AS billed_line_count, SUM(item.amount_paisa) AS billed_paisa');

            $query = DB::table('enrollments as e')->where('e.school_id', $scope)->where('e.year_id', $period->year_id)
                ->join('students as s', fn (JoinClause $j) => $j->on('s.school_id', '=', 'e.school_id')->on('s.id', '=', 'e.student_id'))
                ->leftJoinSub($seats, 'transport', 'transport.enrollment_id', '=', 'e.id')
                ->leftJoin('fee_invoices as invoice', fn (JoinClause $j) => $j->on('invoice.school_id', '=', 'e.school_id')
                    ->on('invoice.enrollment_id', '=', 'e.id')->where('invoice.period_id', '=', $period->id))
                ->leftJoinSub($items, 'charges', 'charges.invoice_id', '=', 'invoice.id')
                ->where(fn (Builder $q) => $q->whereNotNull('transport.seat_count')->orWhereNotNull('charges.billed_line_count'))
                ->select('e.id as enrollment_id', 's.id as student_id', 's.name as student_name', 's.admission_no',
                    'invoice.id as invoice_id', 'invoice.invoice_no', 'transport.seat_count', 'transport.expected_paisa',
                    'charges.billed_line_count', 'charges.billed_paisa');
            StudentData::search($query, ['s.name', 's.admission_no', 'invoice.invoice_no'], $data['q'] ?? null);
            $totals = DB::query()->fromSub(clone $query, 'records')
                ->selectRaw('COUNT(*) AS compared, COALESCE(SUM(expected_paisa), 0) AS expected_paisa, COALESCE(SUM(billed_paisa), 0) AS billed_paisa')
                ->first();
            $query->orderBy('s.name')->orderBy('e.id');
            $page = StudentData::page($query, $data, static function (array $rows): array {
                return array_map(static function (object $row): array {
                    $out = StudentData::fields($row, ['enrollment_id', 'student_id', 'student_name', 'admission_no', 'invoice_id', 'invoice_no']);
                    $expected = (int) $row->expected_paisa;
                    $billed = (int) $row->billed_paisa;
                    $lines = (int) $row->billed_line_count;
                    $allocation = (int) $row->seat_count;
                    $out['status'] = match (true) {
                        $lines > 1 => 'duplicate_lines',
                        $allocation === 0 => 'charge_without_allocation',
                        $row->invoice_id === null && $expected > 0 => 'missing_invoice',
                        $lines === 0 && $expected > 0 => 'missing_line',
                        $expected !== $billed => 'amount_mismatch',
                        default => 'matched',
                    };

                    return $out + ['expected_paisa' => $expected, 'billed_paisa' => $billed, 'difference_paisa' => $billed - $expected];
                }, $rows);
            });

            return $page + ['summary' => ['month' => $period->month, 'cutoff_on' => $period->cutoff_on, 'fee_head' => $head->name,
                'compared' => (int) $totals->compared, 'expected_paisa' => (int) $totals->expected_paisa,
                'billed_paisa' => (int) $totals->billed_paisa,
                'difference_paisa' => (int) $totals->billed_paisa - (int) $totals->expected_paisa]];
        });
    }

    private static function authorize(User $actor): void
    {
        TransportAccess::require($actor);
        abort_unless($actor->allows('transport.reconcile'), 403, 'Transport finance reconciliation permission is required.');
        FeeAccess::require($actor);
    }
}
