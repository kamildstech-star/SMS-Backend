<?php

namespace App\Domain\HR;

use App\Domain\Academics\AcademicIntegrity;
use App\Domain\Academics\AcademicResource;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class HrDirectory
{
    private const CATALOGS = [
        'departments' => 'hr_departments', 'designations' => 'hr_designations', 'leave-types' => 'hr_leave_types',
    ];

    public function __construct(private readonly HrAccess $access, private readonly AcademicIntegrity $academic) {}

    public function catalog(User $actor, string $key): array
    {
        $table = self::CATALOGS[$key];
        $this->access->allow($actor, $key === 'leave-types' ? 'hr.leave.view' : 'hr.staff.view');

        return StudentData::scoped($table, $actor->school_id)->orderBy('name')->orderBy('id')
            ->get(['id', 'code', 'name', 'is_active'])->map(self::catalogFields(...))->all();
    }

    public function saveCatalog(User $actor, string $key, ?int $id, array $input): array
    {
        $table = self::CATALOGS[$key];
        $permission = $key === 'leave-types' ? 'hr.leave.manage' : 'hr.staff.manage';
        $this->access->allow($actor, $permission);
        $d = StudentData::validate($input, [
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'is_active' => ['boolean'],
        ], partial: $id !== null);
        StudentData::require($d !== [], 'name', 'Make at least one change.');

        return $this->access->write($actor, $permission, function (School $school, User $current) use ($d, $table, $id) {
            $row = $id === null ? null : StudentData::find($table, $school->id, $id);
            $values = $d;
            if (isset($values['code'])) {
                $values['code'] = strtoupper($values['code']);
                $duplicate = StudentData::scoped($table, $school->id)->where('code', $values['code'])
                    ->when($id !== null, fn (Builder $q) => $q->where('id', '!=', $id))->exists();
                StudentData::require(! $duplicate, 'code', 'This code is already used in this school.');
            }
            if ($row?->is_active && array_key_exists('is_active', $values) && ! $values['is_active'] && $table === 'hr_leave_types') {
                abort_if(StudentData::scoped('hr_leave_requests', $school->id)->where('leave_type_id', $id)->where('status', 'pending')->exists(),
                    409, 'Review pending requests before retiring this leave type.');
            }
            if ($id === null) {
                abort_if(StudentData::scoped($table, $school->id)->count() >= 500, 409, 'This catalog has reached the 500 record limit.');
                $id = StudentData::insert($table, $school->id, $values);
                $action = 'created';
            } else {
                StudentData::update($table, $school->id, $id, $values);
                $action = 'updated';
            }
            Audit::record($school->id, $current->id, 'hr.catalog.'.$action, $table, $id, ['fields' => array_keys($values)]);

            return self::catalogFields(StudentData::find($table, $school->id, $id));
        });
    }

    public function staff(User $actor, array $input): array
    {
        $this->access->allow($actor, 'hr.staff.view');
        $d = StudentData::validate($input, ['q' => ['nullable', 'string', 'max:100'], ...HrAccess::paging()]);
        $q = self::staffQuery($actor->school_id);
        StudentData::search($q, ['s.name', 's.employee_no'], $d['q'] ?? null);

        return StudentData::page($q->orderBy('s.name')->orderBy('s.id'), $d, fn (array $items) => array_map(self::staffFields(...), $items));
    }

    public function saveStaff(User $actor, ?int $id, array $input): array
    {
        $this->access->allow($actor, 'hr.staff.manage');
        $d = StudentData::validate($input, [
            'name' => ['required', 'string', 'max:160'],
            'employee_no' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'is_teaching_eligible' => ['required', 'boolean'], 'is_active' => ['boolean'],
            'department_id' => ['nullable', 'integer', 'min:1'], 'designation_id' => ['nullable', 'integer', 'min:1'],
            'hired_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
        ], partial: $id !== null);
        StudentData::require($d !== [], 'name', 'Make at least one change.');

        return $this->access->write($actor, 'hr.staff.manage', function (School $school, User $current) use ($d, $id) {
            $existing = $id === null ? null : StudentData::find('staff', $school->id, $id);
            $meta = $id === null ? null : StudentData::scoped('hr_staff_details', $school->id)->where('staff_id', $id)->first();
            $base = Arr::only($d, ['name', 'employee_no', 'is_teaching_eligible', 'is_active']);
            if (isset($base['employee_no'])) {
                $base['employee_no'] = strtoupper(Str::squish($base['employee_no']));
                StudentData::require($existing === null || $base['employee_no'] === $existing->employee_no,
                    'employee_no', 'Existing employee numbers are retained for history.');
            }
            $together = $base + ($existing ? (array) $existing : ['is_active' => true, 'user_id' => null]);
            $together['user_id'] = isset($together['user_id']) ? (int) $together['user_id'] : null;
            $this->academic->check(AcademicResource::Staff, $school->id, $together, $existing);
            if ($id !== null && $existing->is_active && ! $together['is_active']) {
                abort_if(StudentData::scoped('hr_leave_requests', $school->id)->where('staff_id', $id)
                    ->where('status', 'pending')->exists(), 409, 'Review this employee’s pending requests before deactivation.');
            }
            $detail = Arr::only($d, ['department_id', 'designation_id', 'hired_on']);
            foreach (['department_id' => 'hr_departments', 'designation_id' => 'hr_designations'] as $field => $table) {
                if (isset($detail[$field]) && $detail[$field] !== ($meta->$field ?? null)) {
                    $valid = StudentData::scoped($table, $school->id)->where('id', $detail[$field])->where('is_active', true)->exists();
                    StudentData::require($valid, $field, 'Select an active record from this school.');
                }
            }
            if ($id !== null && isset($detail['hired_on'])) {
                $earliestAttendance = StudentData::scoped('hr_staff_attendance', $school->id)->where('staff_id', $id)->min('attendance_on');
                $earliestLeave = StudentData::scoped('hr_leave_requests', $school->id)->where('staff_id', $id)
                    ->whereIn('status', ['approved', 'pending'])->min('starts_on');
                $date = $detail['hired_on'];
                $earliestFinalPayroll = StudentData::scoped('payroll_runs', $school->id)->where('staff_id', $id)
                    ->where('status', 'finalized')->min('month');
                StudentData::require($earliestFinalPayroll === null || substr($date, 0, 7) <= $earliestFinalPayroll,
                    'hired_on', 'The hire date cannot exclude finalized payroll.');
                StudentData::require(($earliestLeave === null || $date <= $earliestLeave) && ($earliestAttendance === null || $date <= $earliestAttendance),
                    'hired_on', 'The hire date cannot exclude existing attendance or leave records.');
            }
            if ($id === null) {
                $id = StudentData::insert('staff', $school->id, $base);
                $action = 'created';
            } else {
                if ($base !== []) {
                    StudentData::update('staff', $school->id, $id, $base);
                }
                $action = 'updated';
            }
            if ($detail !== []) {
                if ($meta === null) {
                    StudentData::insert('hr_staff_details', $school->id, $detail + ['staff_id' => $id]);
                } else {
                    StudentData::update('hr_staff_details', $school->id, $meta->id, $detail);
                }
            }

            Audit::record($school->id, $current->id, 'hr.staff.'.$action, 'staff', $id, ['fields' => array_keys($d)]);

            return self::staffFields(self::staffQuery($school->id)->where('s.id', $id)->firstOrFail());
        });
    }

    private static function staffQuery(int $school): Builder
    {
        return DB::table('staff as s')->leftJoin('hr_staff_details as b', fn ($j) => $j
            ->on('b.school_id', '=', 's.school_id')->on('b.staff_id', '=', 's.id'))
            ->where('s.school_id', $school)->select(['s.id', 's.name', 's.employee_no', 's.is_active', 's.is_teaching_eligible',
                'b.department_id', 'b.designation_id', 'b.hired_on']);
    }

    private static function staffFields(object $row): array
    {
        $d = StudentData::fields($row, ['id', 'name', 'employee_no', 'is_active', 'is_teaching_eligible', 'department_id', 'designation_id', 'hired_on']);
        $d['is_active'] = (bool) $d['is_active'];
        $d['is_teaching_eligible'] = (bool) $d['is_teaching_eligible'];

        return $d;
    }

    private static function catalogFields(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'code' => $row->code, 'is_active' => (bool) $row->is_active];
    }
}
