<?php

namespace App\Domain\Portal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PortalAttendanceAlertSource
{
    public static function candidates(string $cutoff, int $limit = 100): iterable
    {
        $rows = self::source()
            ->where('source.created_at', '>', $cutoff)
            ->whereNotExists(fn (Builder $q) => $q->from('portal_notification_events as queued')
                ->whereColumn('queued.school_id', 'source.school_id')
                ->whereColumn('queued.subject_id', 'source.id')
                ->whereColumn('queued.type', 'source.event_type'))
            ->orderBy('source.created_at')->orderBy('source.id')->limit($limit)
            ->get(['source.school_id', 'source.id as subject_id', 'record.student_id', 'source.event_type as type']);

        foreach ($rows as $row) {
            yield (array) $row;
        }
    }

    public static function visible(object $event): bool
    {
        return self::source()->where('source.school_id', $event->school_id)
            ->where('source.id', $event->subject_id)->where('source.event_type', $event->type)
            ->where('record.student_id', $event->student_id)->exists();
    }

    private static function source(): Builder
    {
        return DB::table('student_attendance_notification_events as source')
            ->join('student_attendance_records as record', fn ($join) => $join
                ->on('record.school_id', '=', 'source.school_id')->on('record.id', '=', 'source.record_id')
                ->on('record.session_id', '=', 'source.session_id'))
            ->join('attendance_sessions as session', fn ($join) => $join
                ->on('session.school_id', '=', 'record.school_id')->on('session.id', '=', 'record.session_id'))
            ->whereIn('session.status', ['submitted', 'locked'])
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $absent) => $absent->where('source.event_type', 'absence.recorded')->where('record.status', 'absent')
                    ->whereColumn('record.version', 'source.record_version'))
                ->orWhere(fn (Builder $corrected) => $corrected->where('source.event_type', 'absence.corrected')
                    ->where('record.status', '<>', 'absent')
                    ->whereNotExists(fn (Builder $newer) => $newer->from('student_attendance_notification_events as newer')
                        ->whereColumn('newer.school_id', 'source.school_id')->whereColumn('newer.record_id', 'source.record_id')
                        ->whereColumn('newer.record_version', '>', 'source.record_version'))
                    // Do not introduce a correction notice for an absence that never reached the inbox.
                    ->whereExists(fn (Builder $prior) => $prior->from('portal_notification_events as published')
                        ->join('student_attendance_notification_events as earlier', fn ($join) => $join
                            ->on('earlier.school_id', '=', 'published.school_id')->on('earlier.id', '=', 'published.subject_id'))
                        ->whereColumn('earlier.school_id', 'source.school_id')->whereColumn('earlier.record_id', 'source.record_id')
                        ->whereRaw('earlier.record_version + 1 = source.record_version')
                        ->where('earlier.event_type', 'absence.recorded')
                        ->where('published.type', 'absence.recorded')->where('published.status', 'ready'))));
    }
}
