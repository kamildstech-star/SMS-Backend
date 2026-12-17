<?php

namespace App\Domain\HR;

use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class HrLeave
{
    public function __construct(private readonly HrAccess $access, private readonly HrLeavePolicy $policy) {}

    public function list(User $actor, array $input): array
    {
        $this->access->allow($actor, 'hr.leave.view');
        $d = StudentData::validate($input, [
            'staff_id' => ['integer', 'min:1'], 'status' => ['in:pending,approved,rejected'], ...HrAccess::paging(),
        ]);
        $q = self::query($actor->school_id)
            ->when(isset($d['staff_id']), fn (Builder $q) => $q->where('r.staff_id', $d['staff_id']))
            ->when(isset($d['status']), fn (Builder $q) => $q->where('r.status', $d['status']))
            ->orderByDesc('r.starts_on')->orderByDesc('r.id');

        return StudentData::page($q, $d, fn (array $items) => array_map(self::fields(...), $items));
    }

    public function create(User $actor, array $input): array
    {
        $this->access->allow($actor, 'hr.leave.manage');
        $d = StudentData::validate($input, [
            'staff_id' => StudentData::id(), 'leave_type_id' => StudentData::id(), 'starts_on' => StudentData::date(),
            'ends_on' => [...StudentData::date(), 'after_or_equal:starts_on'], 'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        StudentData::require(CarbonImmutable::parse($d['starts_on'], 'UTC')->diffInDays(CarbonImmutable::parse($d['ends_on'], 'UTC')) < 90,
            'ends_on', 'Use a maximum of 90 calendar days per request.');

        return $this->access->write($actor, 'hr.leave.manage', function (School $school, User $current) use ($d) {
            $this->requireEligible($school->id, $d['staff_id'], $d['leave_type_id'], $d['starts_on']);
            abort_if($this->overlap($school->id, $d['staff_id'], $d['starts_on'], $d['ends_on'])
                ->whereIn('status', ['pending', 'approved'])->exists(), 409, 'The employee already has overlapping pending or approved leave.');
            $snapshot = $this->policy->snapshotFor($school->id, $d);
            $id = StudentData::insert('hr_leave_requests', $school->id, $d + ['requested_by' => $current->id]);
            if ($snapshot !== null) {
                StudentData::insert('hr_leave_policy_snapshots', $school->id, $snapshot + ['request_id' => $id]);
            }
            Audit::record($school->id, $current->id, 'hr.leave.requested', 'hr_leave_requests', $id);

            return self::fields(self::query($school->id)->where('r.id', $id)->firstOrFail());
        });
    }

    public function review(User $actor, int $id, array $input): array
    {
        $this->access->allow($actor, 'hr.leave.approve');
        $d = StudentData::validate($input, [
            'expected_version' => ['required', 'integer', 'min:1'], 'status' => ['required', 'in:approved,rejected'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return $this->access->write($actor, 'hr.leave.approve', function (School $school, User $current) use ($d, $id) {
            $record = StudentData::find('hr_leave_requests', $school->id, $id);
            $staff = StudentData::find('staff', $school->id, $record->staff_id);
            abort_if((int) $record->requested_by === (int) $current->id
                || ($staff->user_id !== null && (int) $staff->user_id === (int) $current->id),
                403, 'A different authorized user must review the request.');
            abort_unless($record->status === 'pending' && (int) $record->version === $d['expected_version'],
                409, 'Reload the request; only its current pending version can be reviewed.');
            if ($d['status'] === 'approved') {
                $this->policy->assertApprovable($school->id, $record);
                $this->requireEligible($school->id, $record->staff_id, $record->leave_type_id, $record->starts_on);
                abort_if($this->overlap($school->id, $record->staff_id, $record->starts_on, $record->ends_on)
                    ->where('status', 'approved')->where('id', '!=', $id)->exists(), 409, 'The employee has overlapping approved leave.');
                abort_if(StudentData::scoped('hr_staff_attendance', $school->id)->where('staff_id', $record->staff_id)
                    ->whereBetween('attendance_on', [$record->starts_on, $record->ends_on])->whereIn('status', ['present', 'late'])->exists(),
                    409, 'Resolve any conflicting recorded presence before approving leave.');
            }
            StudentData::update('hr_leave_requests', $school->id, $id, [
                'status' => $d['status'], 'version' => (int) $record->version + 1,
                'review_reason' => $d['reason'], 'reviewed_at' => now(), 'reviewed_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'hr.leave.'.$d['status'], 'hr_leave_requests', $id);

            return self::fields(self::query($school->id)->where('r.id', $id)->firstOrFail());
        });
    }

    private function requireEligible(int $school, int $staffId, int $typeId, string $start): void
    {
        $staff = StudentData::find('staff', $school, $staffId);
        $type = StudentData::find('hr_leave_types', $school, $typeId);
        $hire = StudentData::scoped('hr_staff_details', $school)->where('staff_id', $staffId)->value('hired_on');
        StudentData::require((bool) $staff->is_active, 'staff_id', 'Select an active staff record.');
        StudentData::require((bool) $type->is_active, 'leave_type_id', 'Select an active leave type.');
        StudentData::require($hire === null || $hire <= $start, 'starts_on', 'Leave cannot precede the hire date.');
    }

    private function overlap(int $school, int $staff, string $start, string $end): Builder
    {
        return StudentData::scoped('hr_leave_requests', $school)->where('staff_id', $staff)
            ->where('starts_on', '<=', $end)->where('ends_on', '>=', $start);
    }

    private static function query(int $school): Builder
    {
        return DB::table('hr_leave_requests as r')
            ->join('staff as s', fn ($j) => $j->on('s.school_id', '=', 'r.school_id')->on('s.id', '=', 'r.staff_id'))
            ->join('hr_leave_types as l', fn ($j) => $j->on('l.school_id', '=', 'r.school_id')->on('l.id', '=', 'r.leave_type_id'))
            ->leftJoin('hr_leave_policy_snapshots as p', fn ($j) => $j->on('p.school_id', '=', 'r.school_id')
                ->on('p.staff_id', '=', 'r.staff_id')->on('p.leave_type_id', '=', 'r.leave_type_id')->on('p.request_id', '=', 'r.id'))
            ->where('r.school_id', $school)
            ->select(['r.id', 'r.staff_id', 's.name as staff_name', 'r.leave_type_id', 'l.name as leave_type_name',
                'r.starts_on', 'r.ends_on', 'r.reason', 'r.status', 'r.review_reason', 'r.version', 'p.policy_id', 'p.charge_days']);
    }

    private static function fields(object $row): array
    {
        return StudentData::fields($row, ['id', 'staff_id', 'staff_name', 'leave_type_id', 'leave_type_name',
            'starts_on', 'ends_on', 'reason', 'status', 'review_reason', 'version', 'policy_id'])
            + ['charge_days' => $row->charge_days === null ? null : (int) $row->charge_days];
    }
}
