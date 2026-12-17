<?php

namespace App\Domain\Teaching;

use App\Domain\Students\StudentData;
use App\Models\User;

final class TeacherWorkspace
{
    public function __construct(private readonly Timetable $timetable, private readonly Homework $homework) {}

    public function show(User $actor, array $input): array
    {
        TeachingAccess::require($actor, 'teacher_workspace.view');
        $d = StudentData::validate($input, ['on' => ['date_format:Y-m-d']]);
        $today = TeachingAccess::today($actor->school);
        $on = $d['on'] ?? $today;
        $school = (int) $actor->school_id;
        $year = StudentData::scoped('academic_years', $school)->where('starts_on', '<=', $on)->where('ends_on', '>', $on)
            ->whereIn('status', ['open', 'closed'])->orderByDesc('starts_on')->first(['id']);
        $base = ['today' => $today, 'on' => $on, 'year_id' => $year ? (int) $year->id : null,
            'classes' => [], 'students' => [], 'student_total' => 0, 'schedule' => [], 'homework' => []];
        if ($year === null) {
            return $base;
        }
        $a = TeachingAccess::on(TeachingAccess::assignments($school)->where('st.user_id', $actor->id)
            ->where('ta.year_id', $year->id), $on);
        // A historic date must not restore an expired relationship to pupil data.
        $assignment = TeachingAccess::on($a, $today)->get(['ta.section_id', 'ta.class_subject_id']);
        $ids = $assignment->pluck('section_id')->unique()->all();
        $students = TeachingAccess::roster($school, $year->id, $on)->whereIn('p.section_id', $ids);
        $counts = (clone $students)->groupBy('p.section_id')->select('p.section_id')
            ->selectRaw('count(distinct p.student_id) as total')->pluck('total', 'p.section_id');
        $courseIds = $assignment->pluck('class_subject_id')->filter()->unique()->all();
        $subjects = TeachingAccess::courses($school)->whereIn('cs.id', $courseIds)->pluck('sub.name', 'cs.id');
        $sections = TeachingAccess::sections($school)->whereIn('s.id', $ids)->orderBy('c.name')->orderBy('s.name')
            ->get(['s.id', 's.name', 'c.name as class_name']);
        $names = $sections->keyBy('id');
        $rows = (clone $students)->whereIn('p.section_id', $sections->pluck('id'))->orderBy('stu.name')->orderBy('stu.id')
            ->limit(200)->get(['stu.id', 'stu.name', 'stu.admission_no', 'p.section_id']);

        return array_replace($base, [
            'classes' => $sections->map(fn ($s) => StudentData::fields($s, ['id', 'name', 'class_name']) + [
                'student_count' => (int) ($counts[$s->id] ?? 0),
                'subjects' => $assignment->where('section_id', $s->id)->pluck('class_subject_id')->map(fn ($id) => $subjects[$id] ?? null)
                    ->filter()->unique()->values()->all(),
            ])->all(),
            'students' => $rows->map(fn ($r) => StudentData::fields($r, ['id', 'name', 'admission_no', 'section_id']) + [
                'class_name' => $names[$r->section_id]->class_name, 'section_name' => $names[$r->section_id]->name,
            ])->all(),
            'student_total' => (int) $counts->only($sections->pluck('id')->all())->sum(),
            'schedule' => $this->timetable->list($actor, ['year_id' => (int) $year->id, 'on' => $on], true),
            'homework' => $actor->allows('homework.view') ? array_slice($this->homework->list($actor, ['year_id' => (int) $year->id], true), 0, 10) : [],
        ]);
    }
}
