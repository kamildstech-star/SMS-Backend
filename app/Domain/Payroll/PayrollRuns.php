<?php

namespace App\Domain\Payroll;

use App\Domain\Access\AccessAdministration;
use App\Domain\HR\HrLeavePolicy;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PayrollRuns
{
    public function __construct(private readonly AccessAdministration $writes, private readonly HrLeavePolicy $leave) {}

    public function index(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::VIEW);
        $filter = StudentData::validate($input, PayrollAccess::paging() + [
            'month' => PayrollAccess::month(),
            'staff_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:draft,submitted,finalized'],
        ]);
        if (isset($filter['staff_id'])) {
            StudentData::find('staff', $actor->school_id, $filter['staff_id']);
        }

        $query = $this->rollup($actor->school_id)->where('r.month', $filter['month'])
            ->when(isset($filter['staff_id']), fn (Builder $q) => $q->where('r.staff_id', $filter['staff_id']))
            ->when(isset($filter['status']), fn (Builder $q) => $q->where('r.status', $filter['status']))
            ->orderBy('a.staff_name')->orderBy('r.id')->select(self::fields());

        return StudentData::page($query, $filter, static function (array $rows) use ($actor): array {
            $ids = array_map(fn ($r) => (int) $r->id, array_filter($rows, fn ($r) => $r->status === 'finalized'));
            $extended = PayrollLedger::extendedRunIds((int) $actor->school_id, array_values($ids));

            return array_map(fn ($r) => self::project($r, isset($extended[(int) $r->id])), $rows);
        });
    }

    public function show(User $actor, int $id): array
    {
        PayrollAccess::require($actor, PayrollAccess::VIEW);

        return $this->current($actor->school_id, $id);
    }

    public function payslip(User $actor, int $id): array
    {
        PayrollAccess::require($actor, PayrollAccess::PAYSLIP_VIEW);
        $row = $this->current($actor->school_id, $id);
        abort_unless($row['status'] === 'finalized', 404, 'Finalized payslip not available.');

        return $row;
    }

    /** @return array{data: array, created: bool} */
    public function generate(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::PREPARE);
        $filter = StudentData::validate($input, ['month' => PayrollAccess::month(), 'staff_id' => StudentData::id()]);

        return $this->writes->write($actor, function (School $school, User $current) use ($filter): array {
            PayrollAccess::require($current, PayrollAccess::PREPARE);
            $staff = StudentData::find('staff', $school->id, $filter['staff_id']);
            PayrollAccess::requireDifferentStaff($current, $staff);
            $prior = StudentData::scoped('payroll_runs', $school->id)->where('staff_id', $staff->id)
                ->where('month', $filter['month'])->first();
            if ($prior !== null) {
                return ['data' => $this->current($school->id, $prior->id), 'created' => false];
            }
            StudentData::require($filter['month'] <= substr(StudentData::today($school), 0, 7), 'month', 'Choose the current or a past month.');
            $this->requireEligible($school->id, $staff, $filter['month']);
            $structure = PayrollCatalog::effective($school->id, $staff->id, $filter['month']);
            $run = StudentData::insert('payroll_runs', $school->id, [
                'staff_id' => $staff->id, 'month' => $filter['month'], 'created_by' => $current->id,
            ]);
            $items = $this->items($school->id, $staff->id, $filter['month'], $structure);
            $this->snapshot($school, $current, $staff, $structure, $run, 1, 1, $items);
            Audit::record($school->id, $current->id, 'payroll.draft_created', 'payroll_run', $run, ['revision' => 1]);

            return ['data' => $this->current($school->id, $run), 'created' => true];
        });
    }

    public function transition(User $actor, int $id, string $action, array $input): array
    {
        $permission = match ($action) {
            'refresh', 'submit' => PayrollAccess::PREPARE,
            'finalize', 'return' => PayrollAccess::APPROVE,
            'record-payment' => PayrollAccess::RECORD_PAYMENT,
        };
        PayrollAccess::require($actor, $permission);
        $rules = ['expected_version' => ['required', 'integer', 'min:1', 'max:4294967294']];
        if ($action === 'return') {
            $rules['reason'] = ['required', 'string', 'max:500'];
        }
        if ($action === 'record-payment') {
            $rules['paid_on'] = StudentData::date();
            $rules['reference'] = ['required', 'string', 'regex:/\\A[A-Za-z0-9][A-Za-z0-9_\\/. -]{0,63}\\z/D'];
        }
        $data = StudentData::validate($input, $rules);
        if (isset($data['reference'])) {
            $data['reference'] = strtoupper(trim($data['reference']));
        }
        if (isset($data['reason'])) {
            $data['reason'] = Str::squish($data['reason']);
            StudentData::require($data['reason'] !== '', 'reason', 'Enter the reason this draft was returned.');
        }

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $action, $permission, $data): array {
            PayrollAccess::require($current, $permission);
            $run = StudentData::find('payroll_runs', $school->id, $id);
            $staff = StudentData::find('staff', $school->id, $run->staff_id);
            PayrollAccess::requireDifferentStaff($current, $staff);
            $amount = $this->revision($school->id, $run);
            $version = (int) $run->version;
            if ($action === 'record-payment') {
                return $this->payment($school, $current, $run, $data);
            }
            if ($action === 'return' || $action === 'finalize') {
                abort_if(in_array((int) $current->id, [(int) $run->created_by, (int) $run->submitted_by, (int) $amount->created_by], true),
                    403, 'A different authorized member must approve or return this payroll.');
            }
            if ($data['expected_version'] === $version - 1) {
                $replayed = match ($action) {
                    'refresh' => $run->status === 'draft' && (int) $amount->revision > 1
                        && (int) $amount->run_version === $version && (int) $amount->created_by === (int) $current->id,
                    'submit' => $run->status === 'submitted' && (int) $run->submitted_by === (int) $current->id,
                    'finalize' => $run->status === 'finalized' && (int) $run->finalized_by === (int) $current->id,
                    'return' => $run->status === 'draft' && hash_equals($data['reason'], (string) StudentData::scoped('payroll_returns', $school->id)
                        ->where('run_id', $id)->where('version', $version)->where('reviewed_by', $current->id)->value('reason')),
                };
                if ($replayed) {
                    return $this->current($school->id, $id);
                }
            }
            abort_unless($version === $data['expected_version'], 409, 'Payroll changed. Reload the record and review its latest state.');
            $fields = ['version' => $version + 1];
            if ($action === 'refresh' || $action === 'submit') {
                abort_unless($run->status === 'draft', 409, 'Only a payroll draft can be refreshed or submitted.');
                $this->requireEligible($school->id, $staff, $run->month);
                $structure = PayrollCatalog::effective($school->id, $staff->id, $run->month);
                $items = $this->items($school->id, $staff->id, $run->month, $structure);
                $same = $this->matches($structure, $amount, $items);
                if ($action === 'refresh') {
                    if ($same) {
                        return $this->current($school->id, $id);
                    }
                    $fields['amount_revision'] = (int) $run->amount_revision + 1;
                    $this->snapshot($school, $current, $staff, $structure, $id, $fields['amount_revision'], $fields['version'], $items);
                } else {
                    abort_unless($same, 409,
                        'The effective salary or approved unpaid leave has changed. Refresh this draft and review it before submitting.');
                    $fields += ['status' => 'submitted', 'submitted_by' => $current->id];
                }
            } else {
                abort_unless($run->status === 'submitted', 409, 'Only submitted payroll can be reviewed.');
                if ($action === 'return') {
                    $fields += ['status' => 'draft', 'submitted_by' => null];
                    StudentData::insert('payroll_returns', $school->id, ['run_id' => $id, 'reviewed_by' => $current->id,
                        'version' => $fields['version'], 'reason' => $data['reason']]);
                } else {
                    $this->requireEligible($school->id, $staff, $run->month);
                    $structure = PayrollCatalog::effective($school->id, $staff->id, $run->month);
                    $items = $this->items($school->id, $staff->id, $run->month, $structure);
                    abort_unless($this->matches($structure, $amount, $items), 409,
                        'The effective salary or approved unpaid leave changed after submission. Return the draft so a preparer can refresh it.');
                    $fields += ['status' => 'finalized', 'finalized_by' => $current->id,
                        'finalized_on' => StudentData::today($school), 'finalized_at' => now()];
                }
            }
            StudentData::update('payroll_runs', $school->id, $id, $fields);
            Audit::record($school->id, $current->id, 'payroll.'.$action, 'payroll_run', $id, ['version' => $fields['version']]);

            return $this->current($school->id, $id);
        });
    }

    private function requireEligible(int $school, object $staff, string $month): void
    {
        StudentData::require((bool) $staff->is_active, 'staff_id', 'Choose an active staff member.');
        $hired = StudentData::scoped('hr_staff_details', $school)->where('staff_id', $staff->id)->value('hired_on');
        $end = CarbonImmutable::parse($month.'-01', 'UTC')->endOfMonth()->toDateString();
        StudentData::require($hired === null || $hired <= $end, 'month', 'The selected payroll month ends before the staff member was hired.');
    }

    public function report(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::VIEW);
        $filter = StudentData::validate($input, ['month' => PayrollAccess::month(), 'staff_id' => ['sometimes', 'integer', 'min:1']]);
        if (isset($filter['staff_id'])) {
            StudentData::find('staff', $actor->school_id, $filter['staff_id']);
        }
        $row = $this->rollup($actor->school_id)->where('r.month', $filter['month'])->where('r.status', 'finalized')
            ->when(isset($filter['staff_id']), fn (Builder $q) => $q->where('r.staff_id', $filter['staff_id']))
            ->selectRaw('COUNT(*) as finalized_count, COUNT(p.id) as paid_count, SUM(CASE WHEN a.net_paisa = 0 THEN 1 ELSE 0 END) as no_cash_count, SUM(a.base_paisa) as base_paisa, SUM(a.allowances_paisa) as allowances_paisa, SUM(a.deductions_paisa) as deductions_paisa, SUM(a.net_paisa) as net_paisa, SUM(CASE WHEN p.id IS NOT NULL THEN a.net_paisa ELSE 0 END) as paid_paisa')
            ->first();

        return ['month' => $filter['month'], 'currency' => 'PKR', 'finalized_count' => (int) $row->finalized_count,
            'paid_count' => (int) $row->paid_count, 'no_cash_count' => (int) $row->no_cash_count,
            'unpaid_count' => (int) $row->finalized_count - (int) $row->paid_count - (int) $row->no_cash_count,
            'base_paisa' => (int) $row->base_paisa, 'allowances_paisa' => (int) $row->allowances_paisa,
            'deductions_paisa' => (int) $row->deductions_paisa, 'net_paisa' => (int) $row->net_paisa, 'paid_paisa' => (int) $row->paid_paisa,
            'outstanding_paisa' => (int) $row->net_paisa - (int) $row->paid_paisa];
    }

    private function payment(School $school, User $current, object $run, array $data): array
    {
        abort_unless($run->status === 'finalized', 409, 'Finalize payroll before recording a salary payment.');
        $prior = StudentData::scoped('payroll_payment_records', $school->id)->where('run_id', $run->id)->first();
        if ($prior !== null) {
            abort_unless($prior->paid_on === $data['paid_on'] && $prior->reference === $data['reference']
                && (int) $prior->recorded_by === (int) $current->id, 409, 'Payment was already recorded. The existing record was not changed.');

            return $this->current($school->id, $run->id);
        }
        abort_if((int) $this->revision($school->id, $run)->net_paisa === 0, 409, 'There is no original cash payment due for this payroll.');
        abort_if(PayrollLedger::usesExtendedSettlement($school->id, $run->id), 409,
            'Use the settlement ledger for payroll with adjustments or settlement entries.');
        abort_unless((int) $run->version === $data['expected_version'], 409, 'Payroll changed. Reload the record before recording payment.');
        StudentData::require($data['paid_on'] >= $run->finalized_on && $data['paid_on'] <= StudentData::today($school),
            'paid_on', 'Enter the actual local payment date on or after finalization and no later than today.');
        StudentData::require(! PayrollLedger::externalReferenceUsed($school->id, $data['reference']),
            'reference', 'This payment reference was already recorded for this school.');
        StudentData::insert('payroll_payment_records', $school->id, [
            'run_id' => $run->id, 'recorded_by' => $current->id, 'paid_on' => $data['paid_on'], 'reference' => $data['reference'],
        ]);
        StudentData::update('payroll_runs', $school->id, $run->id, ['version' => (int) $run->version + 1]);
        Audit::record($school->id, $current->id, 'payroll.payment_recorded', 'payroll_run', $run->id);

        return $this->current($school->id, $run->id);
    }

    private function items(int $school, int $staff, string $month, object $structure): array
    {
        return [...PayrollCatalog::structureItems($school, $structure->id),
            ...$this->leave->payrollDeductions($school, $staff, $month, (int) $structure->base_paisa)];
    }

    private function matches(object $structure, object $revision, array $items): bool
    {
        return (int) $structure->id === (int) $revision->structure_id
            && self::canonical(json_decode($revision->items, true, flags: JSON_THROW_ON_ERROR)) === self::canonical($items);
    }

    /** MySQL JSON can reorder object keys. Ignore that order, but not the list order or scalar types. */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }

    private function snapshot(School $school, User $current, object $staff, object $structure, int $run, int $revision, int $runVersion, array $items): void
    {
        $totals = PayrollCatalog::totals((int) $structure->base_paisa, $items, allowNoCashDue: true);
        StudentData::insert('payroll_amount_revisions', $school->id, $totals + [
            'run_id' => $run, 'staff_id' => $staff->id, 'structure_id' => $structure->id, 'created_by' => $current->id,
            'revision' => $revision, 'run_version' => $runVersion, 'school_name' => $school->name, 'staff_name' => $staff->name, 'employee_no' => $staff->employee_no,
            'items' => json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
    }

    private function revision(int $school, object $run): object
    {
        $revision = StudentData::scoped('payroll_amount_revisions', $school)->where('run_id', $run->id)
            ->where('revision', $run->amount_revision)->first();
        abort_if($revision === null, 409, 'The payroll snapshot is unavailable. No changes were made.');

        return $revision;
    }

    private function rollup(int $school): Builder
    {
        return DB::table('payroll_runs as r')
            ->join('payroll_amount_revisions as a', fn (JoinClause $join) => $join->on('a.school_id', '=', 'r.school_id')
                ->on('a.run_id', '=', 'r.id')->on('a.staff_id', '=', 'r.staff_id')->on('a.revision', '=', 'r.amount_revision'))
            ->leftJoin('payroll_payment_records as p', fn (JoinClause $join) => $join->on('p.school_id', '=', 'r.school_id')
                ->on('p.run_id', '=', 'r.id'))
            ->where('r.school_id', $school);
    }

    private function current(int $school, int $id): array
    {
        $row = $this->rollup($school)->where('r.id', $id)->first(self::fields());
        abort_if($row === null, 404, 'Payroll record was not found in this school.');

        return self::project($row, $row->status === 'finalized' && PayrollLedger::usesExtendedSettlement($school, $id));
    }

    private static function fields(): array
    {
        return ['r.id', 'r.staff_id', 'r.month', 'r.status', 'r.version', 'r.amount_revision', 'r.finalized_on',
            'a.structure_id', 'a.school_name', 'a.staff_name', 'a.employee_no', 'a.base_paisa', 'a.allowances_paisa',
            'a.deductions_paisa', 'a.net_paisa', 'a.items', 'p.paid_on', 'p.reference as payment_reference'];
    }

    private static function project(object $row, bool $extended): array
    {
        $data = (array) $row;
        foreach (['id', 'staff_id', 'version', 'amount_revision', 'structure_id', 'base_paisa', 'allowances_paisa', 'deductions_paisa', 'net_paisa'] as $key) {
            $data[$key] = (int) $data[$key];
        }
        $data['items'] = json_decode($data['items'], true, flags: JSON_THROW_ON_ERROR);

        return $data + ['currency' => 'PKR', 'payment_status' => $row->paid_on === null ? 'unpaid' : 'paid',
            'uses_extended_settlement' => $extended];
    }
}
