<?php

namespace App\Domain\Assessments;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class AssessmentHistory
{
    /** Called inside the school lock before an effective-dated placement change. */
    public static function retainsPlacement(int $school, int $placement, string $end): void
    {
        $conflict = DB::table('exam_results as result')
            ->join('exams as exam', fn (JoinClause $join) => $join
                ->on('exam.school_id', '=', 'result.school_id')->on('exam.id', '=', 'result.exam_id'))
            ->where('result.school_id', $school)->where('result.placement_id', $placement)
            ->where('exam.roster_on', '>=', $end)->exists();
        abort_if($conflict, 409, 'Published assessment history exists on or after this date. Choose an effective date that preserves the assessed placement.');
    }

    /** Protect recorded work before a year becomes permanently read-only. */
    public static function hasInProgressExams(int $school, int $year): bool
    {
        return DB::table('exams as exam')->where('exam.school_id', $school)->where('exam.year_id', $year)
            ->where('exam.status', '!=', 'published')
            ->where(fn (Builder $query) => $query->whereIn('exam.status', ['submitted', 'approved'])
                ->orWhere('exam.published_revision', '>', 0)
                ->orWhereExists(fn (Builder $marks) => $marks->selectRaw('1')->from('exam_marks as mark')
                    ->whereColumn('mark.school_id', 'exam.school_id')->whereColumn('mark.exam_id', 'exam.id')))
            ->exists();
    }

    /** Bounds are half-open, matching the academic year and term models. */
    public static function outsidePeriod(int $school, string $column, int $id, string $starts, string $ends): bool
    {
        $exams = DB::table('exams as exam')->where('exam.school_id', $school)->where('exam.'.$column, $id);

        return (clone $exams)->where(fn (Builder $query) => $query
            ->where('exam.roster_on', '<', $starts)->orWhere('exam.roster_on', '>=', $ends))->exists()
            || $exams->join('exam_subjects as subject', fn (JoinClause $join) => $join
                ->on('subject.school_id', '=', 'exam.school_id')->on('subject.exam_id', '=', 'exam.id'))
                ->where(fn (Builder $query) => $query
                    ->where('subject.scheduled_on', '<', $starts)->orWhere('subject.scheduled_on', '>=', $ends))->exists();
    }
}
