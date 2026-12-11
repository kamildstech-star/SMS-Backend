<?php

namespace App\Domain\Attendance;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AttendanceRegisters
{
    private const SESSIONS = 'attendance_sessions';

    private const RECORDS = 'student_attendance_records';

    private const CONTEXT = 'daily';

    private const STATUSES = 'present,absent,late,leave';

    private const TARGET = ['year_id', 'year_class_id', 'section_id', 'attendance_date', 'context_code'];

    public function __construct(private readonly AccessAdministration $writes, private readonly AttendanceRoster $roster) {}

    public function register(User $actor, array $input): array
    {
        AttendanceAccess::require($actor);
        $data = StudentData::validate($input, $this->selectionRules());

        return DB::transaction(function () use ($actor, $data): array {
            $scope = AttendanceAccess::section($actor, $data['year_id'], $data['section_id'], $data['date']);
            $this->withinYear($scope, $data['date']);
            $session = $this->byDate($actor->school_id, $scope, $data['date'])->first();

            return $this->envelope($actor->school, $scope, $data['date'], $session);
        });
    }

    public function sessions(User $actor, array $input): array
    {
        AttendanceAccess::require($actor);
        $filters = StudentData::validate($input, [
            'year_id' => ['integer', 'min:1'], 'section_id' => ['integer', 'min:1'],
            'date' => ['date_format:Y-m-d'], 'from' => ['date_format:Y-m-d'], 'to' => ['date_format:Y-m-d'],
            'status' => ['in:draft,submitted,locked'],
            'page' => ['integer', 'between:1,1000000'], 'per_page' => ['integer', 'between:1,100'],
        ], partial: true);
        StudentData::require(! isset($filters['from'], $filters['to']) || $filters['from'] <= $filters['to'],
            'to', 'Enter an end date on or after the start date.');
        $query = AttendanceAccess::scopeSessions(DB::table(self::SESSIONS), $actor)->where('context_code', self::CONTEXT);
        foreach (['year_id' => 'year_id', 'section_id' => 'section_id', 'date' => 'attendance_date', 'status' => 'status'] as $field => $column) {
            if (isset($filters[$field])) {
                $query->where($column, $filters[$field]);
            }
        }
        if (isset($filters['from'])) {
            $query->where('attendance_date', '>=', $filters['from']);
        }
        if (isset($filters['to'])) {
            $query->where('attendance_date', '<=', $filters['to']);
        }

        return StudentData::page($query->orderByDesc('attendance_date')->orderByDesc('id'), $filters,
            fn (array $rows) => array_map(fn (object $row) => $this->sessionView($row, detail: false), $rows));
    }

    public function session(User $actor, int $id): array
    {
        AttendanceAccess::require($actor);

        return DB::transaction(function () use ($actor, $id): array {
            [$session, $scope] = $this->authorizedSession($actor, $id);

            return $this->envelope($actor->school, $scope, $session->attendance_date, $session);
        });
    }

    public function create(User $actor, array $input): array
    {
        AttendanceAccess::require($actor, 'attendance.mark');
        $data = StudentData::validate($input, $this->selectionRules() + $this->overrideRules());

        return $this->writes->write($actor, function (School $school, User $current) use ($data): array {
            AttendanceAccess::require($current, 'attendance.mark');
            $scope = AttendanceAccess::section($current, $data['year_id'], $data['section_id'], $data['date']);
            $date = $data['date'];
            $this->withinYear($scope, $date);
            $existing = $this->byDate($school->id, $scope, $date)->first();
            if ($existing !== null) {
                return [$this->envelope($school, $scope, $date, $existing), false];
            }

            $override = $this->admitDraftWrite($school, $current, $scope, $date, $data['holiday_override_reason'] ?? null);
            $eligible = $this->roster->eligible($school->id, $scope, $date);
            $this->roster->assertLimit($eligible);
            StudentData::require($eligible->isNotEmpty(), 'section_id', 'No students belong to this section on the selected date.');
            $id = StudentData::insert(self::SESSIONS, $school->id, [
                'year_id' => $scope->year_id, 'year_class_id' => $scope->year_class_id, 'section_id' => $scope->id,
                'attendance_date' => $date, 'context_code' => self::CONTEXT, 'year_name' => $scope->year_name,
                'class_name' => $scope->class_name, 'section_name' => $scope->name, 'holiday_override_reason' => $override,
                'created_by' => $current->id,
            ]);
            $session = StudentData::find(self::SESSIONS, $school->id, $id);
            $this->roster->reconcile($session, $eligible, collect());
            $this->audit($current, $session, 'created', ['roster_count' => $eligible->count(), 'holiday_override' => $override !== null]);

            return [$this->envelope($school, $scope, $date, $session), true];
        });
    }

