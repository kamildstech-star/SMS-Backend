<?php

namespace App\Domain\HR;

use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class HrLeavePolicy
{
    public const MANAGE = 'hr.leave.policy';

    public function __construct(private readonly HrAccess $access) {}

    public function policies(User $actor, array $input): array
    {
        $this->access->allow($actor, self::MANAGE);
        $d = StudentData::validate($input, ['leave_type_id' => ['integer', 'min:1'], ...HrAccess::paging()]);
        $query = $this->policyRows($actor->school_id)->when(isset($d['leave_type_id']), fn ($q) => $q->where('p.leave_type_id', $d['leave_type_id']))
            ->orderByDesc('p.effective_on')->orderByDesc('p.id');

        return StudentData::page($query, $d, fn ($rows) => array_map(self::policyFields(...), $rows));
    }

    public function createPolicy(User $actor, array $input): array
    {
        $this->access->allow($actor, self::MANAGE);
        $d = StudentData::validate($input, [
            'leave_type_id' => StudentData::id(), 'effective_on' => [...StudentData::date(), 'before_or_equal:9999-12-31'],
            'track_balance' => ['required', 'boolean'], 'is_unpaid' => ['required', 'boolean'],
            'base_divisor' => ['nullable', 'integer', 'between:1,366'],
        ]);
        $unpaid = (bool) $d['is_unpaid'];
        $divisor = $d['base_divisor'] ?? null;
        StudentData::require($unpaid === ($divisor !== null), 'base_divisor',
            $unpaid ? 'Select the school-approved unpaid leave divisor.' : 'Leave the divisor empty when unpaid deductions are disabled.');

        return $this->access->write($actor, self::MANAGE, function (School $school, User $current) use ($d, $unpaid, $divisor) {
            $type = StudentData::find('hr_leave_types', $school->id, $d['leave_type_id']);
            StudentData::require((bool) $type->is_active, 'leave_type_id', 'Select an active leave type.');
            StudentData::require($d['effective_on'] >= StudentData::today($school), 'effective_on',
                'The effective date cannot precede today in the school timezone.');
            $last = StudentData::scoped('hr_leave_policies', $school->id)->where('leave_type_id', $type->id)
                ->orderByDesc('version')->first();
            abort_if($last !== null && $d['effective_on'] <= $last->effective_on, 409, 'Choose a date later than the last version of this policy.');
            $affected = $this->reservations($school->id)->where('s.leave_type_id', $type->id)->where('r.ends_on', '>=', $d['effective_on'])->exists();
            abort_if($affected, 409, 'Choose a date after existing reserved or approved leave using this policy.');

            $id = StudentData::insert('hr_leave_policies', $school->id, [
                'leave_type_id' => $type->id, 'version' => ((int) ($last->version ?? 0)) + 1, 'effective_on' => $d['effective_on'],
                'track_balance' => (bool) $d['track_balance'], 'is_unpaid' => $unpaid, 'base_divisor' => $divisor,
                'created_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'hr.leave.policy_configured', 'hr_leave_policies', $id);

            return self::policyFields($this->policyRows($school->id)->where('p.id', $id)->firstOrFail());
        });
    }

    public function grants(User $actor, array $input): array
    {
        $this->access->allow($actor, self::MANAGE);
        $d = StudentData::validate($input, [
            'year' => ['required', 'integer', 'between:1900,9999'], 'staff_id' => ['integer', 'min:1'],
            'leave_type_id' => ['integer', 'min:1'], ...HrAccess::paging(),
        ]);
        $q = $this->grantRows($actor->school_id)->where('g.year', $d['year'])
            ->when(isset($d['staff_id']), fn ($q) => $q->where('g.staff_id', $d['staff_id']))
            ->when(isset($d['leave_type_id']), fn ($q) => $q->where('g.leave_type_id', $d['leave_type_id']))
            ->orderBy('u.name')->orderBy('l.name')->orderBy('g.id');

        return StudentData::page($q, $d, fn ($rows) => array_map(self::grantFields(...), $rows));
    }

    public function setGrant(User $actor, array $input): array
    {
        $this->access->allow($actor, self::MANAGE);
        $d = StudentData::validate($input, [
            'staff_id' => StudentData::id(), 'leave_type_id' => StudentData::id(),
            'year' => ['required', 'integer', 'between:1900,9999'], 'total_days' => ['required', 'integer', 'between:0,366'],
            'expected_version' => ['required', 'integer', 'between:0,4294967294'],
        ]);
        $year = (int) $d['year'];
        $total = (int) $d['total_days'];
        StudentData::require($total <= CarbonImmutable::parse($year.'-01-01', 'UTC')->daysInYear, 'total_days',
            'Grant days cannot exceed the number of calendar days in that year.');

        return $this->access->write($actor, self::MANAGE, function (School $school, User $current) use ($d, $year, $total): array {
            $staff = StudentData::find('staff', $school->id, $d['staff_id']);
            $type = StudentData::find('hr_leave_types', $school->id, $d['leave_type_id']);
            StudentData::require($year >= (int) substr(StudentData::today($school), 0, 4), 'year', 'Completed entitlement years are read only.');
            StudentData::require((bool) $staff->is_active, 'staff_id', 'Select an active staff record.');
            StudentData::require((bool) $type->is_active, 'leave_type_id', 'Select an active leave type.');
            $configured = StudentData::scoped('hr_leave_policies', $school->id)->where('leave_type_id', $type->id)
                ->where('track_balance', true)->where('effective_on', '<=', $year.'-12-31')->exists();
            StudentData::require($configured, 'leave_type_id', 'Configure this leave type to track balances before granting days.');

            $previous = StudentData::scoped('hr_leave_grants', $school->id)->where('staff_id', $staff->id)
                ->where('leave_type_id', $type->id)->where('year', $year)->first();
            $version = (int) ($previous->version ?? 0);
            abort_unless($version === $d['expected_version'], 409, 'This entitlement changed. Reload the current grant before updating it.');
            if ($previous !== null) {
                $used = $this->usage($school->id, $previous->id);
                StudentData::require($total >= $used, 'total_days', 'The grant cannot be lower than approved and pending days.');
                if ($total === (int) $previous->total_days) {
                    return ['data' => self::grantFields($this->grantRows($school->id)->where('g.id', $previous->id)->firstOrFail()), 'created' => false];
                }
                StudentData::update('hr_leave_grants', $school->id, $previous->id, ['total_days' => $total, 'version' => $version + 1]);
                $grant = $previous->id;
            } else {
                $grant = StudentData::insert('hr_leave_grants', $school->id, [
                    'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'year' => $year, 'total_days' => $total, 'version' => 1,
                ]);
            }
            StudentData::insert('hr_leave_grant_revisions', $school->id, [
                'grant_id' => $grant, 'version' => $version + 1, 'total_days' => $total, 'changed_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'hr.leave.grant_recorded', 'hr_leave_grants', $grant, ['version' => $version + 1]);

            return ['data' => self::grantFields($this->grantRows($school->id)->where('g.id', $grant)->firstOrFail()), 'created' => $previous === null];
        });
    }

    /** Called only inside the school write lock, before a leave request is inserted. */
    public function snapshotFor(int $school, array $d): ?array
    {
        $scope = StudentData::scoped('hr_leave_policies', $school)->where('leave_type_id', $d['leave_type_id']);
        $start = $d['starts_on'];
        $end = $d['ends_on'];
        StudentData::require(! (clone $scope)->where('effective_on', '>', $start)->where('effective_on', '<=', $end)->exists(),
            'ends_on', 'Split this request at the leave policy change date.');
        $policy = $scope->where('effective_on', '<=', $start)->orderByDesc('effective_on')->first();
        if ($policy === null) {
            return null;
        }

        $days = self::days($start, $end);
        $grant = null;
        if ($policy->track_balance) {
            $year = (int) substr($start, 0, 4);
            StudentData::require((int) substr($end, 0, 4) === $year, 'ends_on', 'Split balance-tracked requests at the calendar year boundary.');
            $grant = StudentData::scoped('hr_leave_grants', $school)->where('staff_id', $d['staff_id'])
                ->where('leave_type_id', $d['leave_type_id'])->where('year', $year)->first();
            StudentData::require($grant !== null, 'leave_type_id', 'Record this employee’s leave grant for the requested year first.');
            StudentData::require($days <= (int) $grant->total_days - $this->usage($school, $grant->id),
                'ends_on', 'Approved and pending requests leave too few balance days.');
        }

        return ['staff_id' => $d['staff_id'], 'leave_type_id' => $d['leave_type_id'], 'policy_id' => $policy->id,
            'grant_id' => $grant?->id, 'charge_days' => $days];
    }

    /** Called only under the school write lock when approving an existing request. */
    public function assertApprovable(int $school, object $request): void
    {
        $evidence = StudentData::scoped('hr_leave_policy_snapshots', $school)->where('request_id', $request->id)->first();
        if ($evidence === null) {
            return;
        }
        $policy = StudentData::find('hr_leave_policies', $school, $evidence->policy_id);
        if ($policy->track_balance) {
            abort_if($evidence->grant_id === null, 409, 'The leave balance evidence is incomplete.');
            $grant = StudentData::find('hr_leave_grants', $school, $evidence->grant_id);
            abort_if($this->usage($school, $grant->id) > (int) $grant->total_days, 409, 'The grant no longer covers reserved days.');
        }
        if ($policy->is_unpaid) {
            $this->requireDivisor($policy->base_divisor);
            $closed = StudentData::scoped('payroll_runs', $school)->where('staff_id', $request->staff_id)
                ->where('status', 'finalized')->whereBetween('month', [substr($request->starts_on, 0, 7), substr($request->ends_on, 0, 7)])->exists();
            abort_if($closed, 409, 'A payroll month for this unpaid leave is already finalized. Review the correction with finance first.');
        }
    }

    /** Stable evidence projected into the separately reviewed payroll snapshot, under the school lock. */
    public function payrollDeductions(int $schoolId, int $staffId, string $month, int $basePaisa): array
    {
        abort_unless(preg_match('/\A(?:19[0-9]{2}|[2-9][0-9]{3})-(?:0[1-9]|1[0-2])(?:-01)?\z/D', $month) === 1
            && $basePaisa >= 1 && $basePaisa <= 10_000_000_000, 409, 'The payroll month or base amount is unavailable.');
        $period = CarbonImmutable::parse(substr($month, 0, 7).'-01', 'UTC');
        $from = $period->toDateString();
        $to = $period->endOfMonth()->toDateString();

        $rows = $this->reservations($schoolId)->where('r.staff_id', $staffId)->where('r.status', 'approved')
            ->where('r.starts_on', '<=', $to)->where('r.ends_on', '>=', $from)
            ->join('hr_leave_policies as p', fn (JoinClause $j) => $j->on('p.school_id', '=', 's.school_id')
                ->on('p.leave_type_id', '=', 's.leave_type_id')->on('p.id', '=', 's.policy_id'))
            ->where('p.is_unpaid', true)->orderBy('r.starts_on')->orderBy('r.id')
            ->get(['r.id', 'r.starts_on', 'r.ends_on', 'r.requested_by', 'r.reviewed_by', 'r.reviewed_at',
                's.policy_id', 's.grant_id', 's.charge_days', 'p.track_balance', 'p.base_divisor', 'p.effective_on']);

        $groups = [];
        $previousEnd = null;
        foreach ($rows as $leave) {
            $starts = max($from, $leave->starts_on);
            $ends = min($to, $leave->ends_on);
            $divisor = $this->requireDivisor($leave->base_divisor);
            abort_if($leave->reviewed_by === null || $leave->reviewed_at === null || (int) $leave->reviewed_by === (int) $leave->requested_by
                || $leave->starts_on < $leave->effective_on || ($leave->track_balance && $leave->grant_id === null)
                || (int) $leave->charge_days !== self::days($leave->starts_on, $leave->ends_on)
                || ($previousEnd !== null && $starts <= $previousEnd), 409, 'Unpaid leave review or date evidence is inconsistent.');
            $key = (int) $leave->policy_id;
            $groups[$key] ??= ['days' => 0, 'divisor' => $divisor, 'ids' => []];
            $groups[$key]['days'] += self::days($starts, $ends);
            $groups[$key]['ids'][] = (int) $leave->id;
            $previousEnd = $ends;
        }

        ksort($groups, SORT_NUMERIC);
        $components = [];
        foreach ($groups as $policyId => $group) {
            $amount = intdiv($basePaisa * $group['days'] + intdiv($group['divisor'], 2), $group['divisor']);
            sort($group['ids'], SORT_NUMERIC);
            $components[] = [
                'component_id' => null, 'code' => 'UNPAID-LEAVE-'.$policyId, 'name' => 'Unpaid leave',
                'kind' => 'deduction', 'amount_paisa' => $amount, 'source' => 'approved_unpaid_leave',
                'source_policy_id' => $policyId, 'source_request_ids' => $group['ids'],
                'source_calendar_days' => $group['days'], 'source_divisor' => $group['divisor'],
            ];
        }

        return $components;
    }

    private function requireDivisor(mixed $divisor): int
    {
        $integer = (int) $divisor;
        abort_unless($integer >= 1 && $integer <= 366, 409, 'The school’s unpaid leave deduction divisor is not configured.');

        return $integer;
    }

    private function usage(int $school, int $grant): int
    {
        return (int) $this->reservations($school)->where('s.grant_id', $grant)->sum('s.charge_days');
    }

    private function reservations(int $school): Builder
    {
        return DB::table('hr_leave_policy_snapshots as s')->join('hr_leave_requests as r', fn (JoinClause $j) => $j
            ->on('r.school_id', '=', 's.school_id')->on('r.staff_id', '=', 's.staff_id')
            ->on('r.leave_type_id', '=', 's.leave_type_id')->on('r.id', '=', 's.request_id'))
            ->where('s.school_id', $school)->whereIn('r.status', ['pending', 'approved']);
    }

    private function policyRows(int $school): Builder
    {
        return DB::table('hr_leave_policies as p')->join('hr_leave_types as l', fn (JoinClause $j) => $j
            ->on('l.school_id', '=', 'p.school_id')->on('l.id', '=', 'p.leave_type_id'))->where('p.school_id', $school)
            ->select(['p.id', 'p.leave_type_id', 'l.name as leave_type_name', 'p.effective_on', 'p.version', 'p.track_balance', 'p.is_unpaid', 'p.base_divisor']);
    }

    private function grantRows(int $school): Builder
    {
        $usage = $this->reservations($school)->whereNotNull('s.grant_id')->groupBy('s.grant_id')->select('s.grant_id')
            ->selectRaw("SUM(CASE WHEN r.status = 'pending' THEN s.charge_days ELSE 0 END) as pending_days")
            ->selectRaw("SUM(CASE WHEN r.status = 'approved' THEN s.charge_days ELSE 0 END) as approved_days");

        return DB::table('hr_leave_grants as g')->join('staff as u', fn (JoinClause $j) => $j->on('u.school_id', '=', 'g.school_id')->on('u.id', '=', 'g.staff_id'))
            ->join('hr_leave_types as l', fn (JoinClause $j) => $j->on('l.school_id', '=', 'g.school_id')->on('l.id', '=', 'g.leave_type_id'))
            ->leftJoinSub($usage, 'used', 'used.grant_id', '=', 'g.id')->where('g.school_id', $school)
            ->select(['g.id', 'g.staff_id', 'u.name as staff_name', 'g.leave_type_id', 'l.name as leave_type_name', 'g.year',
                'g.total_days', 'g.version', 'used.pending_days', 'used.approved_days']);
    }

    private static function policyFields(object $row): array
    {
        return StudentData::fields($row, ['id', 'leave_type_id', 'leave_type_name', 'effective_on', 'version']) + [
            'track_balance' => (bool) $row->track_balance, 'is_unpaid' => (bool) $row->is_unpaid,
            'base_divisor' => $row->base_divisor === null ? null : (int) $row->base_divisor,
        ];
    }

    private static function grantFields(object $row): array
    {
        return StudentData::fields($row, ['id', 'staff_id', 'staff_name', 'leave_type_id', 'leave_type_name', 'version']) + [
            'year' => (int) $row->year, 'total_days' => (int) $row->total_days, 'approved_days' => (int) $row->approved_days,
            'pending_days' => (int) $row->pending_days, 'remaining_days' => (int) $row->total_days - (int) $row->approved_days - (int) $row->pending_days,
        ];
    }

    private static function days(string $start, string $end): int
    {
        return (int) CarbonImmutable::parse($start, 'UTC')->diffInDays(CarbonImmutable::parse($end, 'UTC')) + 1;
    }
}
