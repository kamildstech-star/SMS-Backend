<?php

namespace App\Domain\Attendance;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AttendanceAccess
{
    public const CAPABILITIES = [
        'attendance.view' => 'Access attendance workspace',
        'attendance.all' => 'Access all attendance sections in this school',
        'attendance.mark' => 'Create and mark attendance drafts',
        'attendance.submit' => 'Submit completed attendance registers',
        'attendance.lock' => 'Lock submitted attendance registers',
        'attendance.correct' => 'Request recorded attendance corrections',
        'attendance.correct.review' => 'Review attendance corrections',
        'attendance.leave.request' => 'Record student leave requests',
        'attendance.leave.review' => 'Review student leave requests',
        'attendance.reports' => 'Read attendance reports in authorized sections',
        'attendance.override-holiday' => 'Record attendance on a calendar holiday with a reason',
    ];

    public static function require(User $actor, string ...$grants): void
    {
        abort_unless($actor->allows('attendance.view'), 403, 'You do not have access to student attendance.');
        foreach ($grants as $grant) {
            abort_unless($actor->allows($grant), 403, 'You do not have permission for this attendance action.');
        }
    }

    public static function all(User $actor): bool
    {
        return $actor->allows('attendance.all');
    }

    public static function section(User $actor, int $year, int $section, string $date): object
    {
        self::require($actor);
        $scope = DB::table('sections')
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'sections.school_id')->on('yc.id', '=', 'sections.year_class_id'))
            ->join('classes as c', fn ($j) => $j->on('c.school_id', '=', 'sections.school_id')->on('c.id', '=', 'yc.class_id'))
            ->join('academic_years as ay', fn ($j) => $j->on('ay.school_id', '=', 'sections.school_id')->on('ay.id', '=', 'sections.year_id'))
            ->where('sections.school_id', $actor->school_id)->where('sections.year_id', $year)->where('sections.id', $section)
            ->first(['sections.id', 'sections.year_id', 'sections.year_class_id', 'sections.code', 'sections.name',
                'c.name as class_name', 'ay.name as year_name', 'ay.status as year_status',
                'ay.starts_on as year_starts_on', 'ay.ends_on as year_ends_on']);
        abort_if($scope === null, 404, 'Section not found in the selected academic year.');
        abort_unless(self::all($actor) || self::assignments($actor)
            ->where('a.year_id', $year)->where('a.section_id', $section)
            ->where('a.starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>', $date))->exists(),
            403, 'You are not assigned to this section on the selected date.');

        return $scope;
    }

    /** A single assignment must cover an entire leave interval. */
    public static function covers(User $actor, int $year, int $section, string $start, string $through): bool
    {
        self::require($actor);

        return self::all($actor) || self::assignments($actor)->where('a.year_id', $year)->where('a.section_id', $section)
            ->where('a.starts_on', '<=', $start)
            ->where(fn (Builder $q) => $q->whereNull('a.ends_on')->orWhere('a.ends_on', '>', $through))->exists();
    }

    public static function scopeSessions(Builder $query, User $actor, string $alias = 'attendance_sessions'): Builder
    {
        self::require($actor);
        $query->where($alias.'.school_id', $actor->school_id);
        if (! self::all($actor)) {
            $query->whereExists(self::assignments($actor)
                ->whereColumn('a.year_id', $alias.'.year_id')
                ->whereColumn('a.section_id', $alias.'.section_id')
                ->whereColumn('a.starts_on', '<=', $alias.'.attendance_date')
                ->where(fn (Builder $q) => $q->whereNull('a.ends_on')->orWhereColumn('a.ends_on', '>', $alias.'.attendance_date')));
        }

        return $query;
    }

    public static function assignments(User $actor): Builder
    {
        return DB::table('teacher_assignments as a')
            ->join('staff as staff_actor', fn ($j) => $j->on('staff_actor.school_id', '=', 'a.school_id')->on('staff_actor.id', '=', 'a.staff_id'))
            ->where('a.school_id', $actor->school_id)->where('staff_actor.user_id', $actor->id)
            ->where('staff_actor.is_active', true)->where('staff_actor.is_teaching_eligible', true)
            ->where('a.is_active', true)->where('a.role', 'homeroom')->select('a.id');
    }
}