    public function mark(User $actor, int $id, array $input): array
    {
        AttendanceAccess::require($actor, 'attendance.mark');
        // Validate the body separately: the flat validator intentionally rejects unknown top-level keys.
        $flat = StudentData::validate($input, $this->versionRules() + $this->overrideRules() + [
            'records' => ['required', 'array', 'list', 'min:1', 'max:'.AttendanceRoster::LIMIT],
        ]);
        $validated = validator(['records' => $flat['records']], [
            'records.*' => ['required', 'array:id,status,note'],
            'records.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'records.*.status' => ['present', 'nullable', 'in:'.self::STATUSES],
            'records.*.note' => ['nullable', 'string', 'max:500'],
        ])->validate();
        $marks = collect($validated['records'])->mapWithKeys(fn (array $mark) => [(int) $mark['id'] => $mark]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $flat, $marks): array {
            AttendanceAccess::require($current, 'attendance.mark');
            [$session, $scope] = $this->authorizedSession($current, $id);
            $override = $this->draftWrite($school, $current, $session, $scope, $flat);
            [$eligible, $stored] = $this->draftRows($session, $scope);
            $this->assertFresh($eligible, $stored);
            $valid = $stored->keyBy('id');
            StudentData::require($marks->keys()->diff($valid->keys())->isEmpty(), 'records', 'Some selected rows do not belong to this register.');
            $approved = $this->roster->approvedLeave($school->id, $session->attendance_date, $eligible);
            $changed = 0;
            foreach ($marks as $recordId => $patch) {
                $record = $valid->get($recordId);
                $status = $patch['status'];
                $note = $status === null ? null : (array_key_exists('note', $patch) ? $patch['note'] : $record->note);
                $this->validateLeaveMark($status, $note, $approved, $record);
                if ($status === $record->status && $note === $record->note) {
                    continue;
                }
                StudentData::update(self::RECORDS, $school->id, $recordId, [
                    'status' => $status, 'note' => $note, 'marked_by' => $status === null ? null : $current->id,
                    'version' => (int) $record->version + 1,
                ]);
                $changed++;
            }
            if ($changed > 0 || $override !== $session->holiday_override_reason) {
                $session = $this->advance($session, ['holiday_override_reason' => $override]);
                $this->audit($current, $session, 'marked', ['changed_rows' => $changed, 'holiday_override' => $override !== null]);
            }

            return $this->envelope($school, $scope, $session->attendance_date, $session);
        });
    }

    public function refresh(User $actor, int $id, array $input): array
    {
        AttendanceAccess::require($actor, 'attendance.mark');
        $data = StudentData::validate($input, $this->versionRules() + $this->overrideRules());

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $data): array {
            AttendanceAccess::require($current, 'attendance.mark');
            [$session, $scope] = $this->authorizedSession($current, $id);
            $override = $this->draftWrite($school, $current, $session, $scope, $data);
            [$eligible, $stored] = $this->draftRows($session, $scope);
            $rosterChanged = ! $this->roster->matches($eligible, $stored)
                && $this->roster->reconcile($session, $eligible, $stored, allowStale: true);
            if ($rosterChanged || $override !== $session->holiday_override_reason) {
                $session = $this->advance($session, ['holiday_override_reason' => $override]);
                $this->audit($current, $session, 'roster_refreshed', [
                    'previous_roster_count' => $stored->count(), 'expected_roster_count' => $eligible->count(),
                    'roster_count' => $this->roster->stored($session)->count(), 'holiday_override' => $override !== null,
                ]);
            }

            return $this->envelope($school, $scope, $session->attendance_date, $session);
        });
    }

    public function submit(User $actor, int $id, array $input): array
    {
        AttendanceAccess::require($actor, 'attendance.submit');
        $data = StudentData::validate($input, $this->versionRules() + $this->overrideRules());

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $data): array {
            AttendanceAccess::require($current, 'attendance.submit');
            [$session, $scope] = $this->authorizedSession($current, $id);
            if ($session->status !== 'draft') {
                return $this->envelope($school, $scope, $session->attendance_date, $session);
            }
            $override = $this->draftWrite($school, $current, $session, $scope, $data);
            [$eligible, $stored] = $this->draftRows($session, $scope);
            $this->assertFresh($eligible, $stored);
            StudentData::require($stored->isNotEmpty(), 'records', 'A register with no eligible students cannot be submitted.');
            StudentData::require(! $stored->contains(fn (object $record) => $record->status === null),
                'records', 'Mark every student before submitting. Unmarked students are not absent.');
            $approved = $this->roster->approvedLeave($school->id, $session->attendance_date, $eligible);
            foreach ($stored as $record) {
                $this->validateLeaveMark($record->status, $record->note, $approved, $record);
            }

            $records = StudentData::scoped(self::RECORDS, $school->id)->where('session_id', $id);
            (clone $records)->update(['original_status' => DB::raw('status'), 'updated_at' => now()]);
            if ($approved->isNotEmpty()) {
                (clone $records)->whereIn('enrollment_id', $approved->keys()->all())
                    ->update(['approved_leave_at_submit' => true]);
            }

            $session = $this->advance($session, [
                'status' => 'submitted', 'submitted_by' => $current->id, 'submitted_at' => now(),
                'holiday_override_reason' => $override,
            ]);
            $absent = $stored->where('status', 'absent');
            foreach ($absent as $record) {
                AttendanceEvents::record($school->id, $id, $record->id, $record->version, 'absence.recorded');
            }
            $this->audit($current, $session, 'submitted', [
                'roster_count' => $stored->count(), 'absent_count' => $absent->count(), 'holiday_override' => $override !== null,
            ]);

            return $this->envelope($school, $scope, $session->attendance_date, $session);
        });
    }

    public function lock(User $actor, int $id, array $input): array
    {
        AttendanceAccess::require($actor, 'attendance.lock');
        $data = StudentData::validate($input, $this->versionRules());

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $data): array {
            AttendanceAccess::require($current, 'attendance.lock');
            [$session, $scope] = $this->authorizedSession($current, $id);
            if ($session->status === 'locked') {
                return $this->envelope($school, $scope, $session->attendance_date, $session);
            }
            abort_unless($session->status === 'submitted', 409, 'Submit the register before locking it.');
            $this->assertVersion($session, $data['expected_version']);
            $session = $this->advance($session, ['status' => 'locked', 'locked_by' => $current->id, 'locked_at' => now()]);
            $this->audit($current, $session, 'locked');

            return $this->envelope($school, $scope, $session->attendance_date, $session);
        });
    }

    private function envelope(School $school, object $scope, string $date, ?object $session): array
    {
        $official = $session !== null && $session->status !== 'draft';
        $stored = $session === null ? null : $this->roster->stored($session);
        $eligible = $official ? collect() : $this->roster->eligible($school->id, $scope, $date);
        if ($session === null) {
            $this->roster->assertLimit($eligible);
        }
        $approved = $official ? collect() : $this->roster->approvedLeave($school->id, $date, $eligible);
        $stale = $stored !== null && ! $official && ! $this->roster->matches($eligible, $stored);
        // If a placement was corrected retroactively, do not disclose that pupil's draft
        // record to the section's staff. The write lock and explicit refresh still own cleanup.
        $visible = $stale ? $stored->whereIn('placement_id', $eligible->pluck('placement_id')) : ($stored ?? $eligible);
        $hasConflict = $stale && $this->roster->blockedStudents(
            $session, $eligible->whereNotIn('placement_id', $stored->pluck('placement_id'))
        )->isNotEmpty();

        return [
            'year_id' => (int) $scope->year_id, 'section_id' => (int) $scope->id,
            'year_class_id' => (int) $scope->year_class_id, 'date' => $date,
            'year_name' => $session->year_name ?? $scope->year_name, 'class_name' => $session->class_name ?? $scope->class_name,
            'section_name' => $session->section_name ?? $scope->name, 'year_status' => $scope->year_status,
            'holiday' => $this->roster->holiday($school->id, $scope->year_id, $date),
            'session' => $session === null ? null : $this->sessionView($session),
            'roster' => $this->roster->project($visible, $approved, $official),
            'roster_stale' => $stale, 'roster_conflict' => $hasConflict,
        ];
    }

    private function sessionView(object $row, bool $detail = true): array
    {
        $fields = ['id', ...self::TARGET, 'status', 'version', 'year_name', 'class_name', 'section_name',
            'submitted_at', 'locked_at', 'created_at', 'updated_at'];
        $fields = $detail ? [...$fields, 'holiday_override_reason', 'created_by', 'submitted_by', 'locked_by'] : $fields;

        return StudentData::fields($row, $fields);
    }

    private function selectionRules(): array
    {
        return ['year_id' => StudentData::id(), 'section_id' => StudentData::id(), 'date' => StudentData::date()];
    }

    private function versionRules(): array
    {
        return ['expected_version' => StudentData::id()];
    }

    private function overrideRules(): array
    {
        return ['holiday_override_reason' => ['nullable', 'string', 'max:500']];
    }

    private function byDate(int $school, object $scope, string $date): Builder
    {
        return StudentData::scoped(self::SESSIONS, $school)
            ->where('year_id', $scope->year_id)->where('section_id', $scope->id)
            ->where('attendance_date', $date)->where('context_code', self::CONTEXT);
    }

    private function authorizedSession(User $actor, int $id): array
    {
        $session = StudentData::find(self::SESSIONS, $actor->school_id, $id);
        abort_unless($session->context_code === self::CONTEXT, 404, 'Attendance session not found.');
        $scope = AttendanceAccess::section($actor, $session->year_id, $session->section_id, $session->attendance_date);

        return [$session, $scope];
    }

    private function withinYear(object $scope, string $date): void
    {
        StudentData::require($date >= $scope->year_starts_on && $date < $scope->year_ends_on,
            'date', 'Select a date within the academic year.');
    }

    private function admitDraftWrite(School $school, User $actor, object $scope, string $date, ?string $requestedOverride, ?string $savedOverride = null): ?string
    {
        $this->withinYear($scope, $date);
        abort_if($scope->year_status === 'closed', 409, 'This academic year is closed. Draft attendance cannot be changed.');
        StudentData::require($date <= StudentData::today($school), 'date', 'Attendance cannot be marked for a future date.');
        if ($this->roster->holiday($school->id, $scope->year_id, $date) === null) {
            StudentData::require($requestedOverride === null, 'holiday_override_reason', 'This date is not a school holiday.');

            return $savedOverride;
        }
        if ($requestedOverride !== null) {
            AttendanceAccess::require($actor, 'attendance.override-holiday');
            StudentData::require(trim($requestedOverride) !== '', 'holiday_override_reason', 'Enter a reason for marking on a holiday.');

            return trim($requestedOverride);
        }
        StudentData::require($savedOverride !== null, 'holiday_override_reason', 'An authorized reason is required for marking on this school holiday.');

        return $savedOverride;
    }

    private function draftWrite(School $school, User $actor, object $session, object $scope, array $data): ?string
    {
        abort_unless($session->status === 'draft', 409, 'This register is official. Use the attendance correction workflow.');
        $this->assertVersion($session, $data['expected_version']);

        return $this->admitDraftWrite($school, $actor, $scope, $session->attendance_date,
            $data['holiday_override_reason'] ?? null, $session->holiday_override_reason);
    }

    private function draftRows(object $session, object $scope): array
    {
        return [$this->roster->eligible($session->school_id, $scope, $session->attendance_date), $this->roster->stored($session)];
    }

    private function assertFresh(Collection $eligible, Collection $stored): void
    {
        abort_unless($this->roster->matches($eligible, $stored), 409,
            'The roster changed for this date. Refresh the draft roster before marking or submitting.');
    }

    private function assertVersion(object $session, int $expected): void
    {
        abort_if((int) $session->version !== $expected, 409, 'This attendance session changed. Reload it and try again.');
    }

    private function validateLeaveMark(?string $status, ?string $note, Collection $approved, object $record): void
    {
        StudentData::require($status !== 'leave' || $approved->has($record->enrollment_id) || ($note !== null && trim($note) !== ''),
            'records', 'Enter a note when marking leave without an approved leave request.');
    }

    private function advance(object $session, array $fields): object
    {
        StudentData::update(self::SESSIONS, $session->school_id, $session->id, $fields + ['version' => (int) $session->version + 1]);

        return StudentData::find(self::SESSIONS, $session->school_id, $session->id);
    }

    private function audit(User $actor, object $session, string $action, array $context = []): void
    {
        Audit::record($session->school_id, $actor->id, 'attendance.session.'.$action, 'attendance_session', $session->id,
            $context + ['version' => (int) $session->version, 'status' => $session->status]);
    }
}
