<?php

namespace App\Domain\Exams;

use App\Domain\Access\AccessAdministration;
use App\Domain\Attendance\AttendanceRoster;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;

final class ExamCatalog
{
    public function __construct(private AccessAdministration $writes, private AttendanceRoster $rosters) {}

    public function options(User $actor): array
    {
        ExamAccess::require($actor);
        $school = (int) $actor->school_id;
        $today = StudentData::today($actor->school);
        if (! $actor->allows('exams.all')) {
            return ['today' => $today, 'years' => [], 'terms' => [], 'sections' => [], 'types' => [], 'class_subjects' => []];
        }
        $years = StudentData::scoped('academic_years', $school)->orderByDesc('starts_on')->limit(100)
            ->get(['id', 'name', 'starts_on', 'ends_on', 'status']);
        $terms = StudentData::scoped('academic_terms', $school)->where('is_active', true)->whereIn('year_id', $years->pluck('id'))
            ->orderBy('starts_on')->limit(500)->get(['id', 'year_id', 'name', 'starts_on', 'ends_on']);
        $sections = self::sectionQuery($school)->where('sections.is_active', true)->where('yc.is_active', true)->where('c.is_active', true)
            ->whereIn('sections.year_id', $years->pluck('id'))->orderBy('c.name')->orderBy('sections.name')->limit(1000)
            ->get(['sections.id', 'sections.year_id', 'sections.year_class_id', 'sections.name', 'c.name as class_name']);
        $courses = self::courseQuery($school)->whereIn('class_subjects.year_class_id', $sections->pluck('year_class_id')->unique())
            ->orderBy('s.name')->limit(2500)->get(['class_subjects.id', 'class_subjects.year_id', 'class_subjects.year_class_id', 's.name']);

        return ['today' => $today, 'years' => $years, 'terms' => $terms, 'sections' => $sections,
            'types' => $this->types($actor), 'class_subjects' => $courses];
    }

    public function types(User $actor): array
    {
        ExamAccess::require($actor, all: true);

        return StudentData::scoped('exam_types', $actor->school_id)->orderBy('name')->orderBy('id')->limit(100)->get()
            ->map(fn ($row) => StudentData::fields($row, ['id', 'code', 'name', 'is_active']))->all();
    }

