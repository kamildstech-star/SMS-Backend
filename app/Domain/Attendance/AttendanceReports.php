<?php

namespace App\Domain\Attendance;

use App\Domain\Students\StudentData;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class AttendanceReports
{
    private const STATUSES = ['present', 'late', 'absent', 'leave'];

    public function read(User $actor, array $filters, ?int $studentId = null): array
    {
        AttendanceAccess::require($actor, 'attendance.reports');
        [$from, $to] = $this->dates($actor, $filters);

        return DB::transaction(function () use ($actor, $filters, $studentId, $from, $to): array {
            $this->validateScope($actor, $filters, $from, $to);
            $facts = $this->facts($actor, $filters, $from, $to, $studentId);
            $student = $studentId === null ? [] : [
                'student' => $this->student($actor, $studentId, $facts, $filters, $from, $to),
            ];
            $groups = $this->groups($facts);
            $totals = array_fill_keys(self::STATUSES, 0);
            foreach ($groups as $group) {
                foreach (self::STATUSES as $status) {
                    $totals[$status] += $group[$status];
                }
            }

            $rows = StudentData::page($this->newestFirst(clone $facts)->select([
                's.attendance_date as date', 's.attendance_date', 's.id as session_id',
                's.section_name', 's.class_name', 's.year_name', 'r.status',
                'r.student_id', 'r.student_name', 'r.admission_no', 'r.original_status',
            ]), $filters, static fn (array $items): array => array_map(
                static fn (object $row): array => StudentData::fields($row, [
                    'date', 'attendance_date', 'session_id', 'section_name', 'class_name', 'year_name',
                    'status', 'student_id', 'student_name', 'admission_no', 'original_status',
                ]),
                $items
            ));

            return [
                'from' => $from, 'to' => $to, ...$student, 'totals' => $this->totals($totals),
                'rows' => $rows['data'], 'row_meta' => $rows['meta'], 'groups' => $groups,
            ];
        });
    }

    private function dates(User $actor, array $filters): array
    {
        if (isset($filters['from'], $filters['to'])) {
            $from = CarbonImmutable::parse($filters['from'], 'UTC');
            $to = CarbonImmutable::parse($filters['to'], 'UTC');
            StudentData::require($from->diffInDays($to) < 93, 'to', 'Select at most 93 calendar days, including both endpoints.');
        } else {
            $month = $filters['month'] ?? substr(StudentData::today($actor->school), 0, 7);
            $from = CarbonImmutable::parse($month.'-01', 'UTC');
            $to = $from->endOfMonth();
        }

        return [$from->toDateString(), $to->toDateString()];
    }

    private function validateScope(User $actor, array $filters, string $from, string $to): void
    {
        $school = (int) $actor->school_id;
        if (isset($filters['year_id'])) {
            StudentData::find('academic_years', $school, (int) $filters['year_id']);
        }
        if (! isset($filters['section_id'])) {
            return;
        }

        $section = StudentData::scoped('sections', $school)->where('sections.id', $filters['section_id'])
            ->when(isset($filters['year_id']), fn (Builder $query) => $query->where('sections.year_id', $filters['year_id']))
            ->first(['sections.id', 'sections.year_id']);
        abort_if($section === null, 404, 'Attendance section not found for this report.');
        abort_unless(AttendanceAccess::all($actor) || AttendanceAccess::assignments($actor)
            ->where('a.year_id', $section->year_id)->where('a.section_id', $section->id)
            ->where('a.starts_on', '<=', $to)
            ->where(fn (Builder $query) => $query->whereNull('a.ends_on')->orWhere('a.ends_on', '>', $from))
            ->exists(), 404, 'Attendance section not found for this report.');
    }

    private function facts(User $actor, array $filters, string $from, string $to, ?int $studentId): Builder
    {
        $query = DB::table('attendance_sessions as s')
            ->join('student_attendance_records as r', function (JoinClause $join): void {
                $join->on('r.session_id', '=', 's.id');
                foreach (['school_id', 'year_id', 'year_class_id', 'section_id', 'attendance_date', 'context_code'] as $column) {
                    $join->on('r.'.$column, '=', 's.'.$column);
                }
            })
            ->where('s.context_code', 'daily')
            ->whereBetween('s.attendance_date', [$from, $to])
            ->whereIn('s.status', ['submitted', 'locked'])
            ->whereIn('r.status', self::STATUSES)
            ->when(isset($filters['year_id']), fn (Builder $query) => $query->where('s.year_id', $filters['year_id']))
            ->when(isset($filters['section_id']), fn (Builder $query) => $query->where('s.section_id', $filters['section_id']))
            ->when($studentId !== null, fn (Builder $query) => $query->where('r.student_id', $studentId));

        return AttendanceAccess::scopeSessions($query, $actor, 's');
    }

    private function student(User $actor, int $studentId, Builder $facts, array $filters, string $from, string $to): array
    {
        $snapshot = $this->newestFirst(clone $facts)->first([
            'r.student_id as id', 'r.student_name as name', 'r.admission_no',
        ]);
        if ($snapshot !== null) {
            return StudentData::fields($snapshot, ['id', 'name', 'admission_no']);
        }

        abort_unless(AttendanceAccess::all($actor) || $this->hasScopedPlacement($actor, $studentId, $filters, $from, $to),
            404, 'Student not found for this attendance report.');
        $record = StudentData::scoped('students', (int) $actor->school_id)
            ->where('students.id', $studentId)->first(['students.id', 'students.name', 'students.admission_no']);
        abort_if($record === null, 404, 'Student not found for this attendance report.');

        return StudentData::fields($record, ['id', 'name', 'admission_no']);
    }

    private function hasScopedPlacement(User $actor, int $studentId, array $filters, string $from, string $to): bool
    {
        // Assignment, placement, and academic year must share at least one date inside the report window.
        // Report endpoints are inclusive. Stored placement and assignment ends are exclusive.
        $assignment = AttendanceAccess::assignments($actor)
            ->whereColumn('a.year_id', 'p.year_id')->whereColumn('a.section_id', 'p.section_id')
            ->where('a.starts_on', '<=', $to)->whereColumn('a.starts_on', '<', 'y.ends_on')
            ->where(fn (Builder $query) => $query->whereNull('p.ends_on')->orWhereColumn('a.starts_on', '<', 'p.ends_on'))
            ->where(fn (Builder $query) => $query->whereNull('a.ends_on')->orWhere(fn (Builder $end) => $end
                ->where('a.ends_on', '>', $from)->whereColumn('a.ends_on', '>', 'p.starts_on')->whereColumn('a.ends_on', '>', 'y.starts_on')));

        return DB::table('enrollment_placements as p')
            ->join('academic_years as y', fn (JoinClause $join) => $join
                ->on('y.school_id', '=', 'p.school_id')->on('y.id', '=', 'p.year_id'))
            ->where('p.school_id', $actor->school_id)->where('p.student_id', $studentId)
            ->when(isset($filters['year_id']), fn (Builder $query) => $query->where('p.year_id', $filters['year_id']))
            ->when(isset($filters['section_id']), fn (Builder $query) => $query->where('p.section_id', $filters['section_id']))
            ->where('p.starts_on', '<=', $to)->whereColumn('p.starts_on', '<', 'y.ends_on')
            ->where('y.starts_on', '<=', $to)->where('y.ends_on', '>', $from)
            ->where(fn (Builder $query) => $query->whereNull('p.ends_on')->orWhere(fn (Builder $end) => $end
                ->where('p.ends_on', '>', $from)->whereColumn('p.ends_on', '>', 'y.starts_on')))
            ->whereExists($assignment)->exists();
    }

    private function groups(Builder $facts): array
    {
        // Aggregate in SQL (never load the school roster to calculate statistics). Every distinct
        // snapshot for a section remains attributable; the group uses the newest scoped label.
        $columns = ['s.year_id', 's.year_class_id', 's.section_id', 's.year_name', 's.class_name', 's.section_name'];
        $aggregate = (clone $facts)->select($columns)->selectRaw('MAX(s.attendance_date) as latest_date');
        foreach (self::STATUSES as $status) {
            $aggregate->selectRaw("SUM(CASE WHEN r.status = ? THEN 1 ELSE 0 END) as count_{$status}", [$status]);
        }
        $snapshots = $aggregate->groupBy($columns)->orderByDesc('latest_date')->orderBy('s.section_id')->get();

        $groups = [];
        foreach ($snapshots as $snapshot) {
            $key = (int) $snapshot->section_id;
            $groups[$key] ??= StudentData::fields($snapshot, [
                'year_id', 'year_class_id', 'section_id', 'year_name', 'class_name', 'section_name',
            ]) + array_fill_keys(self::STATUSES, 0);
            foreach (self::STATUSES as $status) {
                $groups[$key][$status] += (int) $snapshot->{'count_'.$status};
            }
        }

        return array_map(fn (array $group): array => $this->totals($group), array_values($groups));
    }

    private function totals(array $counts): array
    {
        $attended = $counts['present'] + $counts['late'];
        $eligible = $attended + $counts['absent'];

        return [...$counts, 'total' => $eligible + $counts['leave'], 'eligible' => $eligible,
            'attendance_rate' => $eligible === 0 ? null : round(100 * $attended / $eligible, 2)];
    }

    private function newestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('s.attendance_date')->orderByDesc('s.id')->orderBy('r.id');
    }
}
