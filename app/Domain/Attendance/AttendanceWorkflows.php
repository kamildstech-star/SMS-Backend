<?php

namespace App\Domain\Attendance;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AttendanceWorkflows
{
    private const LEAVE = 'student_leave_requests';

    private const AMENDMENTS = 'student_attendance_amendments';

    private const RECORDS = 'student_attendance_records';

    private const OFFICIAL = ['submitted', 'locked'];

    private const MARKS = ['present', 'absent', 'late', 'leave'];

    private const COMMON_FIELDS = [
        'id', 'status', 'version', 'reason', 'requested_by', 'reviewed_by', 'decision_reason',
        'reviewed_at', 'created_at', 'updated_at', 'year_id', 'year_class_id', 'section_id',
        'student_id', 'student_name', 'admission_no', 'year_name', 'class_name', 'section_name',
    ];

    public function __construct(private readonly AccessAdministration $access) {}

    public function leaveRequests(User $actor, array $filters): array
    {
        AttendanceAccess::require($actor);
        $query = $this->leaveQuery($actor);
        foreach (['year_id', 'section_id', 'student_id', 'status'] as $column) {
            if (isset($filters[$column])) {
                $query->where('leave_requests.'.$column, $filters[$column]);
            }
        }

        return StudentData::page($query->orderByDesc('leave_requests.id'), $filters,
            fn (array $rows) => array_map(fn (object $row) => $this->leaveProjection($row, $actor), $rows));
    }

    public function requestLeave(User $actor, array $input): array
    {
        return $this->access->write($actor, function (School $school, User $current) use ($input): array {
            AttendanceAccess::require($current, 'attendance.leave.request');
            $data = StudentData::validate($input, [
                'enrollment_id' => StudentData::id(),
                'starts_on' => StudentData::date(),
                'ends_on' => [...StudentData::date(), 'after_or_equal:starts_on'],
                'reason' => self::reason(),
            ]);
            $placements = StudentData::scoped('enrollment_placements', $school->id)
                ->where('enrollment_id', $data['enrollment_id'])
                ->where('starts_on', '<=', $data['starts_on'])
                ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $data['starts_on']))
                ->limit(2)->get();
            $placement = $placements->first();
            abort_if($placement === null, 404, 'No enrollment placement is available on the requested start date.');
            $year = $this->leaveScope($current, $placement, $data['starts_on'], $data['ends_on']);
            abort_unless($placements->count() === 1, 409, 'Overlapping enrollment placements must be resolved before recording leave.');
            abort_if($year->year_status === 'closed', 409, 'This academic year is closed. No new leave can be requested.');
            $this->placementCovers($placement, $year, $data['starts_on'], $data['ends_on']);
            $overlap = StudentData::scoped(self::LEAVE, $school->id)->where('student_id', $placement->student_id)
                ->whereIn('status', ['requested', 'approved'])
                ->where('starts_on', '<=', $data['ends_on'])->where('ends_on', '>=', $data['starts_on'])->exists();
            abort_if($overlap, 409, 'This student already has pending or approved leave overlapping these dates.');

            $id = StudentData::insert(self::LEAVE, $school->id, [
                'year_id' => $placement->year_id, 'year_class_id' => $placement->year_class_id,
                'section_id' => $placement->section_id, 'enrollment_id' => $placement->enrollment_id,
                'student_id' => $placement->student_id, 'placement_id' => $placement->id,
                'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'],
                'reason' => $data['reason'], 'requested_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'attendance.leave.requested', self::LEAVE, $id, [
                'placement_id' => (int) $placement->id,
            ]);

