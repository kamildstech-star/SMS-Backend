<?php

namespace App\Domain\HR;

use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class HrAttendance
{
    private const STATUS = ['required', 'in:present,absent,late,leave'];

    public function __construct(private readonly HrAccess $access) {}

    public function list(User $actor, array $input): array
    {
        $this->access->allow($actor, 'hr.attendance.view');
        $d = StudentData::validate($input, [
            'on' => ['date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            ...HrAccess::paging(),
        ]);
        $on = $d['on'] ?? StudentData::today($actor->school);
        $query = self::query($actor->school_id)->where('a.attendance_on', $on)->orderBy('s.name')->orderBy('a.id');

        return StudentData::page($query, $d, fn (array $items) => array_map(self::fields(...), $items));
    }

    public function create(User $actor, array $input): array
    {
        $this->access->allow($actor, 'hr.attendance.manage');
        $d = StudentData::validate($input, ['staff_id' => StudentData::id(), 'on' => StudentData::date(), 'status' => self::STATUS]);

        return $this->access->write($actor, 'hr.attendance.manage', function (School $school, User $current) use ($d) {
            $staff = StudentData::find('staff', $school->id, $d['staff_id']);
            StudentData::require((bool) $staff->is_active, 'staff_id', 'Select an active staff member.');
            StudentData::require($d['on'] <= StudentData::today($school), 'on', 'Attendance cannot be recorded for a future date.');
            $hire = StudentData::scoped('hr_staff_details', $school->id)->where('staff_id', $staff->id)->value('hired_on');
            StudentData::require($hire === null || $hire <= $d['on'], 'on', 'Attendance cannot precede the hire date.');
            abort_if(StudentData::scoped('hr_staff_attendance', $school->id)->where('staff_id', $staff->id)
                ->where('attendance_on', $d['on'])->exists(), 409, 'Attendance already exists for this employee and date.');
            $leave = $this->leaveFor($school->id, $staff->id, $d['on'], $d['status']);
            $id = StudentData::insert('hr_staff_attendance', $school->id, [
                'staff_id' => $staff->id, 'attendance_on' => $d['on'], 'status' => $d['status'],
                'leave_request_id' => $leave, 'recorded_by' => $current->id,
            ]);
            $this->revision($school, $current, $id, 1, $d['status'], null, $leave, null);

            return self::fields(self::query($school->id)->where('a.id', $id)->firstOrFail());
        });
    }

    public function correct(User $actor, int $id, array $input): array
    {
        $this->access->allow($actor, 'hr.attendance.manage');
        $d = StudentData::validate($input, [
            'expected_version' => ['required', 'integer', 'min:1'], 'status' => self::STATUS,
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        return $this->access->write($actor, 'hr.attendance.manage', function (School $school, User $current) use ($id, $d) {
            $before = StudentData::find('hr_staff_attendance', $school->id, $id);
            abort_unless((int) $before->version === $d['expected_version'], 409, 'Reload attendance before correcting it.');
            $leave = $this->leaveFor($school->id, $before->staff_id, $before->attendance_on, $d['status']);
            if ($before->status !== $d['status'] || $before->leave_request_id !== $leave) {
                $version = (int) $before->version + 1;
                StudentData::update('hr_staff_attendance', $school->id, $id, [
                    'status' => $d['status'], 'version' => $version, 'leave_request_id' => $leave,
                ]);
                $this->revision($school, $current, $id, $version, $d['status'], $before->status, $leave, $d['reason']);
            }

            return self::fields(self::query($school->id)->where('a.id', $id)->firstOrFail());
        });
    }

    private function leaveFor(int $school, int $staff, string $date, string $status): ?int
    {
        $leave = StudentData::scoped('hr_leave_requests', $school)->where('staff_id', $staff)
            ->where('status', 'approved')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->value('id');
        StudentData::require(($status === 'leave') === ($leave !== null), 'status',
            $leave === null ? 'Approve a leave request before recording Leave.' : 'Approved leave covers this date; record Leave.');

        return $leave === null ? null : (int) $leave;
    }

    private function revision(School $school, User $actor, int $id, int $version, string $status, ?string $previous, ?int $leave, ?string $reason): void
    {
        StudentData::insert('hr_attendance_revisions', $school->id, [
            'attendance_id' => $id, 'version' => $version, 'status' => $status, 'previous_status' => $previous,
            'leave_request_id' => $leave, 'reason' => $reason, 'changed_by' => $actor->id,
        ]);
        Audit::record($school->id, $actor->id, $previous === null ? 'hr.attendance.recorded' : 'hr.attendance.corrected',
            'hr_staff_attendance', $id, ['version' => $version]);
    }

    private static function query(int $school): Builder
    {
        return DB::table('hr_staff_attendance as a')
            ->join('staff as s', fn ($j) => $j->on('s.school_id', '=', 'a.school_id')->on('s.id', '=', 'a.staff_id'))
            ->where('a.school_id', $school)
            ->select(['a.id', 's.id as staff_id', 's.name as staff_name', 's.employee_no', 'a.attendance_on as on',
                'a.status', 'a.version', 'a.leave_request_id']);
    }

    private static function fields(object $row): array
    {
        return StudentData::fields($row, ['id', 'staff_id', 'staff_name', 'employee_no', 'on', 'status', 'version', 'leave_request_id']);
    }
}
