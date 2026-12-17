<?php

namespace App\Domain\Promotions;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentAccess;
use App\Domain\Students\StudentData;
use App\Domain\Students\StudentRecords;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Promotions
{
    public const LIMIT = 250;

    public function __construct(private readonly AccessAdministration $access, private readonly StudentRecords $students) {}

    public function options(User $actor): array
    {
        StudentAccess::require($actor, 'promotions.view');
        $school = $actor->school;
        $today = StudentData::today($school);
        $sections = $this->sections($school->id)->where('y.status', '!=', 'closed')->where('y.ends_on', '>', $today)
            ->where('sections.is_active', true)->where('yc.is_active', true)->where('c.is_active', true)
            ->orderBy('y.starts_on')->orderBy('c.name')->orderBy('sections.name')->get($this->sectionColumns());
        $exams = StudentData::scoped('exams', $school->id)
            ->join('academic_years as source_year', fn ($join) => $join->on('source_year.school_id', '=', 'exams.school_id')
                ->on('source_year.id', '=', 'exams.year_id'))
            ->where('exams.status', 'published')->where('exams.published_revision', '>', 0)
            ->orderByDesc('exams.roster_on')->orderByDesc('exams.id')
            ->select(['exams.id', 'exams.name', 'exams.year_id', 'exams.section_id'])
            ->addSelect(['next_year_id' => $this->nextYears($school->id)->select('academic_years.id')
                ->whereColumn('academic_years.starts_on', '>=', 'source_year.ends_on')->limit(1)])->get();

        return [
            'today' => $today,
            'exams' => $exams->map(fn ($exam) => StudentData::fields($exam, ['id', 'name', 'year_id', 'section_id', 'next_year_id']))->all(),
            'destinations' => $sections->map(fn ($section) => StudentData::fields($section, ['id', 'name', 'year_id', 'year_class_id', 'year_name', 'class_name', 'starts_on']))->all(),
        ];
    }

    public function candidates(User $actor, int $examId): array
    {
        StudentAccess::require($actor, 'promotions.view');
        $scope = $actor->school_id;
        $exam = $this->exam($scope, $examId);

        return $this->results($scope, $exam)->orderBy('exam_roster.name')->orderBy('students.id')
            ->get(['exam_results.student_id', 'exam_roster.name as student_name', 'exam_roster.admission_no',
                'exam_results.outcome', 'exam_results.percentage_basis_points', 'exam_results.grade'])
            ->map(fn ($row) => StudentData::fields($row, ['student_id', 'student_name', 'admission_no', 'outcome', 'percentage_basis_points', 'grade']))
            ->all();
    }

    public function preview(User $actor, array $input): array
    {
        StudentAccess::require($actor, 'promotions.view', 'promotions.manage');
        $data = $this->normalize($input);

        return DB::transaction(fn () => $this->plan($actor, $data)['view']);
    }

    public function execute(User $actor, array $input): array
    {
        StudentAccess::require($actor, 'promotions.view', 'promotions.manage');
        $key = strtolower($input['idempotency_key']);
        $token = $input['preview_token'];
        unset($input['idempotency_key'], $input['preview_token']);
        $data = $this->normalize($input);
        $hash = hash('sha256', $this->json([$token, $data]));

        return $this->access->write($actor, function (School $school, User $current) use ($key, $token, $data, $hash): array {
            StudentAccess::require($current, 'promotions.view', 'promotions.manage');
            $existing = StudentData::scoped('promotion_batches', $school->id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                abort_unless((int) $existing->actor_id === (int) $current->id && hash_equals($existing->request_hash, $hash), 409,
                    'This promotion request key was already used for a different action.');

                return [$this->project($school->id, $existing, true), false];
            }

            $plan = $this->plan($current, $data);
            $view = $plan['view'];
            abort_unless($view['can_execute'] && hash_equals($view['preview_token'], $token), 409,
                'The published results, enrollment, destinations or capacity changed. Preview again before recording decisions.');
            $exam = $plan['exam'];
            $batch = StudentData::insert('promotion_batches', $school->id, [
                'exam_id' => $exam->id, 'source_year_id' => $exam->year_id, 'result_revision' => $exam->published_revision,
                'actor_id' => $current->id, 'idempotency_key' => $key, 'request_hash' => $hash,
                'exam_name' => $exam->name, 'reason' => $data['reason'], 'row_count' => count($plan['rows']),
            ]);
            foreach ($plan['rows'] as $row) {
                $enrollment = $row['target_enrollment_id'];
                if ($row['disposition'] === 'new') {
                    $enrollment = $this->students->enrollWithinLock($school, $current, $row['student_id'], $row['target']);
                } elseif ($row['disposition'] === 'graduate') {
                    $this->students->exitWithinLock($school, $current, $row['student_id'], 'graduated', [
                        'enrollment_id' => $row['source_enrollment_id'], 'from_placement_id' => $row['source_placement_id'],
                        'starts_on' => $row['effective_on'], 'reason' => $data['reason'],
                    ]);
                }
                unset($row['target'], $row['source_placement_id'], $row['anchor']);
                $row['target_enrollment_id'] = $enrollment;
                StudentData::insert('promotion_outcomes', $school->id, $row + [
                    'batch_id' => $batch, 'source_year_id' => $exam->year_id, 'target_enrollment_id' => $enrollment,
                ]);
            }
            Audit::record($school->id, $current->id, 'promotions.recorded', 'promotion_batch', $batch, [
                'exam_id' => (int) $exam->id, 'revision' => (int) $exam->published_revision, 'row_count' => count($plan['rows']),
            ]);

            return [$this->show($current, $batch), true];
        });
    }

    public function index(User $actor, array $filter): array
    {
        StudentAccess::require($actor, 'promotions.view');
        $school = $actor->school_id;
        $query = StudentData::scoped('promotion_batches', $school)
            ->when(isset($filter['exam_id']), fn ($q) => $q->where('exam_id', $filter['exam_id']))
            ->orderByDesc('id');

        return StudentData::page($query, $filter, fn ($rows) => array_map(fn ($row) => $this->project($school, $row, false), $rows));
    }

    public function show(User $actor, int $id): array
    {
        StudentAccess::require($actor, 'promotions.view');

        return $this->project($actor->school_id, StudentData::find('promotion_batches', $actor->school_id, $id), true);
    }

    private function exam(int $school, int $id): object
    {
        $exam = StudentData::find('exams', $school, $id);
        abort_unless($exam->status === 'published' && $exam->published_revision > 0, 409,
            'Choose published results with no unpublished revision in review.');

        return $exam;
    }

    private function results(int $school, object $exam): Builder
    {
        return StudentData::scoped('exam_results', $school)
            ->join('students', fn ($j) => $j->on('students.school_id', '=', 'exam_results.school_id')
                ->on('students.id', '=', 'exam_results.student_id'))
            ->join('exam_roster', fn ($j) => $j->on('exam_roster.school_id', '=', 'exam_results.school_id')
                ->on('exam_roster.exam_id', '=', 'exam_results.exam_id')->on('exam_roster.student_id', '=', 'exam_results.student_id'))
            ->where('exam_results.exam_id', $exam->id)->where('exam_results.revision', $exam->published_revision);
    }

    private function normalize(array $data): array
    {
        $data['reason'] = trim($data['reason']);
        StudentData::require($data['reason'] !== '', 'reason', 'Enter a reason for the decision batch.');
        $data['exam_id'] = (int) $data['exam_id'];
        $byStudent = [];
        foreach ($data['decisions'] as $decision) {
            $student = (int) $decision['student_id'];
            StudentData::require(! isset($byStudent[$student]), 'decisions', 'Include each student only once.');
            $target = isset($decision['target_section_id']) ? (int) $decision['target_section_id'] : null;
            StudentData::require(($decision['outcome'] === 'graduate') === ($target === null), 'decisions',
                'Promote and repeat require a destination section. Graduation has no destination section.');
            $byStudent[$student] = ['student_id' => $student, 'outcome' => $decision['outcome'], 'target_section_id' => $target];
        }
        ksort($byStudent, SORT_NUMERIC);

        return ['exam_id' => $data['exam_id'], 'reason' => $data['reason'], 'decisions' => array_values($byStudent)];
    }

    private function plan(User $actor, array $data): array
    {
        $school = $actor->school;
        $exam = $this->exam($school->id, $data['exam_id']);
        $year = StudentData::find('academic_years', $school->id, $exam->year_id);
        $nextYear = $this->nextYears($school->id)->where('starts_on', '>=', $year->ends_on)->value('id');
        $source = $this->sections($school->id)->where('sections.id', $exam->section_id)->first($this->sectionColumns());
        $ids = array_column($data['decisions'], 'student_id');
        $results = $this->results($school->id, $exam)->whereIn('exam_results.student_id', $ids)
            ->get(['exam_results.*', 'exam_roster.name as student_name', 'exam_roster.admission_no', 'students.status as student_status', 'students.date_of_birth'])
            ->keyBy('student_id');
        StudentData::require($results->count() === count($ids), 'decisions', 'Every selected student must be on this published result roster.');
        $rows = [];
        foreach ($data['decisions'] as $decision) {
            $record = $results[$decision['student_id']];
            $rows[] = $this->planRow($school, $year, $nextYear === null ? null : (int) $nextYear, $source, $exam->roster_on, $record, $decision);
        }

        $sections = [];
        foreach ($rows as $row) {
            if ($row['disposition'] === 'new') {
                $sections[$row['target_section_id']] = ($sections[$row['target_section_id']] ?? 0) + 1;
            }
        }
        foreach ($rows as &$row) {
            if ($row['disposition'] !== 'new') {
                continue;
            }
            $section = $row['anchor']['destination'];
            if ($section['capacity'] === null) {
                continue;
            }
            $peak = $this->peak($school->id, $section);
            $row['anchor']['peak'] = $peak;
            if ($peak + $sections[$row['target_section_id']] > $section['capacity']) {
                $row['disposition'] = 'conflict';
                $row['message'] = "This batch exceeds the destination section's configured capacity.";
            }
        }
        unset($row);
        $can = ! in_array('conflict', array_column($rows, 'disposition'), true);
        $secret = config('app.key');
        abort_unless(is_string($secret) && $secret !== '', 503, 'Set the application key before using promotions.');
        $token = $can ? hash_hmac('sha256', $this->json([
            (int) $school->id, (int) $actor->id, (int) $exam->version, (int) $exam->published_revision, $data, $rows,
        ]), $secret) : null;

        return [
            'exam' => $exam, 'rows' => $rows,
            'view' => [
                'exam_id' => (int) $exam->id, 'reason' => $data['reason'], 'can_execute' => $can, 'preview_token' => $token,
                'rows' => array_map(fn ($r) => array_diff_key($r, array_flip(['target', 'anchor', 'source_result_id', 'source_enrollment_id', 'source_placement_id'])), $rows),
            ],
        ];
    }

    private function planRow(School $school, object $year, ?int $nextYear, ?object $source, string $rosterOn, object $result, array $decision): array
    {
        $id = (int) $result->student_id;
        $placement = StudentData::scoped('enrollment_placements', $school->id)->where('id', $result->placement_id)->first();
        $enrollment = StudentData::scoped('enrollments', $school->id)->where('id', $result->enrollment_id)->first();
        $row = $decision + [
            'student_name' => $result->student_name, 'admission_no' => $result->admission_no,
            'source_result_id' => (int) $result->id, 'source_enrollment_id' => (int) $result->enrollment_id,
            'source_placement_id' => (int) $result->placement_id, 'target_enrollment_id' => null,
            'target_year_id' => null, 'effective_on' => null, 'target' => null,
            'anchor' => ['source_enrollment' => (array) $enrollment, 'source_placement' => (array) $placement],
        ];
        $conflict = fn (string $message) => $row + ['disposition' => 'conflict', 'message' => $message];
        if (StudentData::scoped('promotion_outcomes', $school->id)->where('source_year_id', $year->id)->where('student_id', $id)->exists()) {
            return $conflict('A promotion decision is already recorded for this student and source year.');
        }
        if ($result->student_status !== 'active' || $enrollment === null || $placement === null || $source === null
            || (int) $enrollment->student_id !== $id || (int) $enrollment->year_id !== (int) $year->id
            || (int) $placement->enrollment_id !== (int) $enrollment->id || (int) $placement->section_id !== (int) $source->id
            || $placement->starts_on > $rosterOn || ($placement->ends_on !== null && $placement->ends_on <= $rosterOn)
            || $enrollment->status !== 'active' || $enrollment->ends_on !== null) {
            return $conflict('The source enrollment or assessed placement no longer matches this result. Review the student record.');
        }

        // Keep the original assessment placement as part of the preview. A dated
        // section change in the same class is legitimate year-end history.
        $currentPlacements = StudentData::scoped('enrollment_placements', $school->id)
            ->where('enrollment_id', $enrollment->id)->where('year_id', $year->id)->whereNull('ends_on')->limit(2)->get();
        $current = $currentPlacements->first();
        if ($currentPlacements->count() !== 1 || $current === null || (int) $current->year_class_id !== (int) $source->year_class_id
            || ((int) $current->id !== (int) $placement->id && ($placement->ends_on === null || $current->starts_on < $placement->ends_on))
            || $current->starts_on >= $year->ends_on) {
            return $conflict('The student has no consistent current placement in the assessed class. Review the student record.');
        }
        $row['anchor']['current_placement'] = (array) $current;
        $row['source_placement_id'] = (int) $current->id;

        if ($decision['outcome'] === 'graduate') {
            if ($year->status === 'closed' || $year->ends_on > StudentData::today($school) || $year->ends_on <= $current->starts_on) {
                return $conflict('Record graduation at the source academic year end, while the year is still open.');
            }
            $future = StudentData::scoped('enrollments', $school->id)->where('student_id', $id)
                ->where('id', '!=', $enrollment->id)->where('starts_on', '>=', $year->ends_on)->exists();
            if ($future) {
                return $conflict('A later or same-day enrollment is already recorded; graduation would change that plan.');
            }
            $official = StudentData::scoped('student_attendance_records', $school->id)
                ->join('attendance_sessions', fn ($j) => $j->on('attendance_sessions.school_id', '=', 'student_attendance_records.school_id')
                    ->on('attendance_sessions.id', '=', 'student_attendance_records.session_id'))
                ->where('placement_id', $current->id)->where('student_attendance_records.attendance_date', '>=', $year->ends_on)
                ->whereIn('attendance_sessions.status', ['submitted', 'locked'])->exists();
            if ($official) {
                return $conflict('Official attendance extends past the proposed graduation date.');
            }

            $row['effective_on'] = $year->ends_on;

            return $row + ['disposition' => 'graduate', 'message' => 'Record graduation without creating a new enrollment.'];
        }

        $target = $this->sections($school->id)->where('sections.id', $decision['target_section_id'])->first($this->sectionColumns());
        if ($target === null || $target->year_status === 'closed' || ! $target->is_active || ! $target->offering_active || ! $target->class_active
            || (int) $target->year_id !== $nextYear || $target->ends_on <= StudentData::today($school) || $result->date_of_birth >= $target->starts_on) {
            return $conflict('Choose an active section in the next configured academic year that has not ended.');
        }
        $sameClass = (int) $source->class_id === (int) $target->class_id;
        if (($decision['outcome'] === 'repeat') !== $sameClass) {
            return $conflict('Repeat requires the same class; promote requires a different class.');
        }

        $row['effective_on'] = $target->starts_on;
        $row['target_year_id'] = (int) $target->year_id;
        $row['target'] = ['year_id' => (int) $target->year_id, 'year_class_id' => (int) $target->year_class_id,
            'section_id' => (int) $target->id, 'starts_on' => $target->starts_on];
        $row['anchor']['destination'] = (array) $target;
        $existing = StudentData::scoped('enrollments', $school->id)->where('student_id', $id)->where('year_id', $target->year_id)->first();
        if ($existing !== null) {
            $placements = StudentData::scoped('enrollment_placements', $school->id)->where('enrollment_id', $existing->id)->limit(2)->get();
            $first = $placements->first();
            if ($existing->status !== 'active' || $existing->ends_on !== null || $existing->starts_on !== $target->starts_on
                || $first === null || $placements->count() !== 1 || (int) $first->section_id !== (int) $target->id
                || $first->starts_on !== $target->starts_on || $first->ends_on !== null) {
                return $row + ['disposition' => 'conflict', 'message' => 'The student already has a different plan for this year; no records will be overwritten.'];
            }
            $row['anchor']['existing'] = (array) $first;
            $row['target_enrollment_id'] = (int) $existing->id;

            return $row + ['disposition' => 'existing', 'message' => 'Adopt the exact existing plan without changing the enrollment.'];
        }
        $overlap = StudentData::scoped('enrollments', $school->id)->where('student_id', $id)
            ->join('academic_years as ay', fn ($j) => $j->on('ay.school_id', '=', 'enrollments.school_id')->on('ay.id', '=', 'enrollments.year_id'))
            ->where('enrollments.starts_on', '<', $target->ends_on)
            ->whereRaw('COALESCE(enrollments.ends_on, ay.ends_on) > ?', [$target->starts_on])->exists();
        if ($overlap) {
            return $row + ['disposition' => 'conflict', 'message' => 'The candidate destination overlaps another enrollment. Review the existing plan.'];
        }

        return $row + ['disposition' => 'new', 'message' => 'Create a separate enrollment for the destination year.'];
    }

    private function nextYears(int $school): Builder
    {
        return StudentData::scoped('academic_years', $school)->orderBy('starts_on')->orderBy('id');
    }

    private function sections(int $school): Builder
    {
        return StudentData::scoped('sections', $school)
            ->join('academic_years as y', fn ($j) => $j->on('y.school_id', '=', 'sections.school_id')->on('y.id', '=', 'sections.year_id'))
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'sections.school_id')->on('yc.id', '=', 'sections.year_class_id'))
            ->join('classes as c', fn ($j) => $j->on('c.school_id', '=', 'sections.school_id')->on('c.id', '=', 'yc.class_id'));
    }

    private function sectionColumns(): array
    {
        return ['sections.id', 'sections.name', 'sections.year_id', 'sections.year_class_id', 'sections.is_active', 'sections.capacity',
            'y.name as year_name', 'y.starts_on', 'y.ends_on', 'y.status as year_status', 'c.name as class_name',
            'c.id as class_id', 'c.is_active as class_active', 'yc.is_active as offering_active'];
    }

    private function peak(int $school, array $section): int
    {
        $events = [];
        $placements = StudentData::scoped('enrollment_placements', $school)->where('section_id', $section['id'])->orderBy('id')->get(['starts_on', 'ends_on']);
        foreach ($placements as $interval) {
            $start = max($interval->starts_on, $section['starts_on']);
            $end = min($interval->ends_on ?? $section['ends_on'], $section['ends_on']);
            if ($end > $start) {
                $events[$start] = ($events[$start] ?? 0) + 1;
                $events[$end] = ($events[$end] ?? 0) - 1;
            }
        }
        ksort($events);
        $max = $active = 0;
        foreach ($events as $delta) {
            $active += $delta;
            $max = max($max, $active);
        }

        return $max;
    }

    private function project(int $school, object $row, bool $detail): array
    {
        $data = StudentData::fields($row, ['id', 'exam_id', 'exam_name', 'source_year_id', 'result_revision', 'reason', 'row_count', 'created_at']);
        if ($detail) {
            $data['rows'] = StudentData::scoped('promotion_outcomes', $school)->where('batch_id', $row->id)->orderBy('id')->get()
                ->map(fn ($outcome) => StudentData::fields($outcome, ['student_id', 'student_name', 'admission_no', 'outcome',
                    'disposition', 'message', 'target_section_id', 'target_enrollment_id', 'effective_on']))
                ->all();
        }

        return $data;
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
