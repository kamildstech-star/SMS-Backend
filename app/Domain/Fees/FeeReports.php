<?php

namespace App\Domain\Fees;

use App\Domain\Students\StudentData;
use App\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class FeeReports
{
    private const CURRENCY = 'PKR';

    public function dashboard(School $school, array $filters): array
    {
        $today = StudentData::today($school);
        $this->validateYear($school, $filters);

        return DB::transaction(function () use ($school, $filters, $today) {
            $invoices = $this->invoices($school->id, $filters);
            $totals = $this->invoiceTotals(clone $invoices);
            $overdue = $invoices->where('i.due_on', '<', $today)->where('i.balance_paisa', '>', 0)
                ->selectRaw('COUNT(*) AS invoice_count, COALESCE(SUM(i.balance_paisa), 0) AS balance_paisa')->first();
            $rows = DB::query()->fromSub($this->moneyEvents($school->id, $filters), 'events')
                ->select('method')->selectRaw($this->groupSums())->groupBy('method')->orderBy('method')->get();

            return [
                'currency' => self::CURRENCY,
                'as_of' => $today,
                ...$totals,
                'overdue_count' => (int) $overdue->invoice_count,
                'overdue_paisa' => (int) $overdue->balance_paisa,
                'by_method' => $rows->map(fn (object $row) => ['method' => $row->method, ...$this->moneyTotals($row)])->all(),
            ];
        });
    }

    public function defaulters(School $school, array $filters): array
    {
        $this->validateYear($school, $filters);
        $today = StudentData::today($school);

        return StudentData::page(
            $this->invoices($school->id, $filters)->where('i.due_on', '<', $today)->where('i.balance_paisa', '>', 0)
                ->orderBy('i.due_on')->orderBy('i.id'),
            $filters,
            fn (array $rows) => array_map(fn (object $row) => $this->invoiceLabel($row), $rows),
        );
    }

    public function ledger(School $school, array $filters): array
    {
        $student = StudentData::find('students', $school->id, (int) $filters['student_id']);
        $timezone = $school->settings()->value('timezone') ?? 'Asia/Karachi';
        $scope = ['student_id' => (int) $student->id];
        $filterStudent = fn (Builder $query): Builder => $query->where('i.student_id', $student->id);

        return DB::transaction(function () use ($school, $student, $timezone, $scope, $filterStudent, $filters) {
            $issued = $this->invoices($school->id, $scope)->selectRaw("
                i.id AS event_id, 1 AS event_order, 'invoice' AS kind, i.created_at AS occurred_at,
                NULL AS business_date, i.id AS invoice_id, i.invoice_no, NULL AS payment_id,
                i.invoice_no AS reference, NULL AS method, i.issued_paisa AS delta_paisa
            ");
            $adjustments = $this->invoices($school->id, $scope)
                ->join('fee_adjustments as d', fn (JoinClause $join) => $join->on('d.school_id', '=', 'i.school_id')->on('d.invoice_id', '=', 'i.id'))
                ->selectRaw("
                    d.id AS event_id, 2 AS event_order, CASE WHEN d.kind = 'late' THEN 'late' ELSE 'adjustment' END AS kind,
                    d.created_at AS occurred_at, NULL AS business_date, i.id AS invoice_id, i.invoice_no,
                    NULL AS payment_id, i.invoice_no AS reference, NULL AS method, d.amount_paisa AS delta_paisa
                ");
            $payments = $this->withReceipt($filterStudent($this->paymentAllocations($school->id)))
                ->selectRaw("
                    a.id AS event_id, 3 AS event_order, 'payment' AS kind, p.created_at AS occurred_at,
                    p.business_date, i.id AS invoice_id, i.invoice_no, p.id AS payment_id,
                    c.receipt_no AS reference, p.method, -CAST(a.amount_paisa AS SIGNED) AS delta_paisa
                ");
            $reversals = $this->withReceipt($filterStudent($this->reversedAllocations($school->id)))
                ->selectRaw('
                    ar.id AS event_id, 4 AS event_order, r.kind, r.created_at AS occurred_at,
                    r.business_date, i.id AS invoice_id, i.invoice_no, p.id AS payment_id,
                    c.receipt_no AS reference, p.method, ar.amount_paisa AS delta_paisa
                ');
            $timeline = DB::query()->fromSub($issued->unionAll($adjustments)->unionAll($payments)->unionAll($reversals), 'events')
                ->orderBy('occurred_at')->orderBy('event_order')->orderBy('event_id');
            $paged = StudentData::page($timeline, $filters, fn (array $rows) => array_map(
                fn (object $row) => [
                    'date' => $row->business_date ?? CarbonImmutable::parse($row->occurred_at, 'UTC')->setTimezone($timezone)->toDateString(),
                    'kind' => $row->kind,
                    'invoice_id' => (int) $row->invoice_id,
                    'invoice_no' => $row->invoice_no,
                    'payment_id' => $row->payment_id === null ? null : (int) $row->payment_id,
                    'reference' => $row->reference,
                    'method' => $row->method,
                    'delta_paisa' => (int) $row->delta_paisa,
                ],
                $rows,
            ));

            return [
                'data' => [
                    'student' => ['id' => (int) $student->id, 'name' => $student->name, 'admission_no' => $student->admission_no],
                    'currency' => self::CURRENCY,
                    ...$this->invoiceTotals($this->invoices($school->id, $scope)),
                    'entries' => $paged['data'],
                ],
                'meta' => $paged['meta'],
            ];
        });
    }

    public function collections(School $school, array $filters): array
    {
        $today = StudentData::today($school);
        $first = $filters['date'] ?? $filters['from'] ?? $today;
        $last = $filters['date'] ?? $filters['to'] ?? $today;
        StudentData::require(CarbonImmutable::parse($first)->addDays(92)->toDateString() >= $last,
            'to', 'Choose a collection report covering up to 93 calendar days.');
        $filters = [...$filters, 'from' => $first, 'to' => $last];
        $this->validateYear($school, $filters);

        return DB::transaction(function () use ($school, $filters, $first, $last) {
            // Count each original allocation once. Outflows use the posting date, linked
            // invoice and original payment method, not today’s student/class assignment.
            $rows = DB::query()->fromSub($this->moneyEvents($school->id, $filters), 'events')
                ->select('business_date', 'method', 'year_id', 'year_class_id')
                ->selectRaw('MIN(class_name) AS class_name, '.$this->groupSums())
                ->groupBy('business_date', 'method', 'year_id', 'year_class_id')
                ->orderBy('business_date')->orderBy('method')->orderBy('year_id')->orderBy('year_class_id')->get();

            $total = $this->moneyTotals();
            $byDate = $byClass = $byMethod = [];
            foreach ($rows as $row) {
                $values = $this->moneyTotals($row);
                $classKey = $row->year_id.':'.$row->year_class_id.':'.$row->method;
                $byDate[$row->business_date] ??= ['date' => $row->business_date, ...$this->moneyTotals()];
                $byMethod[$row->method] ??= ['method' => $row->method, ...$this->moneyTotals()];
                $byClass[$classKey] ??= [
                    'year_id' => (int) $row->year_id,
                    'year_class_id' => (int) $row->year_class_id,
                    'class_name' => $row->class_name,
                    'method' => $row->method,
                    ...$this->moneyTotals(),
                ];

                foreach ($values as $key => $number) {
                    $total[$key] += $number;
                    $byDate[$row->business_date][$key] += $number;
                    $byMethod[$row->method][$key] += $number;
                    $byClass[$classKey][$key] += $number;
                }
            }

            return [
                'currency' => self::CURRENCY,
                'from' => $first,
                'to' => $last,
                ...$total,
                'by_date' => array_values($byDate),
                'by_method' => array_values($byMethod),
                'by_class' => array_values($byClass),
            ];
        });
    }

    public function challan(School $school, int $id, bool $withEarlier = true, ?int $studentId = null): array
    {
        return DB::transaction(function () use ($school, $id, $withEarlier, $studentId) {
            $invoice = $this->invoices($school->id, ['student_id' => $studentId])->where('i.id', $id)->first();
            abort_if($invoice === null, 404, 'Invoice not found.');
            $items = DB::table('fee_invoice_items')->where('school_id', $school->id)->where('invoice_id', $id)
                ->orderBy('id')->get(['label', 'amount_paisa'])->all();

            $earlier = $withEarlier ? $this->invoices($school->id, ['student_id' => $invoice->student_id])
                ->where('i.month', '<', $invoice->month)->where('i.balance_paisa', '>', 0)
                ->selectRaw('COUNT(*) AS invoice_count, COALESCE(SUM(i.balance_paisa), 0) AS balance_paisa')->first() : null;

            return [
                'record' => $invoice,
                'items' => $items,
                'earlier_count' => (int) ($earlier?->invoice_count ?? 0),
                'earlier_balance_paisa' => (int) ($earlier?->balance_paisa ?? 0),
            ];
        });
    }

    public function receipt(School $school, int $id, ?int $studentId = null): array
    {
        return DB::transaction(function () use ($school, $id, $studentId) {
            $receipt = DB::table('fee_receipts as c')
                ->join('fee_payments as p', fn (JoinClause $join) => $join->on('p.school_id', '=', 'c.school_id')
                    ->on('p.id', '=', 'c.payment_id'))
                ->where('c.school_id', $school->id)->where('p.id', $id)
                ->when($studentId !== null, fn ($query) => $query->where('p.student_id', $studentId))
                ->first(['c.receipt_no', 'c.school_name', 'c.student_name', 'c.admission_no',
                    'p.business_date', 'p.amount_paisa', 'p.method']);
            abort_if($receipt === null, 404, 'Receipt not found.');
            $items = $this->paymentAllocations($school->id)->where('p.id', $id)->orderBy('i.id')
                ->get(['i.invoice_no AS label', 'i.month', 'a.amount_paisa'])->all();
            $changes = $this->reversedAllocations($school->id)->where('p.id', $id)
                ->select('i.id', 'i.invoice_no', 'i.month', 'r.kind')
                ->selectRaw('SUM(ar.amount_paisa) AS amount_paisa')
                ->groupBy('i.id', 'i.invoice_no', 'i.month', 'r.kind')
                ->orderBy('i.id')->orderBy('r.kind')->get();

            return [
                'record' => $receipt,
                'items' => $items,
                'changes' => $changes->all(),
                'refunded' => (int) $changes->where('kind', 'refund')->sum('amount_paisa'),
                'corrected' => (int) $changes->where('kind', 'correction')->sum('amount_paisa'),
            ];
        });
    }

    private function validateYear(School $school, array $filters): void
    {
        if (isset($filters['year_id'])) {
            StudentData::find('academic_years', $school->id, (int) $filters['year_id']);
        }
    }

    private function invoices(int $schoolId, array $filters): Builder
    {
        return $this->restrictInvoices(DB::table('fee_invoices as i')->where('i.school_id', $schoolId), $filters);
    }

    private function restrictInvoices(Builder $query, array $filters): Builder
    {
        $query->where('i.currency', self::CURRENCY);
        foreach (['year_id', 'month', 'student_id'] as $key) {
            if (isset($filters[$key])) {
                $query->where("i.{$key}", $filters[$key]);
            }
        }

        return $query;
    }

    private function invoiceLabel(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'student_id' => (int) $row->student_id,
            'student_name' => $row->student_name,
            'admission_no' => $row->admission_no,
            'invoice_no' => $row->invoice_no,
            'year_id' => (int) $row->year_id,
            'year_class_id' => (int) $row->year_class_id,
            'class_name' => $row->class_name,
            'section_name' => $row->section_name,
            'month' => $row->month,
            'due_on' => $row->due_on,
            'balance_paisa' => (int) $row->balance_paisa,
            'currency' => self::CURRENCY,
        ];
    }

    private function invoiceTotals(Builder $query): array
    {
        $row = $query->selectRaw('COUNT(*) AS invoice_count,
            COALESCE(SUM(i.issued_paisa), 0) AS issued_paisa,
            COALESCE(SUM(i.adjustments_paisa), 0) AS adjustments_paisa,
            COALESCE(SUM(i.net_paid_paisa), 0) AS net_paid_paisa,
            COALESCE(SUM(i.balance_paisa), 0) AS balance_paisa')->first();

        return [
            'invoice_count' => (int) $row->invoice_count,
            'issued_paisa' => (int) $row->issued_paisa,
            'adjustments_paisa' => (int) $row->adjustments_paisa,
            'net_paid_paisa' => (int) $row->net_paid_paisa,
            'balance_paisa' => (int) $row->balance_paisa,
        ];
    }

    private function paymentAllocations(int $schoolId): Builder
    {
        return DB::table('fee_payment_allocations as a')
            ->join('fee_payments as p', fn (JoinClause $join) => $join
                ->on('p.school_id', '=', 'a.school_id')->on('p.id', '=', 'a.payment_id'))
            ->join('fee_invoices as i', fn (JoinClause $join) => $join
                ->on('i.school_id', '=', 'a.school_id')->on('i.id', '=', 'a.invoice_id')
                ->on('i.student_id', '=', 'p.student_id'))
            ->where('a.school_id', $schoolId)->where('i.currency', self::CURRENCY);
    }

    private function reversedAllocations(int $schoolId): Builder
    {
        return $this->paymentAllocations($schoolId)
            ->join('fee_allocation_reversals as ar', fn (JoinClause $join) => $join
                ->on('ar.school_id', '=', 'a.school_id')->on('ar.allocation_id', '=', 'a.id'))
            ->join('fee_reversals as r', fn (JoinClause $join) => $join
                ->on('r.school_id', '=', 'ar.school_id')->on('r.id', '=', 'ar.reversal_id')
                ->on('r.payment_id', '=', 'p.id'));
    }

    private function withReceipt(Builder $query): Builder
    {
        return $query->leftJoin('fee_receipts as c', fn (JoinClause $join) => $join->on('c.school_id', '=', 'p.school_id')
            ->on('c.payment_id', '=', 'p.id'));
    }

    private function moneyEvents(int $schoolId, array $filters): Builder
    {
        $incoming = $this->restrictInvoices($this->paymentAllocations($schoolId), $filters)->selectRaw('
            p.business_date, p.method, i.year_id, i.year_class_id, i.class_name, a.amount_paisa AS gross_paisa,
            0 AS refunded_paisa, 0 AS corrected_paisa
        ');
        $outgoing = $this->restrictInvoices($this->reversedAllocations($schoolId), $filters)->selectRaw("
            r.business_date, p.method, i.year_id, i.year_class_id, i.class_name, 0 AS gross_paisa,
            CASE WHEN r.kind = 'refund' THEN ar.amount_paisa ELSE 0 END AS refunded_paisa,
            CASE WHEN r.kind = 'correction' THEN ar.amount_paisa ELSE 0 END AS corrected_paisa
        ");
        if (isset($filters['from'], $filters['to'])) {
            $incoming->whereBetween('p.business_date', [$filters['from'], $filters['to']]);
            $outgoing->whereBetween('r.business_date', [$filters['from'], $filters['to']]);
        }

        return $incoming->unionAll($outgoing);
    }

    private function groupSums(): string
    {
        return 'SUM(gross_paisa) AS gross_paisa, SUM(refunded_paisa) AS refunded_paisa, SUM(corrected_paisa) AS corrected_paisa';
    }

    private function moneyTotals(?object $row = null): array
    {
        $gross = (int) ($row?->gross_paisa ?? 0);
        $refunded = (int) ($row?->refunded_paisa ?? 0);
        $corrected = (int) ($row?->corrected_paisa ?? 0);
        $out = $refunded + $corrected;

        return [
            'gross_paisa' => $gross,
            'refunded_paisa' => $refunded,
            'corrected_paisa' => $corrected,
            'out_paisa' => $out,
            'net_paisa' => $gross - $out,
        ];
    }
}
