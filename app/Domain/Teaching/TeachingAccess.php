<?php

namespace App\Domain\Teaching;

use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class TeachingAccess
{
    public const PERMISSIONS = [
        'timetable.view' => 'View the timetable within the assigned scope',
        'timetable.manage' => 'Configure timetable periods, rooms, schedules and substitutions',
        'homework.view' => 'View homework within assigned subjects',
        'homework.manage' => 'Manage homework and record physical receipts and feedback',
        'homework.all' => 'Manage homework across all sections in this school',
        'teacher_workspace.view' => 'View the teacher workspace',
    ];

    public static function require(User $actor, string ...$grants): void
    {
        foreach ($grants as $grant) {
            abort_unless($actor->allows($grant), 403, 'This teaching operation is not permitted.');
        }
    }

    public static function assignments(int $school): Builder
    {
        return DB::table('teacher_assignments as ta')
            ->join('staff as st', fn ($j) => $j->on('st.school_id', '=', 'ta.school_id')->on('st.id', '=', 'ta.staff_id'))
            ->where('ta.school_id', $school)->where('ta.is_active', true)
            ->where('st.is_active', true)->where('st.is_teaching_eligible', true);
    }

    public static function on(Builder $query, string $on): Builder
    {
        return $query->where('ta.starts_on', '<=', $on)
            ->where(fn (Builder $q) => $q->whereNull('ta.ends_on')->orWhere('ta.ends_on', '>', $on));
    }

    public static function today(School $school): string
    {
        return StudentData::today($school);
    }

    public static function current(int $school): ?int
    {
        $id = StudentData::scoped('active_academic_years', $school)->value('year_id');

        return $id === null ? null : (int) $id;
    }

    public static function context(int $school, array $input, bool $open = false): object
    {
        $year = StudentData::find('academic_years', $school, $input['year_id']);
        abort_if($open ? $year->status !== 'open' : $year->status === 'closed', 409, 'This academic year is not writable.');
        $section = self::sections($school)->where('s.year_id', $year->id)->where('s.id', $input['section_id'])
            ->first(['s.id', 's.year_class_id']);
        StudentData::require($section !== null, 'section_id', 'Select an active section in this academic year.');
        $course = self::courses($school)->where('cs.year_id', $year->id)->where('cs.year_class_id', $section->year_class_id)
            ->where('cs.id', $input['class_subject_id'])->exists();
        StudentData::require($course, 'class_subject_id', 'Select an active subject assigned to this class.');

        return $section;
    }

    public static function sections(int $school): Builder
    {
        return DB::table('sections as s')
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 's.school_id')->on('yc.id', '=', 's.year_class_id'))
            ->join('classes as c', fn ($j) => $j->on('c.school_id', '=', 'yc.school_id')->on('c.id', '=', 'yc.class_id'))
            ->where('s.school_id', $school)->where('s.is_active', true)->where('yc.is_active', true)->where('c.is_active', true);
    }

    public static function courses(int $school): Builder
    {
        return DB::table('class_subjects as cs')
            ->join('subjects as sub', fn ($j) => $j->on('sub.school_id', '=', 'cs.school_id')->on('sub.id', '=', 'cs.subject_id'))
            ->where('cs.school_id', $school)->where('cs.is_active', true)->where('sub.is_active', true);
    }

    public static function roster(int $school, int $year, string $on): Builder
    {
        return DB::table('enrollment_placements as p')
            ->join('enrollments as en', fn ($j) => $j->on('en.school_id', '=', 'p.school_id')->on('en.id', '=', 'p.enrollment_id'))
            ->join('students as stu', fn ($j) => $j->on('stu.school_id', '=', 'p.school_id')->on('stu.id', '=', 'p.student_id'))
            ->where('p.school_id', $school)->where('p.year_id', $year)
            ->where('p.starts_on', '<=', $on)->where('en.starts_on', '<=', $on)
            ->where(fn (Builder $q) => $q->whereNull('p.ends_on')->orWhere('p.ends_on', '>', $on))
            ->where(fn (Builder $q) => $q->whereNull('en.ends_on')->orWhere('en.ends_on', '>', $on));
    }
}