            return $this->leaveResult($current, $id);
        });
    }

    public function reviewLeave(User $actor, int $id, string $action, array $input): array
    {
        return $this->access->write($actor, function (School $school, User $current) use ($id, $action, $input): array {
            AttendanceAccess::require($current, 'attendance.leave.review');
            $request = StudentData::find(self::LEAVE, $school->id, $id);
            $year = $this->leaveScope($current, $request, $request->starts_on, $request->ends_on);
            $data = $this->decision($current, $request, $action, $input);
            if ($data === null) {
                return $this->leaveResult($current, $id) + ['replayed' => true];
            }

            if ($data['status'] === 'approved') {
                abort_if($year->year_status === 'closed', 409, 'This academic year is closed. Leave can no longer be approved.');
                $placement = StudentData::find('enrollment_placements', $school->id, (int) $request->placement_id);
                $this->placementCovers($placement, $year, $request->starts_on, $request->ends_on, true);
            }

            // Approval is advisory to a valid roster; it never changes an attendance record.
            StudentData::update(self::LEAVE, $school->id, $id, $data);
            Audit::record($school->id, $current->id, 'attendance.leave.'.$data['status'], self::LEAVE, $id, [
                'placement_id' => (int) $request->placement_id,
            ]);

            return $this->leaveResult($current, $id);
        });
    }

    public function amendments(User $actor, array $filters): array
    {
        $query = $this->amendmentQuery($actor);
        foreach (['year_id', 'section_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where('s.'.$column, $filters[$column]);
            }
        }
        if (isset($filters['status'])) {
            $query->where('amendments.status', $filters['status']);
        }

        return StudentData::page($query->orderByDesc('amendments.id'), $filters,
            fn (array $rows) => array_map(fn (object $row) => $this->amendmentProjection($row, $actor), $rows));
    }

    public function requestAmendment(User $actor, int $recordId, array $input): array
    {
        return $this->access->write($actor, function (School $school, User $current) use ($recordId, $input): array {
            AttendanceAccess::require($current, 'attendance.correct');
            $record = $this->officialRecord($current, $recordId);
            $data = StudentData::validate($input, [
                'expected_record_version' => StudentData::id(),
                'new_status' => ['required', 'in:'.implode(',', self::MARKS)],
                'reason' => self::reason(),
            ]);
            abort_if((int) $record->version !== (int) $data['expected_record_version'], 409, 'This attendance record has changed. Reload before requesting a correction.');
            StudentData::require($record->status !== $data['new_status'], 'new_status', 'Select a different attendance status.');
            $pending = StudentData::scoped(self::AMENDMENTS, $school->id)
                ->where('record_id', $recordId)->where('status', 'requested')->exists();
            abort_if($pending, 409, 'A correction is already awaiting review for this attendance record.');

            $id = StudentData::insert(self::AMENDMENTS, $school->id, [
                'record_id' => $recordId, 'expected_record_version' => (int) $record->version,
                'old_status' => $record->status, 'new_status' => $data['new_status'],
                'reason' => $data['reason'], 'requested_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'attendance.amendment.requested', self::AMENDMENTS, $id, [
                'record_id' => $recordId, 'old_status' => $record->status, 'new_status' => $data['new_status'],
            ]);

            return $this->amendmentResult($current, $id);
        });
    }

    public function reviewAmendment(User $actor, int $id, string $action, array $input): array
    {
        return $this->access->write($actor, function (School $school, User $current) use ($id, $action, $input): array {
            AttendanceAccess::require($current, 'attendance.correct.review');
            $request = StudentData::find(self::AMENDMENTS, $school->id, $id);
            $record = $this->officialRecord($current, (int) $request->record_id);
            $data = $this->decision($current, $request, $action, $input);
            if ($data === null) {
                return $this->amendmentResult($current, $id) + ['replayed' => true];
            }

            if ($data['status'] === 'approved') {
                $this->applyAmendment($school, $record, $request);
            }
            StudentData::update(self::AMENDMENTS, $school->id, $id, $data);
            Audit::record($school->id, $current->id, 'attendance.amendment.'.$data['status'], self::AMENDMENTS, $id, [
                'record_id' => (int) $record->id, 'old_status' => $request->old_status, 'new_status' => $request->new_status,
            ]);

            return $this->amendmentResult($current, $id);
        });
    }

    private function applyAmendment(School $school, object $record, object $request): void
    {
        abort_if((int) $record->version !== (int) $request->expected_record_version || $record->status !== $request->old_status,
            409, 'The attendance record has changed. Reject this stale request and open a new one.');
        $next = (int) $record->version + 1;
        // This explicit, separately approved action is permitted even after academic-year closure.
        // Preserve the immutable original mark, note and marker; the workflow itself stores the reason.
        StudentData::update(self::RECORDS, $school->id, (int) $record->id, [
            'status' => $request->new_status, 'version' => $next,
        ]);

        if ($request->new_status === 'absent' || $record->status === 'absent') {
            AttendanceEvents::record($school->id, (int) $record->session_id, (int) $record->id, $next,
                $request->new_status === 'absent' ? 'absence.recorded' : 'absence.corrected');
        }
    }

    private function officialRecord(User $actor, int $recordId): object
    {
        $record = DB::table(self::RECORDS.' as rec')
            ->join('attendance_sessions as s', fn ($j) => $j->on('s.school_id', '=', 'rec.school_id')->on('s.id', '=', 'rec.session_id'))
            ->where('rec.school_id', $actor->school_id)->where('rec.id', $recordId)
            ->first(['rec.*', 's.status as session_status']);
        abort_if($record === null, 404, 'Attendance record not found in this school.');
        AttendanceAccess::section($actor, (int) $record->year_id, (int) $record->section_id, $record->attendance_date);
        abort_unless(in_array($record->session_status, self::OFFICIAL, true)
            && in_array($record->status, self::MARKS, true) && in_array($record->original_status, self::MARKS, true),
            409, 'Only submitted or locked attendance can be corrected.');

        return $record;
    }

    private function leaveScope(User $actor, object $context, string $start, string $through): object
    {
        $year = AttendanceAccess::section($actor, (int) $context->year_id, (int) $context->section_id, $start);
        abort_unless(AttendanceAccess::covers($actor, (int) $context->year_id, (int) $context->section_id, $start, $through),
            403, 'A single homeroom assignment must cover the entire leave interval.');

        return $year;
    }

    private function placementCovers(object $placement, object $year, string $start, string $through, bool $review = false): void
    {
        $valid = $start >= $year->year_starts_on && $through < $year->year_ends_on
            && $start >= $placement->starts_on && ($placement->ends_on === null || $through < $placement->ends_on);
        $message = 'The complete leave interval must be inside one placement and academic year.';
        if ($review) {
            abort_unless($valid, 409, 'This placement no longer covers the full interval. Reject the request and record a new one if appropriate.');
        } else {
            StudentData::require($valid, 'ends_on', $message);
        }
    }

    private function decision(User $current, object $request, string $action, array $input): ?array
    {
        abort_unless(in_array($action, ['approve', 'reject'], true), 404);
        abort_if((int) $request->requested_by === $current->id, 403, 'A different authorized staff member must review this request.');
        $data = StudentData::validate($input, [
            'expected_version' => StudentData::id(),
            'reason' => self::reason($action === 'reject'),
        ]);
        $next = $action === 'approve' ? 'approved' : 'rejected';
        $reason = $data['reason'] ?? null;

        if ($request->status !== 'requested') {
            abort_unless($request->status === $next && $request->decision_reason === $reason
                && (int) $request->reviewed_by === $current->id
                && (int) $request->version === $data['expected_version'] + 1, 409, 'This request has already been reviewed.');

            return null;
        }
        abort_if((int) $request->version !== $data['expected_version'], 409, 'This request changed. Reload before making a decision.');

        return [
            'status' => $next, 'version' => (int) $request->version + 1,
            'decision_reason' => $reason, 'reviewed_by' => $current->id, 'reviewed_at' => now(),
        ];
    }

    private function leaveQuery(User $actor): Builder
    {
        $query = DB::table(self::LEAVE.' as leave_requests')
            ->join('students as student', fn ($j) => $j->on('student.school_id', '=', 'leave_requests.school_id')->on('student.id', '=', 'leave_requests.student_id'))
            ->join('enrollment_placements as p', fn ($j) => $j->on('p.school_id', '=', 'leave_requests.school_id')->on('p.id', '=', 'leave_requests.placement_id'))
            ->join('sections as sec', fn ($j) => $j->on('sec.school_id', '=', 'leave_requests.school_id')->on('sec.id', '=', 'leave_requests.section_id'))
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'sec.school_id')->on('yc.id', '=', 'sec.year_class_id'))
            ->join('classes as c', fn ($j) => $j->on('c.school_id', '=', 'yc.school_id')->on('c.id', '=', 'yc.class_id'))
            ->join('academic_years as ay', fn ($j) => $j->on('ay.school_id', '=', 'leave_requests.school_id')->on('ay.id', '=', 'leave_requests.year_id'))
            ->where('leave_requests.school_id', $actor->school_id)
            ->select('leave_requests.*', 'student.name as student_name', 'student.admission_no')
            ->selectRaw('coalesce(p.year_name_snapshot, ay.name) as year_name')
            ->selectRaw('coalesce(p.class_name_snapshot, c.name) as class_name')
            ->selectRaw('coalesce(p.section_name_snapshot, sec.name) as section_name');

        if (! AttendanceAccess::all($actor)) {
            $query->whereExists(AttendanceAccess::assignments($actor)
                ->whereColumn('a.year_id', 'leave_requests.year_id')->whereColumn('a.section_id', 'leave_requests.section_id')
                ->whereColumn('a.starts_on', '<=', 'leave_requests.starts_on')
                ->where(fn (Builder $q) => $q->whereNull('a.ends_on')->orWhereColumn('a.ends_on', '>', 'leave_requests.ends_on')));
        }

        return $query;
    }

    private function amendmentQuery(User $actor): Builder
    {
        $query = DB::table(self::AMENDMENTS.' as amendments')
            ->join(self::RECORDS.' as rec', fn ($j) => $j->on('rec.school_id', '=', 'amendments.school_id')->on('rec.id', '=', 'amendments.record_id'))
            ->join('attendance_sessions as s', fn ($j) => $j->on('s.school_id', '=', 'rec.school_id')->on('s.id', '=', 'rec.session_id'))
            ->whereIn('s.status', self::OFFICIAL)
            ->select('amendments.*', 'rec.student_id', 'rec.student_name', 'rec.admission_no', 's.attendance_date',
                's.id as session_id', 's.year_id', 's.year_name', 's.year_class_id', 's.section_id', 's.class_name', 's.section_name');

        return AttendanceAccess::scopeSessions($query, $actor, 's');
    }

    private function leaveResult(User $actor, int $id): array
    {
        $row = $this->leaveQuery($actor)->where('leave_requests.id', $id)->first();
        abort_if($row === null, 404);

        return $this->leaveProjection($row, $actor);
    }

    private function amendmentResult(User $actor, int $id): array
    {
        $row = $this->amendmentQuery($actor)->where('amendments.id', $id)->first();
        abort_if($row === null, 404);

        return $this->amendmentProjection($row, $actor);
    }

    private function leaveProjection(object $row, User $actor): array
    {
        $data = $this->projection($row, ['enrollment_id', 'placement_id', 'starts_on', 'ends_on']);
        if (! $actor->allows('attendance.leave.request') && ! $actor->allows('attendance.leave.review')) {
            $data['reason'] = $data['decision_reason'] = null;
        }

        return $data;
    }

    private function amendmentProjection(object $row, User $actor): array
    {
        $data = $this->projection($row, ['record_id', 'session_id', 'expected_record_version', 'old_status', 'new_status', 'attendance_date']);
        $data['date'] = $row->attendance_date;
        $data['expected_record_version'] = (int) $row->expected_record_version;
        if (! $actor->allows('attendance.correct') && ! $actor->allows('attendance.correct.review')) {
            $data['reason'] = $data['decision_reason'] = null;
        }

        return $data;
    }

    private function projection(object $row, array $extra): array
    {
        $data = StudentData::fields($row, [...self::COMMON_FIELDS, ...$extra]);
        $data['requested_by'] = (int) $row->requested_by;
        $data['reviewed_by'] = $row->reviewed_by === null ? null : (int) $row->reviewed_by;

        return $data;
    }

    private static function reason(bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'not_regex:/^\s*$/u', 'max:500'];
    }
}
