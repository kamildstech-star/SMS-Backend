<?php

namespace App\Domain\Attendance;

use App\Domain\Students\StudentData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AttendanceRoster
{
    public const LIMIT = 250;

    /** Do not consult the student's current status or the present day's section. */
    public function eligible(int $school, object $scope, string $date): Collection
    {
        return DB::table('enrollment_placements as placement')
            ->join('enrollments as enrollment', fn ($j) => $j
                ->on('enrollment.school_id', '=', 'placement.school_id')
                ->on('enrollment.id', '=', 'placement.enrollment_id')
                ->on('enrollment.year_id', '=', 'placement.year_id')
                ->on('enrollment.student_id', '=', 'placement.student_id'))
            ->join('students as student', fn ($j) => $j
                ->on('student.school_id', '=', 'placement.school_id')->on('student.id', '=', 'placement.student_id'))
            ->where('placement.school_id', $school)->where('placement.year_id', $scope->year_id)
            ->where('placement.year_class_id', $scope->year_class_id)->where('placement.section_id', $scope->id)
            ->where('placement.starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('placement.ends_on')->orWhere('placement.ends_on', '>', $date))
            ->where('enrollment.starts_on', '<=', $date)
            ->where(fn (Builder $q) => $q->whereNull('enrollment.ends_on')->orWhere('enrollment.ends_on', '>', $date))
            ->orderBy('student.name')->orderBy('student.id')->orderBy('placement.id')->limit(self::LIMIT + 1)
            ->get(['placement.id as placement_id', 'placement.enrollment_id', 'placement.student_id',
                'student.name as student_name', 'student.admission_no']);
    }

    public function holiday(int $school, int $year, string $date): ?array
    {
        $holiday = DB::table('school_holidays')->where('school_id', $school)->where('year_id', $year)
            ->where('kind', 'holiday')->where('is_active', true)->where('starts_on', '<=', $date)->where('ends_on', '>', $date)
            ->orderBy('id')->first(['id', 'name']);

        return $holiday === null ? null : StudentData::fields($holiday, ['id', 'name']);
    }

    public function approvedLeave(int $school, string $date, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }

        return DB::table('student_leave_requests')->where('school_id', $school)
            ->whereIn('enrollment_id', $rows->pluck('enrollment_id')->unique()->all())
            ->where('status', 'approved')->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)
            ->distinct()->pluck('enrollment_id')->flip();
    }

    public function stored(object $session): Collection
    {
        return DB::table('student_attendance_records')->where('school_id', $session->school_id)
            ->where('session_id', $session->id)->orderBy('student_name')->orderBy('student_id')->get();
    }

    public function matches(Collection $eligible, Collection $stored): bool
    {
        return $eligible->count() === $stored->count()
            && $eligible->pluck('placement_id')->sort()->values()->all() === $stored->pluck('placement_id')->sort()->values()->all();
    }

    public function assertLimit(Collection $eligible): void
    {
        StudentData::require($eligible->count() <= self::LIMIT, 'section_id',
            'This roster exceeds 250 students. No attendance rows have been truncated.');
        abort_if($eligible->pluck('student_id')->unique()->count() !== $eligible->count(), 409,
            'Overlapping placements were found. Resolve the student enrollment history first.');
    }

    public function blockedStudents(object $session, Collection $new): Collection
    {
        if ($new->isEmpty()) {
            return collect();
        }

        return DB::table('student_attendance_records')->where('school_id', $session->school_id)
            ->where('attendance_date', $session->attendance_date)->where('context_code', $session->context_code)
            ->where('session_id', '!=', $session->id)->whereIn('student_id', $new->pluck('student_id')->all())
            ->distinct()->pluck('student_id');
    }

    /** Draft rows can be replaced only by an explicit refresh under the school write lock. */
    public function reconcile(object $session, Collection $eligible, Collection $stored, bool $allowStale = false): bool
    {
        $this->assertLimit($eligible);
        $new = $eligible->whereNotIn('placement_id', $stored->pluck('placement_id'));
        $blocked = $this->blockedStudents($session, $new);
        abort_if(! $allowStale && $blocked->isNotEmpty(), 409,
            'A student already has a register row for this date. Refresh the previous section’s draft first; submitted attendance must be corrected through the approved workflow.');
        // Release our own departed rows even when another stale draft currently blocks
        // an addition. Reciprocal transfers can then be reconciled without touching any
        // other section's data, while unfilled rosters are still blocked from submission.
        $new = $new->whereNotIn('student_id', $blocked);

        $removed = $stored->whereNotIn('placement_id', $eligible->pluck('placement_id'))->pluck('id');
        if ($removed->isNotEmpty()) {
            DB::table('student_attendance_records')->where('school_id', $session->school_id)
                ->where('session_id', $session->id)->whereIn('id', $removed->all())->delete();
        }

        $at = now();
        // Keep each insert below SQLite's traditional parameter limit.
        foreach ($new->chunk(50) as $chunk) {
            DB::table('student_attendance_records')->insert($chunk->map(fn (object $row) => [
                'school_id' => $session->school_id, 'session_id' => $session->id,
                'year_id' => $session->year_id, 'year_class_id' => $session->year_class_id, 'section_id' => $session->section_id,
                'attendance_date' => $session->attendance_date, 'context_code' => $session->context_code,
                'enrollment_id' => $row->enrollment_id, 'student_id' => $row->student_id, 'placement_id' => $row->placement_id,
                'student_name' => $row->student_name, 'admission_no' => $row->admission_no, 'created_at' => $at, 'updated_at' => $at,
            ])->values()->all());
        }

        return $removed->isNotEmpty() || $new->isNotEmpty();
    }

    public function project(Collection $rows, Collection $approved, bool $official): array
    {
        return $rows->map(fn (object $row) => [
            'id' => isset($row->id) ? (int) $row->id : null,
            'student_id' => (int) $row->student_id, 'enrollment_id' => (int) $row->enrollment_id,
            'placement_id' => (int) $row->placement_id, 'student_name' => $row->student_name,
            'admission_no' => $row->admission_no, 'status' => $row->status ?? null,
            'original_status' => $row->original_status ?? null, 'note' => $row->note ?? null,
            'version' => isset($row->version) ? (int) $row->version : null,
            'approved_leave' => $official ? (bool) $row->approved_leave_at_submit : $approved->has($row->enrollment_id),
        ])->values()->all();
    }
}
