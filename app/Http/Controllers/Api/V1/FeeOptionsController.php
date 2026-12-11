<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Fees\FeeAccess;
use App\Domain\Students\StudentData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FeeOptionsController
{
    public function __invoke(Request $request): JsonResponse
    {
        $actor = $request->user();
        FeeAccess::require($actor);
        $filter = $request->validate([
            'year_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'student_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ]);
        $scope = $actor->school_id;
        $current = StudentData::scoped('active_academic_years', $scope)->value('year_id');
        $year = array_key_exists('year_id', $filter) ? StudentData::find('academic_years', $scope, (int) $filter['year_id']) : null;
        $student = array_key_exists('student_id', $filter) ? StudentData::find('students', $scope, (int) $filter['student_id']) : null;
        $selected = $year?->id ?? $current;
        $years = StudentData::scoped('academic_years', $scope)->orderByDesc('starts_on')
            ->get(['id', 'code', 'name', 'status', 'starts_on', 'ends_on'])
            ->map(fn (object $row) => (array) $row + ['is_current' => (int) $row->id === (int) $current])->all();
        $classes = $selected === null ? [] : StudentData::scoped('year_classes', $scope)
            ->where('year_classes.year_id', $selected)
            ->join('classes', fn ($join) => $join->on('classes.school_id', '=', 'year_classes.school_id')->on('classes.id', '=', 'year_classes.class_id'))
            ->orderBy('classes.code')->get(['year_classes.id', 'year_classes.year_id', 'classes.name', 'classes.code'])->all();

        $studentQuery = StudentData::scoped('students', $scope)->select('id', 'name', 'admission_no')->orderBy('name')->orderBy('id');
        if ($student !== null) {
            $studentQuery->where('id', $student->id);
        } else {
            StudentData::search($studentQuery, ['name', 'admission_no'], $filter['q'] ?? null);
        }
        $students = $studentQuery->paginate((int) ($filter['per_page'] ?? 30), ['*'], 'page', (int) ($filter['page'] ?? 1));

        $enrollments = [];
        if ($student !== null) {
            $rows = StudentData::scoped('enrollments', $scope)->where('enrollments.student_id', $student->id)
                ->when($year !== null, fn ($q) => $q->where('enrollments.year_id', $year->id))
                ->join('academic_years', fn ($join) => $join->on('academic_years.school_id', '=', 'enrollments.school_id')->on('academic_years.id', '=', 'enrollments.year_id'))
                ->orderByDesc('academic_years.starts_on')->get([
                    'enrollments.id', 'enrollments.year_id', 'academic_years.name as year_name',
                ]);
            $placements = StudentData::scoped('enrollment_placements', $scope)->whereIn('enrollment_id', $rows->pluck('id'))
                ->orderByDesc('starts_on')->orderByDesc('id')
                ->get(['enrollment_id', 'year_class_id', 'class_name_snapshot', 'section_name_snapshot'])->groupBy('enrollment_id');
            $enrollments = $rows->map(function (object $row) use ($placements): array {
                $latest = $placements->get($row->id)?->first();

                return (array) $row + [
                    'year_class_id' => $latest?->year_class_id, 'class_name' => $latest?->class_name_snapshot,
                    'section_name' => $latest?->section_name_snapshot,
                ];
            })->all();
        }

        return response()->json(['data' => [
            'currency' => 'PKR', 'today' => StudentData::today($actor->school), 'default_year_id' => $current,
            'years' => $years, 'year_classes' => $classes, 'students' => $students->items(), 'enrollments' => $enrollments,
            'student_meta' => ['current_page' => $students->currentPage(), 'last_page' => $students->lastPage(),
                'per_page' => $students->perPage(), 'total' => $students->total()],
        ]]);
    }
}