    public function type(User $actor, ?int $id, array $input): array
    {
        ExamAccess::require($actor, 'exams.manage', true);
        $d = StudentData::validate($input, ['code' => ['required', 'string', 'max:32', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'name' => ['required', 'string', 'max:120'], 'is_active' => ['sometimes', 'boolean']]);
        $d['code'] = strtoupper($d['code']);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d) {
            ExamAccess::require($current, 'exams.manage', true);
            if ($id !== null) {
                StudentData::find('exam_types', $school->id, $id);
            } else {
                StudentData::require(StudentData::scoped('exam_types', $school->id)->count() < 100, 'code', 'This school can define up to 100 exam types.');
            }
            $query = StudentData::scoped('exam_types', $school->id)->where('code', $d['code']);
            StudentData::require(! $query->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 'code', 'This exam type code already exists.');
            if ($id === null) {
                $id = StudentData::insert('exam_types', $school->id, $d);
            } else {
                StudentData::update('exam_types', $school->id, $id, $d);
            }
            Audit::record($school->id, $current->id, 'exams.type.saved', 'exam_type', $id);

            return StudentData::fields(StudentData::find('exam_types', $school->id, $id), ['id', 'code', 'name', 'is_active']);
        });
    }

    public function index(User $actor, array $input): array
    {
        ExamAccess::require($actor);
        $d = StudentData::validate($input, ['year_id' => ['sometimes', 'integer', 'min:1'],
            'section_id' => ['sometimes', 'integer', 'min:1'], 'status' => ['sometimes', 'in:draft,submitted,approved,published'],
            'q' => ['sometimes', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100']]);
        $query = ExamAccess::scope($actor);
        foreach (Arr::only($d, ['year_id', 'section_id', 'status']) as $key => $value) {
            $query->where('exams.'.$key, $value);
        }
        StudentData::search($query, ['exams.name', 'exams.section_name', 'exams.class_name'], $d['q'] ?? null);

        return StudentData::page($query->orderByDesc('roster_on')->orderByDesc('id'), $d, fn ($rows) => array_map(ExamData::project(...), $rows));
    }

    public function detail(User $actor, int $id): array
    {
        ExamAccess::require($actor);
        $exam = ExamAccess::scope($actor)->where('exams.id', $id)->first();
        abort_if($exam === null, 404, 'Exam not found or unavailable.');

        return ExamData::detail($actor, $exam);
    }

    public function create(User $actor, array $input): array
    {
        ExamAccess::require($actor, 'exams.manage', true);
        $d = StudentData::validate($input, ['exam_type_id' => StudentData::id(), 'year_id' => StudentData::id(),
            'term_id' => StudentData::id(), 'section_id' => StudentData::id(), 'roster_on' => StudentData::date(),
            'name' => ['required', 'string', 'max:140'], 'pass_basis_points' => ['required', 'integer', 'between:1,10000']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($d) {
            ExamAccess::require($current, 'exams.manage', true);
            $scope = self::sectionQuery($school->id)->where('sections.id', $d['section_id'])->where('sections.year_id', $d['year_id'])
                ->where('sections.is_active', true)->where('yc.is_active', true)->where('c.is_active', true)
                ->first(['sections.id', 'sections.year_id', 'sections.year_class_id', 'sections.name', 'yc.grading_scale_id', 'c.name as class_name']);
            StudentData::require($scope !== null, 'section_id', 'Choose an active section in the selected year.');
            $year = StudentData::find('academic_years', $school->id, $d['year_id']);
            $term = StudentData::find('academic_terms', $school->id, $d['term_id']);
            $type = StudentData::find('exam_types', $school->id, $d['exam_type_id']);
            StudentData::require($year->status === 'open', 'year_id', 'Only the open school year accepts new exams.');
            StudentData::require($type->is_active, 'exam_type_id', 'Choose an active exam type.');
            StudentData::require((int) $term->year_id === $d['year_id'] && $term->is_active, 'term_id', 'Choose an active term within the selected year.');
            StudentData::require($d['roster_on'] >= $term->starts_on && $d['roster_on'] < $term->ends_on
                && $d['roster_on'] <= StudentData::today($school), 'roster_on', 'Choose a roster date within the selected term, no later than today.');
            StudentData::require(! StudentData::scoped('exams', $school->id)->where('term_id', $term->id)->where('section_id', $scope->id)
                ->whereRaw('lower(name) = ?', [mb_strtolower($d['name'])])->exists(), 'name', 'An exam with this name already exists for this term and section.');
            $roster = $this->rosters->eligible($school->id, $scope, $d['roster_on']);
            $this->rosters->assertLimit($roster);
            StudentData::require($roster->isNotEmpty(), 'roster_on', 'No students were enrolled in this section on the selected date.');
            $snapshot = null;
            if ($scope->grading_scale_id !== null) {
                $scale = StudentData::find('grading_scales', $school->id, $scope->grading_scale_id);
                StudentData::require((bool) $scale->is_active, 'section_id', 'The linked grading scale is not active.');
                $bands = StudentData::scoped('grading_bands', $school->id)->where('grading_scale_id', $scale->id)->orderBy('position')->get()
                    ->map(fn ($b) => ['name' => $b->name, 'min' => ExamData::decimalBasisPoints((string) $b->min_score),
                        'max' => ExamData::decimalBasisPoints((string) $b->max_score)])->all();
                $snapshot = json_encode(['name' => $scale->name, 'id' => $scale->id, 'version' => $scale->version, 'bands' => $bands], JSON_THROW_ON_ERROR);
            }
            $id = StudentData::insert('exams', $school->id, $d + ['year_class_id' => $scope->year_class_id,
                'type_name' => $type->name, 'term_name' => $term->name, 'year_name' => $year->name, 'class_name' => $scope->class_name,
                'section_name' => $scope->name, 'school_name' => $school->name, 'grading_snapshot' => $snapshot]);
            foreach ($roster as $student) {
                StudentData::insert('exam_roster', $school->id, ['exam_id' => $id, 'student_id' => $student->student_id,
                    'year_id' => $scope->year_id, 'year_class_id' => $scope->year_class_id, 'section_id' => $scope->id,
                    'enrollment_id' => $student->enrollment_id, 'placement_id' => $student->placement_id, 'name' => $student->student_name, 'admission_no' => $student->admission_no]);
            }
            Audit::record($school->id, $current->id, 'exams.created', 'exam', $id, ['roster_size' => $roster->count()]);

            return $this->detail($current, $id);
        });
    }

    public static function sectionQuery(int $school): Builder
    {
        return StudentData::scoped('sections', $school)
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'sections.school_id')->on('yc.id', '=', 'sections.year_class_id'))
            ->join('classes as c', fn ($j) => $j->on('c.school_id', '=', 'yc.school_id')->on('c.id', '=', 'yc.class_id'));
    }

    public static function courseQuery(int $school): Builder
    {
        return StudentData::scoped('class_subjects', $school)->where('class_subjects.is_active', true)->where('s.is_active', true)
            ->join('subjects as s', fn ($j) => $j->on('s.school_id', '=', 'class_subjects.school_id')->on('s.id', '=', 'class_subjects.subject_id'));
    }
}
