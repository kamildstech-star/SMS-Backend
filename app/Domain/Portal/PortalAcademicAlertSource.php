<?php

namespace App\Domain\Portal;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class PortalAcademicAlertSource
{
    public const HOMEWORK = 'homework.published';

    public const RESULT = 'result.published';

    /** @return iterable<array{school_id:int,type:string,subject_id:int,student_id:int}> */
    public static function candidates(string $cutoff, int $limit = 500): iterable
    {
        foreach ([self::HOMEWORK, self::RESULT] as $type) {
            // Each source has its own bounded batch so a busy homework stream cannot starve results.
            $rows = self::eligible($type)->where('source.created_at', '>', $cutoff)
                ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('portal_notification_events as queued')
                    ->whereColumn('queued.school_id', 'source.school_id')->where('queued.type', $type)
                    ->whereColumn('queued.subject_id', 'source.id'))
                ->orderBy('source.created_at')->orderBy('source.id')->limit(max(1, min(500, $limit)))
                ->get(['source.id', 'source.school_id', 'source.student_id']);

            foreach ($rows as $row) {
                yield ['school_id' => (int) $row->school_id, 'type' => $type, 'subject_id' => (int) $row->id,
                    'student_id' => (int) $row->student_id];
            }
        }
    }

    /** Recheck the source independently of the caller's verified pupil scope. */
    public static function visible(object $event): bool
    {
        return in_array($event->type, [self::HOMEWORK, self::RESULT], true)
            && self::eligible($event->type)->where('source.school_id', $event->school_id)
                ->where('source.id', $event->subject_id)->where('source.student_id', $event->student_id)->exists();
    }

    private static function eligible(string $type): Builder
    {
        if ($type === self::HOMEWORK) {
            // A frozen receipt is created at publication, is pupil-specific, and its created_at
            // does not change if work is later received or reviewed. Do not use updated_at.
            return DB::table('homework_receipts as source')
                ->join('homework_assignments as homework', fn (JoinClause $j) => $j->on('homework.school_id', '=', 'source.school_id')
                    ->on('homework.year_id', '=', 'source.year_id')->on('homework.id', '=', 'source.homework_id'))
                ->join('academic_years as year', fn (JoinClause $j) => $j->on('year.school_id', '=', 'homework.school_id')
                    ->on('year.id', '=', 'homework.year_id'))
                ->join('class_subjects as course', fn (JoinClause $j) => $j->on('course.school_id', '=', 'homework.school_id')
                    ->on('course.id', '=', 'homework.class_subject_id'))
                ->join('subjects as subject', fn (JoinClause $j) => $j->on('subject.school_id', '=', 'course.school_id')
                    ->on('subject.id', '=', 'course.subject_id'))
                ->whereIn('homework.status', ['published', 'closed'])->whereNotNull('homework.published_on');
        }

        // A new published revision has a new result row per pupil. A correction draft
        // retains the previously published revision until its own independent publication.
        return DB::table('exam_results as source')
            ->join('exams as exam', fn (JoinClause $j) => $j->on('exam.school_id', '=', 'source.school_id')
                ->on('exam.id', '=', 'source.exam_id')->on('exam.published_revision', '=', 'source.revision'))
            ->where('exam.published_revision', '>', 0)->whereNotNull('exam.published_at');
    }
}
