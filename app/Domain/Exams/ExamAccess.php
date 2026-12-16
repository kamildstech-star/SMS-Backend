<?php

namespace App\Domain\Exams;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ExamAccess
{
    public static function require(User $actor, ?string $grant = null, bool $all = false): void
    {
        abort_unless($actor->allows('exams.view') && ($grant === null || $actor->allows($grant))
            && (! $all || $actor->allows('exams.all')), 403, 'You do not have permission for this exam operation.');
    }

    /** A subject assignment must apply on the actual assessment date. */
    public static function subjects(User $actor, object $exam): Builder
    {
        $query = DB::table('exam_subjects as es')
            ->where('es.school_id', $actor->school_id)->where('es.exam_id', $exam->id);
        if (! $actor->allows('exams.all')) {
            $query->whereExists(self::assignments($actor)->where('ta.section_id', $exam->section_id)
                ->whereColumn('ta.class_subject_id', 'es.class_subject_id')
                ->whereColumn('ta.starts_on', '<=', 'es.scheduled_on')
                ->where(fn (Builder $q) => $q->whereNull('ta.ends_on')->orWhereColumn('ta.ends_on', '>', 'es.scheduled_on')));
        }

        return $query;
    }

    public static function scope(User $actor): Builder
    {
        $query = DB::table('exams')->where('exams.school_id', $actor->school_id);
        if (! $actor->allows('exams.all')) {
            $query->whereExists(self::assignments($actor)
                ->join('exam_subjects as es', fn ($j) => $j->on('es.school_id', '=', 'ta.school_id')->on('es.class_subject_id', '=', 'ta.class_subject_id'))
                ->whereColumn('es.exam_id', 'exams.id')->whereColumn('ta.section_id', 'exams.section_id')
                ->whereColumn('ta.starts_on', '<=', 'es.scheduled_on')
                ->where(fn (Builder $q) => $q->whereNull('ta.ends_on')->orWhereColumn('ta.ends_on', '>', 'es.scheduled_on')));
        }

        return $query;
    }

    private static function assignments(User $actor): Builder
    {
        return DB::table('teacher_assignments as ta')
            ->join('staff as staff_actor', fn ($j) => $j->on('staff_actor.school_id', '=', 'ta.school_id')->on('staff_actor.id', '=', 'ta.staff_id'))
            ->where('ta.school_id', $actor->school_id)->where('staff_actor.user_id', $actor->id)
            ->where('staff_actor.is_active', true)->where('staff_actor.is_teaching_eligible', true)
            ->where('ta.is_active', true)->where('ta.role', 'subject')->selectRaw('1');
    }
}
