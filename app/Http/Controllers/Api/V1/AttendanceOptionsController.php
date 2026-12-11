<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Attendance\AttendanceAccess;
use App\Domain\Students\StudentData;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AttendanceOptionsController
{
    public function __invoke(Request $request): JsonResponse
    {
        $actor = $request->user();
        AttendanceAccess::require($actor);
        $input = $request->validate([
            'year_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'section_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'date' => ['sometimes', 'required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);
        $school = $actor->school_id;
        $today = StudentData::today($actor->school);
        $date = $input['date'] ?? $today;
        $current = StudentData::scoped('active_academic_years', $school)->value('year_id');
        $global = AttendanceAccess::all($actor);
        $years = StudentData::scoped('academic_years', $school)
            ->when(! $global, fn (Builder $query) => $query->whereExists(
                AttendanceAccess::assignments($actor)->whereColumn('a.year_id', 'academic_years.id'),
            ))
            ->orderByDesc('starts_on')->get(['id', 'name', 'starts_on', 'ends_on', 'status']);
        $default = $years->first(fn (object $r) => $r->starts_on <= $date && $r->ends_on > $date)?->id
            ?? $years->firstWhere('id', $current)?->id ?? $years->first()?->id;
        if (isset($input['year_id'])) {
            abort_unless($years->firstWhere('id', (int) $input['year_id']), 404, 'Academic year is not available in your attendance scope.');
        }
        $year = (int) ($input['year_id'] ?? $default ?? 0);
        $section = isset($input['section_id']) ? (int) $input['section_id'] : null;
        if ($section !== null) {
            AttendanceAccess::section($actor, $year, $section, $date);
        }

        $effective = fn (Builder $q) => $q->where('a.starts_on', '<=', $date)
            ->where(fn (Builder $w) => $w->whereNull('a.ends_on')->orWhere('a.ends_on', '>', $date));
        $sections = $year > 0 ? StudentData::scoped('sections', $school)->where('sections.year_id', $year)
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'sections.school_id')->on('yc.id', '=', 'sections.year_class_id'))
            ->join('classes as c', fn ($j) => $j->on('c.school_id', '=', 'sections.school_id')->on('c.id', '=', 'yc.class_id'))
            ->when(! $global, fn (Builder $q) => $q->whereExists(
                $effective(AttendanceAccess::assignments($actor)->whereColumn('a.section_id', 'sections.id')->whereColumn('a.year_id', 'sections.year_id')),
            ))
            ->orderBy('c.name')->orderBy('sections.code')->get([
                'sections.id', 'sections.year_id', 'sections.year_class_id', 'sections.name', 'c.name as class_name',
            ])->all() : [];

        $placement = 'enrollment_placements';
        $studentQuery = StudentData::scoped($placement, $school)
            ->join('students', fn ($j) => $j->on('students.school_id', '=', $placement.'.school_id')->on('students.id', '=', $placement.'.student_id'))
            ->join('academic_years as y', fn ($j) => $j->on('y.school_id', '=', $placement.'.school_id')->on('y.id', '=', $placement.'.year_id'))
            ->where($placement.'.year_id', $year)
            ->when($section !== null, fn (Builder $q) => $q->where($placement.'.section_id', $section))
            ->where($placement.'.starts_on', '<=', $date)->where('y.ends_on', '>', $date)
            ->where(fn (Builder $q) => $q->whereNull($placement.'.ends_on')->orWhere($placement.'.ends_on', '>', $date))
            ->when(! $global, fn (Builder $q) => $q->whereExists(
                $effective(AttendanceAccess::assignments($actor)->whereColumn('a.section_id', $placement.'.section_id')
                    ->whereColumn('a.year_id', $placement.'.year_id')),
            ))
            ->orderBy('students.name')->orderBy('students.id')->select('students.id', 'students.name', 'students.admission_no',
                $placement.'.year_id', $placement.'.section_id', $placement.'.enrollment_id');
        StudentData::search($studentQuery, ['students.name', 'students.admission_no'], $input['q'] ?? null);
        $students = $studentQuery->paginate((int) ($input['per_page'] ?? 30), ['*'], 'page', (int) ($input['page'] ?? 1));

        return response()->json(['data' => [
            'today' => $today, 'default_year_id' => $default, 'selected_year_id' => $year ?: null,
            'years' => $years->map(fn (object $r) => (array) $r + ['is_current' => (int) $r->id === (int) $current])->all(),
            'sections' => $sections,
            'students' => $students->items(),
            'student_meta' => ['current_page' => $students->currentPage(), 'last_page' => $students->lastPage(),
                'per_page' => $students->perPage(), 'total' => $students->total()],
        ]]);
    }
}
