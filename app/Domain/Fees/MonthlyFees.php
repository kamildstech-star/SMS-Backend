<?php

namespace App\Domain\Fees;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Domain\Transport\TransportAccess;
use App\Domain\Transport\TransportSchedule;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;

final class MonthlyFees
{
    private const LIMIT = 1000;

    private const INVOICE = [
        'id', 'year_id', 'year_class_id', 'section_id', 'enrollment_id', 'student_id', 'period_id', 'fee_structure_id',
        'invoice_no', 'month', 'cutoff_on', 'due_on', 'student_name', 'admission_no', 'class_name', 'section_name',
        'school_name', 'currency', 'base_paisa', 'discount_paisa', 'issued_paisa', 'adjustments_paisa',
        'net_paid_paisa', 'balance_paisa', 'late_fee_paisa', 'late_applied', 'created_by', 'created_at',
    ];

    private const LINE = ['id', 'fee_head_id', 'label', 'amount_paisa', 'position'];

    public function __construct(private readonly AccessAdministration $access) {}

    public function invoices(User $actor, array $filter): array
    {
        FeeBillingData::authorize($actor);
        $query = StudentData::scoped('fee_invoices', $actor->school_id)->orderByDesc('month')->orderByDesc('id');
        foreach (['year_id' => 'academic_years', 'student_id' => 'students'] as $key => $parent) {
            if (isset($filter[$key])) {
                StudentData::find($parent, $actor->school_id, $filter[$key]);
                $query->where($key, $filter[$key]);
            }
        }
        if (isset($filter['month'])) {
            $query->where('month', $filter['month']);
        }
        if (isset($filter['balance_status'])) {
            $query->where('balance_paisa', $filter['balance_status'] === 'paid' ? '=' : '>', 0);
        }
        StudentData::search($query, ['invoice_no', 'student_name', 'admission_no', 'class_name', 'section_name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => array_map($this->project(...), $rows));
    }

    public function invoice(User $actor, int $id): array
    {
        FeeBillingData::authorize($actor);
        $invoice = StudentData::find('fee_invoices', $actor->school_id, $id);

        return $this->detail($actor->school_id, $invoice);
    }

    public function generate(User $actor, array $input): array
    {
        FeeBillingData::authorize($actor, 'fees.generate');
        $data = StudentData::validate($input, [
            'year_id' => StudentData::id(), 'month' => ['required', 'string', 'date_format:Y-m'],
            'cutoff_on' => StudentData::date(), 'due_on' => StudentData::date(), 'mode' => ['required', 'in:preview,issue'],
            'transport_fee_head_id' => ['sometimes', ...StudentData::id()],
            'preview_token' => ['nullable', 'string', 'regex:/\A[0-9a-f]{64}\z/D'],
        ]);

        return $this->access->write($actor, function (School $school, User $current) use ($data) {
            FeeBillingData::authorize($current, 'fees.generate');
            $transportHeadId = isset($data['transport_fee_head_id']) ? (int) $data['transport_fee_head_id'] : null;
            if ($transportHeadId !== null) {
                TransportAccess::require($current);
                abort_unless($current->allows('transport.reconcile'), 403, 'Transport finance reconciliation permission is required.');
            }
            $year = FeeBillingData::year($school, $data['year_id']);
            $period = StudentData::scoped('fee_periods', $school->id)->where('year_id', $year->id)
                ->where('month', $data['month'])->first();
            if ($period !== null) {
                abort_unless($period->cutoff_on === $data['cutoff_on'] && $period->due_on === $data['due_on'], 409,
                    'This month was already issued with a different cutoff or due date.');
                abort_unless(($period->transport_fee_head_id === null ? null : (int) $period->transport_fee_head_id) === $transportHeadId,
                    409, 'This month was already issued with a different transport billing selection. View the issued invoices instead.');
                $issued = StudentData::scoped('fee_invoices', $school->id)->where('period_id', $period->id)->orderBy('id')
                    ->get(['id', 'issued_paisa']);
                $count = $issued->count();

                return $this->result($count, $count, [], (int) $issued->sum('issued_paisa'), $issued->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    period: (int) $period->id, replayed: true);
            }

            FeeBillingData::requirePKR($school);
            abort_if($year->status === 'closed', 409, 'The academic year is closed to new invoices.');
            FeeBillingData::dateWithin($data['cutoff_on'], $year, 'cutoff_on');
            StudentData::require(substr($data['cutoff_on'], 0, 7) === $data['month'], 'cutoff_on', 'Choose a cutoff date in the billing month.');
            StudentData::require($data['cutoff_on'] <= StudentData::today($school), 'cutoff_on', 'The cutoff has not arrived in this school’s timezone.');
            StudentData::require($data['due_on'] >= $data['cutoff_on'], 'due_on', 'The due date cannot be before the cutoff.');

            $head = $transportHeadId === null ? null : StudentData::find('fee_heads', $school->id, $transportHeadId);
            if ($head !== null) {
                StudentData::require((bool) $head->is_active, 'transport_fee_head_id', 'Choose an active transport fee head.');
            }
            [$rosterCount, $quotes, $missing] = $this->quote($school->id, $year->id, $data['cutoff_on'], $data['month'], $head);
            $total = array_sum(array_column($quotes, 'issued_paisa'));
            $tokenParts = [$school->id, $school->name, $current->id, $year->id, $data['month'], $data['cutoff_on'], $data['due_on'], $quotes];
            if ($head !== null) {
                $tokenParts[] = ['transport_fee_head_id' => $transportHeadId];
            }
            $token = hash_hmac('sha256', json_encode($tokenParts, JSON_THROW_ON_ERROR), (string) config('app.key'));
            $billing = [];
            if ($head !== null) {
                $amount = 0;
                $count = 0;
                foreach ($quotes as $quote) {
                    foreach ($quote['items'] as $item) {
                        if ($item['fee_head_id'] === $transportHeadId) {
                            $amount += $item['amount_paisa'];
                            $count++;
                        }
                    }
                }
                $billing = ['transport' => ['fee_head_id' => $transportHeadId, 'fee_head' => $head->name,
                    'charged_invoice_count' => $count, 'total_paisa' => $amount]];
            }

            if ($data['mode'] === 'preview') {
                return $this->result($rosterCount, 0, $missing, $total, [], token: $missing === [] && $rosterCount > 0 ? $token : null) + $billing;
            }

            StudentData::require($missing === [], 'year_id', 'Every eligible class offering needs a fee plan before this month can be issued.');
            StudentData::require($rosterCount > 0, 'cutoff_on', 'No student placements are effective at this cutoff.');
            StudentData::require(isset($data['preview_token']), 'preview_token', 'Preview the fees before issuing this month.');
            abort_unless(hash_equals($token, $data['preview_token']), 409, 'This quote changed. Preview the month again before issuing.');

            $periodId = StudentData::insert('fee_periods', $school->id, [
                'year_id' => $year->id, 'month' => $data['month'], 'cutoff_on' => $data['cutoff_on'], 'due_on' => $data['due_on'],
                'created_by' => $current->id, 'transport_fee_head_id' => $transportHeadId,
            ]);
            $ids = [];
            $lines = [];
            $now = now();
            foreach ($quotes as $invoice) {
                $items = $invoice['items'];
                unset($invoice['items']);
                $id = StudentData::insert('fee_invoices', $school->id, $invoice + [
                    'year_id' => $year->id, 'period_id' => $periodId, 'invoice_no' => StudentData::reference($school, 'fee_invoice', 'FEE-'),
                    'month' => $data['month'], 'cutoff_on' => $data['cutoff_on'], 'due_on' => $data['due_on'],
                    'school_name' => $school->name, 'currency' => 'PKR', 'balance_paisa' => $invoice['issued_paisa'],
                    'created_by' => $current->id,
                ]);
                $ids[] = $id;
                foreach ($items as $position => $item) {
                    $lines[] = $item + [
                        'school_id' => $school->id, 'invoice_id' => $id, 'position' => $position + 1,
                        'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }
            foreach (array_chunk($lines, 100) as $rows) {
                StudentData::scoped('fee_invoice_items', $school->id)->insert($rows);
            }
            Audit::record($school->id, $current->id, 'fees.month_issued', 'fee_periods', $periodId, [
                'year_id' => $year->id, 'month' => $data['month'], 'invoice_count' => count($ids),
            ]);

            return $this->result($rosterCount, 0, [], $total, $ids, period: $periodId) + $billing;
        });
    }

    public function lateFee(User $actor, int $id): array
    {
        FeeBillingData::authorize($actor, 'fees.generate');

        return $this->access->write($actor, function (School $school, User $current) use ($id) {
            FeeBillingData::authorize($current, 'fees.generate');
            FeeBillingData::requirePKR($school);
            $invoice = StudentData::find('fee_invoices', $school->id, $id);
            FeeLedgerIntegrity::assertInvoice($school->id, $invoice);
            if ((bool) $invoice->late_applied) {
                return $this->detail($school->id, $invoice);
            }
            abort_unless($invoice->due_on < StudentData::today($school) && $invoice->balance_paisa > 0 && $invoice->late_fee_paisa > 0,
                409, 'A late fee requires an overdue outstanding invoice and a configured late amount.');
            $late = (int) $invoice->late_fee_paisa;
            abort_if($invoice->issued_paisa + $invoice->adjustments_paisa + $late > FeeAccess::MAX_PAISA,
                409, 'This charge would exceed the supported invoice limit.');
            $adjustment = StudentData::insert('fee_adjustments', $school->id, [
                'invoice_id' => $id, 'kind' => 'late', 'amount_paisa' => $late,
                'reason' => 'Configured overdue charge', 'created_by' => $current->id,
            ]);
            StudentData::update('fee_invoices', $school->id, $id, [
                'late_applied' => true, 'adjustments_paisa' => $invoice->adjustments_paisa + $late,
                'balance_paisa' => $invoice->balance_paisa + $late,
            ]);
            Audit::record($school->id, $current->id, 'fees.late_charge_posted', 'fee_adjustments', $adjustment, ['invoice_id' => $id]);

            return $this->detail($school->id, StudentData::find('fee_invoices', $school->id, $id));
        });
    }

    private function quote(int $schoolId, int $yearId, string $cutoff, string $month, ?object $transportHead): array
    {
        $roster = StudentData::scoped('enrollment_placements', $schoolId)->where('enrollment_placements.year_id', $yearId)
            ->where('enrollment_placements.starts_on', '<=', $cutoff)
            ->where(fn (Builder $q) => $q->whereNull('enrollment_placements.ends_on')->orWhere('enrollment_placements.ends_on', '>', $cutoff))
            ->join('students', 'students.id', '=', 'enrollment_placements.student_id')
            ->join('sections', 'sections.id', '=', 'enrollment_placements.section_id')
            ->join('year_classes', 'year_classes.id', '=', 'enrollment_placements.year_class_id')
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->orderBy('enrollment_placements.enrollment_id')->limit(self::LIMIT + 1)
            ->get([
                'enrollment_placements.id', 'enrollment_placements.student_id', 'enrollment_placements.enrollment_id',
                'enrollment_placements.year_class_id', 'enrollment_placements.section_id',
                'enrollment_placements.class_name_snapshot', 'enrollment_placements.section_name_snapshot',
                'classes.name as catalog_class_name', 'sections.name as catalog_section_name',
                'students.name as student_name', 'students.admission_no',
            ]);
        StudentData::require($roster->count() <= self::LIMIT, 'year_id', 'This monthly issue exceeds 1,000 placements. Resolve batch capacity before issuing.');
        abort_if($roster->pluck('enrollment_id')->unique()->count() !== $roster->count(), 409,
            'One or more enrollments have overlapping placement history at this cutoff. Resolve that history before issuing.');
        $students = $roster->pluck('student_id')->unique()->all();
        abort_if(count($students) !== $roster->count(), 409,
            'One or more students have multiple billable enrollments at this cutoff. Review the roster before issuing.');
        abort_if(StudentData::scoped('fee_invoices', $schoolId)->where('month', $month)->whereIn('student_id', $students)->exists(), 409,
            'One or more selected students already have a fee invoice for this calendar month. Review the existing invoices across academic years before issuing.');

        $offeringIds = $roster->pluck('year_class_id')->unique()->all();
        $enrollmentIds = $roster->pluck('enrollment_id')->all();
        $plans = StudentData::scoped('fee_structures', $schoolId)->where('year_id', $yearId)->whereIn('year_class_id', $offeringIds)
            ->where('starts_on', '<=', $cutoff)->orderBy('starts_on')->orderBy('id')->get();
        $byId = $plans->keyBy('id');
        $defaults = $plans->keyBy('year_class_id');
        $overrides = StudentData::scoped('student_fee_assignments', $schoolId)->where('year_id', $yearId)
            ->whereIn('enrollment_id', $enrollmentIds)->where('starts_on', '<=', $cutoff)->orderBy('starts_on')->orderBy('id')
            ->get()->keyBy('enrollment_id');
        // A new award revision supersedes the previous one; expiry does not revive older awards.
        $concessions = StudentData::scoped('fee_concessions', $schoolId)->where('year_id', $yearId)->whereIn('enrollment_id', $enrollmentIds)
            ->where('starts_on', '<=', $cutoff)->orderBy('starts_on')->orderBy('id')->get()->keyBy('enrollment_id');

        $selected = $roster->map(function (object $r) use ($overrides, $byId, $defaults) {
            $override = $byId->get($overrides->get($r->enrollment_id)?->fee_structure_id);

            return $override?->year_class_id === $r->year_class_id ? $override : $defaults->get($r->year_class_id);
        });
        $items = StudentData::scoped('fee_structure_items', $schoolId)->whereIn('fee_structure_id', $selected->filter()->pluck('id')->unique()->all())
            ->orderBy('position')->get(['fee_structure_id', 'fee_head_id', 'label', 'amount_paisa'])
            ->groupBy('fee_structure_id');

        $fares = $transportHead === null ? collect() : TransportSchedule::effective(TransportSchedule::seatQuery($schoolId), $cutoff)
            ->where('seat.year_id', $yearId)->whereIn('seat.enrollment_id', $enrollmentIds)
            ->groupBy('seat.enrollment_id')->selectRaw('seat.enrollment_id, SUM(seat.monthly_fee_paisa) AS amount')
            ->pluck('amount', 'seat.enrollment_id');

        $quoted = [];
        $missing = [];
        foreach ($roster as $index => $placement) {
            $plan = $selected->get($index);
            $lines = $items->get($plan?->id, collect())->map(fn (object $row) => [
                'fee_head_id' => (int) $row->fee_head_id, 'label' => $row->label, 'amount_paisa' => (int) $row->amount_paisa,
            ])->values()->all();
            if ($plan === null || $lines === []) {
                $missing[] = (int) $placement->year_class_id;

                continue;
            }

            if ($transportHead !== null) {
                $headId = (int) $transportHead->id;
                $lines = array_values(array_filter($lines, fn (array $line): bool => $line['fee_head_id'] !== $headId));
                $fare = (int) ($fares[$placement->enrollment_id] ?? 0);
                if ($fare > 0) {
                    $lines[] = ['fee_head_id' => $headId, 'label' => $transportHead->name, 'amount_paisa' => $fare];
                }
            }
            $base = array_sum(array_column($lines, 'amount_paisa'));
            $concession = $concessions->get($placement->enrollment_id);
            $discount = $concession !== null && ($concession->ends_on === null || $cutoff < $concession->ends_on) ? (int) $concession->amount_paisa : 0;
            StudentData::require($base > 0 && $base + (int) $plan->late_fee_paisa <= FeeAccess::MAX_PAISA, 'year_id',
                'A selected fee plan is outside the supported amount limit.');
            StudentData::require($discount <= $base, 'concessions',
                'A concession is greater than the applicable fee plan. Add a corrected concession revision before issuing.');
            if ($discount > 0) {
                $lines[] = ['fee_head_id' => null, 'label' => $concession->kind === 'scholarship' ? 'Fee scholarship' : 'Fee concession', 'amount_paisa' => -$discount];
            }
            $quoted[] = [
                'enrollment_id' => (int) $placement->enrollment_id, 'student_id' => (int) $placement->student_id,
                'year_class_id' => (int) $placement->year_class_id, 'section_id' => (int) $placement->section_id,
                'fee_structure_id' => (int) $plan->id, 'student_name' => $placement->student_name, 'admission_no' => $placement->admission_no,
                'class_name' => $placement->class_name_snapshot ?? $placement->catalog_class_name,
                'section_name' => $placement->section_name_snapshot ?? $placement->catalog_section_name,
                'base_paisa' => $base, 'discount_paisa' => $discount, 'issued_paisa' => $base - $discount,
                'late_fee_paisa' => (int) $plan->late_fee_paisa, 'items' => $lines,
            ];
        }

        return [$roster->count(), $quoted, $missing];
    }

    private function result(int $eligible, int $existing, array $missing, int $total, array $ids, ?string $token = null, ?int $period = null, bool $replayed = false): array
    {
        return [
            'eligible_count' => $eligible, 'existing_count' => $existing, 'missing_plan_count' => count($missing),
            'missing_offering_ids' => array_values(array_unique($missing)), 'total_paisa' => $total, 'invoice_ids' => $ids,
            'preview_token' => $token, 'period_id' => $period, 'replayed' => $replayed,
        ];
    }

    private function detail(int $school, object $invoice): array
    {
        $items = StudentData::scoped('fee_invoice_items', $school)->where('invoice_id', $invoice->id)->orderBy('position')->get();

        return $this->project($invoice) + [
            'items' => $items->map(fn (object $row) => FeeBillingData::project($row, self::LINE))->all(),
        ];
    }

    private function project(object $invoice): array
    {
        return FeeBillingData::project($invoice, self::INVOICE) + [
            'payable_paisa' => (int) $invoice->issued_paisa + (int) $invoice->adjustments_paisa,
            'balance_status' => (int) $invoice->balance_paisa === 0 ? 'paid' : 'outstanding',
        ];
    }
}
