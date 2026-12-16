<?php

namespace App\Domain\Students;

use App\Domain\Access\AccessAdministration;
use App\Domain\Assessments\AssessmentHistory;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;

final class StudentRecords
{
    public function __construct(private readonly AccessAdministration $access) {}

    public function index(User $actor, array $filter): array
    {
        StudentAccess::require($actor, 'students.view');
        $school = $actor->school;
        $query = StudentData::scoped('students', $school->id);
        StudentData::search($query, ['students.name', 'students.admission_no'], $filter['q'] ?? null);
        if (isset($filter['status'])) {
            $query->where('students.status', $filter['status']);
        }
        if (isset($filter['year_id'])) {
            StudentData::find('academic_years', $school->id, $filter['year_id']);
            $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('enrollments')
                ->whereColumn('enrollments.school_id', 'students.school_id')->whereColumn('enrollments.student_id', 'students.id')
                ->where('enrollments.year_id', $filter['year_id']));
        }

        return StudentData::page($query->orderByDesc('students.id'), $filter, function (array $rows) use ($school) {
            $current = $this->currentPlacements($school, array_column($rows, 'id'));

            return array_map(fn (object $row) => $this->profile($row) + ['current_placement' => $current[$row->id] ?? null], $rows);
        });
    }

    public function show(User $actor, int $id): array
    {
        StudentAccess::require($actor, 'students.view');

        return $this->detail($actor->school, $id, $actor->allows('guardians.view'));
    }

    public function options(User $actor): array
    {
        abort_unless($actor->allows('students.view') || $actor->allows('admissions.view'), 403, 'You do not have access to academic placement choices.');
        $school = $actor->school_id;
        $years = StudentData::scoped('academic_years', $school)->orderByDesc('starts_on')
            ->get(['id', 'name', 'status', 'starts_on', 'ends_on']);
        $classes = StudentData::scoped('year_classes', $school)
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->join('academic_years', 'academic_years.id', '=', 'year_classes.year_id')
            ->whereNot('academic_years.status', 'closed')->where('year_classes.is_active', true)->where('classes.is_active', true)
            ->orderBy('classes.name')->get(['year_classes.id', 'year_classes.year_id', 'classes.name']);
        $sections = StudentData::scoped('sections', $school)->where('is_active', true)
            ->whereIn('year_class_id', $classes->pluck('id'))->orderBy('name')->get(['id', 'year_id', 'year_class_id', 'name', 'capacity']);
        $current = StudentData::scoped('active_academic_years', $school)->value('year_id');

        return [
            'current_year_id' => $current === null ? null : (int) $current,
            'years' => $years->map(fn (object $year) => StudentData::fields($year, ['id', 'name', 'status', 'starts_on', 'ends_on']))->all(),
            'year_classes' => $classes->map(fn (object $row) => StudentData::fields($row, ['id', 'year_id', 'name']))->all(),
            'sections' => $sections->map(fn (object $row) => StudentData::fields($row, ['id', 'year_id', 'year_class_id', 'name']) + [
                'capacity' => $row->capacity === null ? null : (int) $row->capacity,
            ])->all(),
        ];
    }

    public function save(User $actor, ?int $id, array $input): array
    {
        $capability = $id === null ? 'students.create' : 'students.update';
        StudentAccess::require($actor, 'students.view', $capability);
        $validated = StudentData::validate($input, StudentData::profileRules(), $id !== null);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $capability, $validated) {
            StudentAccess::require($current, 'students.view', $capability);
            if ($id === null) {
                $id = $this->createWithinLock($school, $current, $validated);
            } else {
                $previous = StudentData::find('students', $school->id, $id);
                $profile = array_replace($this->profile($previous), $validated);
                $key = StudentData::identity($school, $profile, $id);
                if (array_key_exists('date_of_birth', $validated)) {
                    $earliest = StudentData::scoped('enrollments', $school->id)->where('student_id', $id)->min('starts_on');
                    StudentData::require($earliest === null || $validated['date_of_birth'] < $earliest, 'date_of_birth', 'Birth date must predate the earliest enrollment.');
                }
                $changes = array_filter($validated, fn ($value, string $field) => $value !== $previous->{$field}, ARRAY_FILTER_USE_BOTH);
                if ($changes !== []) {
                    StudentData::update('students', $school->id, $id, $changes + ['identity_fingerprint' => $key]);
                    Audit::record($school->id, $current->id, 'students.updated', 'students', $id, ['fields' => array_keys($changes)]);
                }
            }

            return $this->detail($school, $id, $current->allows('guardians.view'));
        });
    }

    /** Preview only: caller is authorized for import and no row is written here. */
    public function validateImport(School $school, array $input): array
    {
        $placementFields = array_keys(StudentData::placementRules());
        $placement = array_intersect_key($input, array_flip($placementFields));
        $profile = StudentData::validate(array_diff_key($input, $placement), StudentData::profileRules());
        $placement = array_filter($placement, fn ($value) => $value !== null && $value !== '');
        if ($placement !== []) {
            $placement = StudentData::validate($placement, StudentData::placementRules());
            StudentData::require($profile['date_of_birth'] < $placement['starts_on'], 'starts_on', 'Enrollment must be after the birth date.');
            StudentData::target($school, $placement);
        }
        StudentData::identity($school, $profile);

        return $profile + $placement;
    }

    /** The CSV writer calls this under AccessAdministration::write and retains a per-row transaction. */
    public function importCreate(School $school, User $actor, array $input): array
    {
        StudentAccess::require($actor, 'students.view', 'students.import');
        abort_unless($actor->school_id === $school->id, 403);
        $data = $this->validateImport($school, $input);
        $placement = array_intersect_key($data, StudentData::placementRules());
        $id = $this->createWithinLock($school, $actor, array_diff_key($data, $placement));
        if ($placement !== []) {
            $this->enrollWithinLock($school, $actor, $id, $placement);
        }

        return $this->profile(StudentData::find('students', $school->id, $id));
    }

    /** Internal only: call inside the school lock after authorizing the exact conversion. */
    public function createWithinLock(School $school, User $actor, array $profile, ?int $application = null): int
    {
        $identity = StudentData::identity($school, $profile);
        $student = StudentData::insert('students', $school->id, $profile + [
            'admission_no' => StudentData::reference($school, 'student_admission', 'ADM-'),
            'admission_application_id' => $application, 'identity_fingerprint' => $identity,
            'status' => 'inactive',
        ]);
        $this->history($school, $actor, $student, null, 'inactive', StudentData::today($school), null);
        Audit::record($school->id, $actor->id, 'students.created', 'students', $student,
            $application === null ? [] : ['application_id' => $application]);

        return $student;
    }

    public function enroll(User $actor, int $student, array $input): array
    {
        StudentAccess::require($actor, 'students.view', 'enrollments.manage');
        $data = StudentData::validate($input, StudentData::placementRules());

        return $this->access->write($actor, function (School $school, User $current) use ($student, $data) {
            StudentAccess::require($current, 'students.view', 'enrollments.manage');
            $this->enrollWithinLock($school, $current, $student, $data);

            return $this->detail($school, $student, $current->allows('guardians.view'));
        });
    }

    /** Internal only: same annual registration used by conversion, direct enrollment and import. */
    public function enrollWithinLock(School $school, User $actor, int $id, array $target): int
    {
        $student = StudentData::find('students', $school->id, $id);
        $placement = StudentData::validate($target, StudentData::placementRules());
        StudentData::require($student->date_of_birth < $placement['starts_on'], 'starts_on', 'Enrollment must be after the birth date.');

        $existing = StudentData::scoped('enrollments', $school->id)->where('student_id', $id)->where('year_id', $placement['year_id'])->first();
        if ($existing !== null) {
            $original = StudentData::scoped('enrollment_placements', $school->id)->where('enrollment_id', $existing->id)->oldest('starts_on')->first();
            $match = $existing->status === 'active' && $original !== null && (int) $original->section_id === $placement['section_id']
                && (int) $original->year_class_id === $placement['year_class_id'] && $original->starts_on === $placement['starts_on'];
            abort_unless($match, 409, 'The student already has an enrollment in this year. Use a transfer to change the placement.');

            return (int) $existing->id;
        }

        StudentData::target($school, $placement);
        abort_if($student->status === 'graduated', 409, 'A completed graduation cannot be changed by ordinary enrollment.');
        if ($student->status === 'withdrawn') {
            $lastExit = StudentData::scoped('student_status_history', $school->id)->where('student_id', $id)
                ->where('to_status', 'withdrawn')->latest('id')->value('effective_on');
            StudentData::require($lastExit !== null && $placement['starts_on'] >= $lastExit, 'starts_on', 'An enrollment after withdrawal cannot predate the recorded withdrawal.');
        }
        $enrollment = StudentData::insert('enrollments', $school->id, [
            'student_id' => $id, 'year_id' => $placement['year_id'], 'starts_on' => $placement['starts_on'], 'status' => 'active',
        ]);
        $this->placement($school, $actor, $id, $enrollment, $placement, 'enrolled');
        StudentData::update('students', $school->id, $id, ['status' => 'active']);
        $this->history($school, $actor, $id, $student->status, 'active', $placement['starts_on'], null, $enrollment, $placement['year_id']);
        Audit::record($school->id, $actor->id, 'students.enrolled', 'students', $id, ['enrollment_id' => $enrollment, 'section_id' => $placement['section_id']]);

        return $enrollment;
    }

    public function transfer(User $actor, int $student, array $input): array
    {
        StudentAccess::require($actor, 'students.view', 'enrollments.transfer');
        $data = StudentData::validate($input, [
            'enrollment_id' => StudentData::id(), 'from_placement_id' => StudentData::id(),
            'year_class_id' => StudentData::id(), 'section_id' => StudentData::id(), 'starts_on' => StudentData::date(),
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->access->write($actor, function (School $school, User $current) use ($student, $data) {
            StudentAccess::require($current, 'students.view', 'enrollments.transfer');
            [$enrollment, $from] = $this->enrollmentAndPlacement($school, $student, $data);
            $existing = StudentData::scoped('student_section_transfers', $school->id)->where('from_placement_id', $from->id)->first();
            if ($existing !== null) {
                $to = StudentData::find('enrollment_placements', $school->id, $existing->to_placement_id);
                abort_unless((int) $to->section_id === $data['section_id'] && (int) $to->year_class_id === $data['year_class_id']
                    && $existing->starts_on === $data['starts_on'] && $existing->reason === $data['reason'], 409, 'This placement was already transferred.');

                return $this->detail($school, $student, $current->allows('guardians.view'));
            }

            abort_unless($enrollment->status === 'active' && $from->ends_on === null, 409, 'The original placement changed; reload before making a transfer.');
            StudentData::require($data['starts_on'] > $from->starts_on, 'starts_on', 'The transfer must start after the original placement.');
            StudentData::require((int) $from->section_id !== $data['section_id'], 'section_id', 'Choose a different section.');
            $target = array_intersect_key($data, StudentData::placementRules()) + ['year_id' => (int) $enrollment->year_id];
            StudentData::target($school, $target, (int) $from->id);
            $this->retainOfficialAttendance($school->id, $from->id, $data['starts_on']);
            AssessmentHistory::retainsPlacement($school->id, $from->id, $data['starts_on']);
            StudentData::update('enrollment_placements', $school->id, $from->id, ['ends_on' => $data['starts_on']]);
            $to = $this->placement($school, $current, $student, $enrollment->id, $target, 'transfer');
            $id = StudentData::insert('student_section_transfers', $school->id, [
                'enrollment_id' => $enrollment->id, 'from_placement_id' => $from->id, 'to_placement_id' => $to,
                'starts_on' => $data['starts_on'], 'reason' => $data['reason'], 'actor_id' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'students.transferred', 'students', $student, ['transfer_id' => $id]);

            return $this->detail($school, $student, $current->allows('guardians.view'));
        });
    }

    public function exit(User $actor, int $student, string $action, array $input): array
    {
        abort_unless(in_array($action, ['withdraw', 'graduate'], true), 404);
        $capability = 'enrollments.'.$action;
        $status = $action === 'withdraw' ? 'withdrawn' : 'graduated';
        StudentAccess::require($actor, 'students.view', $capability);
        $data = StudentData::validate($input, [
            'enrollment_id' => StudentData::id(), 'from_placement_id' => StudentData::id(), 'starts_on' => StudentData::date(),
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->access->write($actor, function (School $school, User $current) use ($student, $capability, $status, $data) {
            StudentAccess::require($current, 'students.view', $capability);
            $this->exitWithinLock($school, $current, $student, $status, $data);

            return $this->detail($school, $student, $current->allows('guardians.view'));
        });
    }

    /** Internal only: callers authorize the lifecycle action inside the shared school write lock. */
    public function exitWithinLock(School $school, User $current, int $student, string $status, array $data): void
    {
        abort_unless(in_array($status, ['withdrawn', 'graduated'], true), 404);
        $profile = StudentData::find('students', $school->id, $student);
        [$enrollment, $from, $year] = $this->enrollmentAndPlacement($school, $student, $data);
        if ($enrollment->status === $status && $from->ends_on === $data['starts_on']) {
            $identical = StudentData::scoped('student_status_history', $school->id)->where('enrollment_id', $enrollment->id)
                ->where('to_status', $status)->where('effective_on', $data['starts_on'])->where('reason', $data['reason'])->exists();
            abort_unless($identical, 409, 'The enrollment lifecycle action was already recorded.');

            return;
        }
        abort_unless($enrollment->status === 'active' && $from->ends_on === null, 409, 'Reload the active enrollment and original placement before recording an exit.');
        StudentData::require($data['starts_on'] > $from->starts_on && $data['starts_on'] <= $year->ends_on,
            'starts_on', 'Exit must be after the original placement starts and on or before the academic year end.');
        StudentData::require($data['starts_on'] <= StudentData::today($school), 'starts_on', 'Record a withdrawal or graduation only after its effective date arrives.');
        $future = StudentData::scoped('enrollments', $school->id)->where('student_id', $student)
            ->whereNot('id', $enrollment->id)->where('starts_on', '>=', $data['starts_on'])->exists();
        abort_if($future, 409, 'A later enrollment is already recorded; an older exit cannot change the student’s current status.');
        $this->retainOfficialAttendance($school->id, $from->id, $data['starts_on']);
        AssessmentHistory::retainsPlacement($school->id, $from->id, $data['starts_on']);
        StudentData::update('enrollment_placements', $school->id, $from->id, ['ends_on' => $data['starts_on']]);
        StudentData::update('enrollments', $school->id, $enrollment->id, ['status' => $status, 'ends_on' => $data['starts_on']]);
        StudentData::update('students', $school->id, $student, ['status' => $status]);
        $this->history($school, $current, $student, $profile->status, $status, $data['starts_on'], $data['reason'], $enrollment->id, $enrollment->year_id);
        Audit::record($school->id, $current->id, 'students.'.$status, 'students', $student, ['enrollment_id' => (int) $enrollment->id]);

    }

    private function retainOfficialAttendance(int $scope, int $placement, string $end): void
    {
        $hasConflict = StudentData::scoped('student_attendance_records', $scope)
            ->join('attendance_sessions as session', fn ($join) => $join
                ->on('session.school_id', '=', 'student_attendance_records.school_id')
                ->on('session.id', '=', 'student_attendance_records.session_id'))
            ->where('student_attendance_records.placement_id', $placement)
            ->where('student_attendance_records.attendance_date', '>=', $end)
            ->whereIn('session.status', ['submitted', 'locked'])->exists();
        abort_if($hasConflict, 409, 'Official attendance exists on or after this effective date. Do not shorten the placement past that history.');
    }

    private function enrollmentAndPlacement(School $school, int $student, array $data): array
    {
        $enrollment = StudentData::find('enrollments', $school->id, $data['enrollment_id']);
        $from = StudentData::find('enrollment_placements', $school->id, $data['from_placement_id']);
        StudentData::require((int) $enrollment->student_id === $student, 'enrollment_id', 'Choose an enrollment for this student.');
        StudentData::require((int) $from->enrollment_id === (int) $enrollment->id, 'from_placement_id', 'Choose a placement in this enrollment.');
        $year = StudentData::find('academic_years', $school->id, $enrollment->year_id);
        abort_if($year->status === 'closed', 409, 'This academic year is closed and read-only.');

        return [$enrollment, $from, $year];
    }

    private function placement(School $school, User $actor, int $student, int $enrollment, array $placement, string $cause): int
    {
        $labels = StudentData::scoped('sections', $school->id)->where('sections.id', $placement['section_id'])
            ->join('academic_years', 'academic_years.id', '=', 'sections.year_id')
            ->join('year_classes', 'year_classes.id', '=', 'sections.year_class_id')
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->first(['academic_years.name as year_name_snapshot', 'classes.name as class_name_snapshot', 'sections.name as section_name_snapshot']);

        return StudentData::insert('enrollment_placements', $school->id, $placement + [
            'student_id' => $student, 'enrollment_id' => $enrollment, 'cause' => $cause, 'created_by' => $actor->id,
        ] + (array) $labels);
    }

    private function history(School $school, User $actor, int $student, ?string $from, string $to, string $date, ?string $reason, ?int $enrollment = null, ?int $year = null): void
    {
        StudentData::insert('student_status_history', $school->id, [
            'student_id' => $student, 'enrollment_id' => $enrollment, 'year_id' => $year, 'actor_id' => $actor->id,
            'from_status' => $from, 'to_status' => $to, 'effective_on' => $date, 'reason' => $reason,
        ]);
    }

    private function profile(object $row): array
    {
        return StudentData::fields($row, ['id', 'admission_no', 'name', 'date_of_birth', 'status', 'contact_phone', 'email', 'address', 'notes']);
    }

    private function placementQuery(int $school): Builder
    {
        return StudentData::scoped('enrollment_placements', $school)
            ->join('academic_years', 'academic_years.id', '=', 'enrollment_placements.year_id')
            ->join('sections', 'sections.id', '=', 'enrollment_placements.section_id')
            ->join('year_classes', 'year_classes.id', '=', 'enrollment_placements.year_class_id')
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->select('enrollment_placements.*')
            ->selectRaw('COALESCE(enrollment_placements.year_name_snapshot, academic_years.name) as year_name')
            ->selectRaw('COALESCE(enrollment_placements.section_name_snapshot, sections.name) as section_name')
            ->selectRaw('COALESCE(enrollment_placements.class_name_snapshot, classes.name) as class_name');
    }

    private function projectPlacement(object $row): array
    {
        return StudentData::fields($row, ['id', 'enrollment_id', 'year_id', 'year_name', 'year_class_id', 'class_name', 'section_id', 'section_name', 'starts_on', 'ends_on', 'cause']);
    }

    private function currentPlacements(School $school, array $ids): array
    {
        $year = StudentData::scoped('active_academic_years', $school->id)->value('year_id');
        if ($year === null || $ids === []) {
            return [];
        }
        $today = StudentData::today($school);

        return $this->placementQuery($school->id)->where('enrollment_placements.year_id', $year)
            ->whereIn('enrollment_placements.student_id', $ids)->where('enrollment_placements.starts_on', '<=', $today)
            ->where('academic_years.ends_on', '>', $today)
            ->where(fn (Builder $q) => $q->whereNull('enrollment_placements.ends_on')->orWhere('enrollment_placements.ends_on', '>', $today))
            ->orderBy('enrollment_placements.starts_on')->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->student_id => $this->projectPlacement($row)])->all();
    }

    public function detail(School $school, int $id, bool $includeGuardians): array
    {
        $row = StudentData::find('students', $school->id, $id);
        $enrollments = StudentData::scoped('enrollments', $school->id)->where('enrollments.student_id', $id)
            ->join('academic_years', 'academic_years.id', '=', 'enrollments.year_id')
            ->orderByDesc('academic_years.starts_on')->get(['enrollments.*', 'academic_years.name as year_name', 'academic_years.status as year_status']);
        $placements = $this->placementQuery($school->id)->where('enrollment_placements.student_id', $id)
            ->orderBy('enrollment_placements.starts_on')->get();
        $byEnrollment = $placements->groupBy('enrollment_id');
        $byId = $placements->keyBy('id');
        $transfers = StudentData::scoped('student_section_transfers', $school->id)->whereIn('enrollment_id', $enrollments->pluck('id'))
            ->orderBy('starts_on')->get()->groupBy('enrollment_id');

        return $this->profile($row) + [
            'current_placement' => $this->currentPlacements($school, [$id])[$id] ?? null,
            'enrollments' => $enrollments->map(function (object $enrollment) use ($byEnrollment, $byId, $transfers) {
                $history = $byEnrollment->get($enrollment->id, collect());

                return StudentData::fields($enrollment, ['id', 'year_id', 'year_status', 'status', 'starts_on', 'ends_on']) + [
                    'year_name' => $history->first()?->year_name ?? $enrollment->year_name,
                    'placements' => $history->map(fn (object $placement) => $this->projectPlacement($placement))->all(),
                    'transfers' => $transfers->get($enrollment->id, collect())->map(function (object $transfer) use ($byId) {
                        $from = $byId->get($transfer->from_placement_id);
                        $to = $byId->get($transfer->to_placement_id);

                        return StudentData::fields($transfer, ['id', 'from_placement_id', 'to_placement_id', 'starts_on', 'reason']) + [
                            'from_class_name' => $from?->class_name, 'from_section_name' => $from?->section_name,
                            'to_class_name' => $to?->class_name, 'to_section_name' => $to?->section_name,
                        ];
                    })->all(),
                ];
            })->all(),
            'guardians' => $includeGuardians ? GuardianRecords::studentLinks($school->id, $id) : [],
            'status_history' => StudentData::scoped('student_status_history', $school->id)->where('student_id', $id)
                ->orderByDesc('id')->get()->map(fn (object $entry) => StudentData::fields($entry,
                    ['id', 'enrollment_id', 'year_id', 'from_status', 'to_status', 'effective_on', 'reason']))->all(),
        ];
    }
}
