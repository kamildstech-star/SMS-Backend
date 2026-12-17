<?php

namespace App\Domain\Portal;

use App\Domain\Students\StudentData;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PortalDashboard
{
    public function show(User $actor, int $studentId): array
    {
        $student = PortalAccess::student($actor, $studentId);
        $school = (int) $actor->school_id;
        $today = StudentData::today($actor->school);

        return [
            'student' => PortalAccess::summary($student),
            'attendance' => $this->attendance($school, $studentId, $today),
            'fees' => $this->fees($school, $studentId),
            'results' => $this->results($school, $studentId),
            'timetable' => $this->timetable($school, $studentId, $today),
        ];
    }

    public function card(User $actor, int $student, int $examId, ?int $revision): array
    {
        PortalAccess::student($actor, $student);
        $school = (int) $actor->school_id;
        $exam = StudentData::find('exams', $school, $examId);
        $version = $revision ?? (int) $exam->published_revision;
        abort_if($version < 1 || $version > (int) $exam->published_revision, 404, 'Published report card not found.');
        $result = StudentData::scoped('exam_results', $school)->where('student_id', $student)
            ->where('exam_id', $examId)->where('revision', $version)->value('snapshot');
        abort_if($result === null, 404, 'Published report card not found.');

        return [$exam, json_decode($result, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function attendance(int $school, int $student, string $today): array
    {
        $from = substr($today, 0, 7).'-01';

        return $this->attendanceRange($school, $student, $from, $today);
    }

    public function attendanceHistory(User $actor, int $student, string $month): array
    {
        PortalAccess::student($actor, $student);
        $today = StudentData::today($actor->school);
        StudentData::require($month <= substr($today, 0, 7), 'month', 'Choose the current month or an earlier month.');
        $from = CarbonImmutable::parse($month.'-01', 'UTC');

        return $this->attendanceRange((int) $actor->school_id, $student, $from->toDateString(),
            min($today, $from->endOfMonth()->toDateString()));
    }

    private function attendanceRange(int $school, int $student, string $from, string $to): array
    {
        $rows = DB::table('student_attendance_records as ar')
            ->join('attendance_sessions as ay', function ($j): void {
                $j->on('ay.id', '=', 'ar.session_id');
                foreach (['school_id', 'year_id', 'year_class_id', 'section_id', 'attendance_date', 'context_code'] as $field) {
                    $j->on('ay.'.$field, '=', 'ar.'.$field);
                }
            })
            ->where('ar.school_id', $school)->where('ar.student_id', $student)->where('ar.context_code', 'daily')
            ->whereBetween('ar.attendance_date', [$from, $to])->whereIn('ay.status', ['submitted', 'locked'])
            ->whereIn('ar.status', ['present', 'absent', 'late', 'leave'])
            ->orderByDesc('ar.attendance_date')->get(['ar.attendance_date as date', 'ar.status']);
        $counts = $rows->countBy('status');

        return ['from' => $from, 'to' => $to, 'recorded' => $rows->count(),
            'present' => (int) ($counts['present'] ?? 0), 'absent' => (int) ($counts['absent'] ?? 0),
            'late' => (int) ($counts['late'] ?? 0), 'leave' => (int) ($counts['leave'] ?? 0), 'days' => $rows->all()];
    }

    private function fees(int $school, int $student): array
    {
        $owned = StudentData::scoped('fee_invoices', $school)->where('student_id', $student);
        $invoices = (clone $owned)->orderByDesc('month')->orderByDesc('id')->limit(24)
            ->get(['id', 'invoice_no', 'month', 'due_on', 'issued_paisa', 'balance_paisa']);
        $receipts = DB::table('fee_receipts as r')
            ->join('fee_payments as p', fn ($j) => $j->on('p.school_id', '=', 'r.school_id')->on('p.id', '=', 'r.payment_id'))
            ->where('p.school_id', $school)->where('p.student_id', $student)
            ->orderByDesc('p.business_date')->orderByDesc('p.id')->limit(24)
            ->get(['p.id', 'r.receipt_no', 'p.business_date', 'p.amount_paisa']);

        return ['currency' => 'PKR', 'outstanding_paisa' => (int) $owned->sum('balance_paisa'), 'invoices' => $invoices
            ->map(fn ($r) => ['id' => (int) $r->id, 'invoice_no' => $r->invoice_no, 'month' => $r->month,
                'due_on' => $r->due_on, 'issued_paisa' => (int) $r->issued_paisa, 'balance_paisa' => (int) $r->balance_paisa])->all(),
            'receipts' => $receipts->map(fn ($r) => ['id' => (int) $r->id, 'receipt_no' => $r->receipt_no,
                'business_date' => $r->business_date, 'amount_paisa' => (int) $r->amount_paisa])->all()];
    }

    private function results(int $school, int $student): array
    {
        return DB::table('exam_results as result')
            ->join('exams as exam', fn ($join) => $join->on('exam.school_id', '=', 'result.school_id')
                ->on('exam.id', '=', 'result.exam_id')->on('exam.published_revision', '=', 'result.revision'))
            ->where('result.school_id', $school)->where('result.student_id', $student)->where('exam.published_revision', '>', 0)
            ->orderByDesc('exam.roster_on')->orderByDesc('exam.id')->limit(24)
            ->get(['exam.name', 'result.exam_id', 'result.percentage_basis_points', 'result.earned_hundredths',
                'result.max_hundredths', 'result.outcome', 'result.grade', 'result.revision'])
            ->map(fn ($r) => ['exam_id' => (int) $r->exam_id, 'name' => $r->name,
                'percent_basis_points' => $r->percentage_basis_points === null ? null : (int) $r->percentage_basis_points,
                'earned_hundredths' => (int) $r->earned_hundredths, 'max_hundredths' => (int) $r->max_hundredths,
                'outcome' => $r->outcome, 'grade' => $r->grade, 'revision' => (int) $r->revision])->all();
    }

    private function timetable(int $school, int $student, string $today): array
    {
        $monday = CarbonImmutable::parse($today)->startOfWeek(CarbonImmutable::MONDAY);
        $start = $monday->toDateString();
        $until = $monday->addWeek()->toDateString();
        $contexts = DB::table('enrollment_placements as p')
            ->join('enrollments as e', fn ($j) => $j->on('e.school_id', '=', 'p.school_id')
                ->on('e.id', '=', 'p.enrollment_id')->on('e.student_id', '=', 'p.student_id')->on('e.year_id', '=', 'p.year_id'))
            ->join('academic_years as y', fn ($j) => $j->on('y.school_id', '=', 'p.school_id')->on('y.id', '=', 'p.year_id'))
            ->where('p.school_id', $school)->where('p.student_id', $student)->whereIn('y.status', ['open', 'closed'])
            ->where('p.starts_on', '<', $until)->where('e.starts_on', '<', $until)->where('y.starts_on', '<', $until)
            ->where('y.ends_on', '>', $start)->where(fn ($q) => $q->whereNull('p.ends_on')->orWhere('p.ends_on', '>', $start))
            ->where(fn ($q) => $q->whereNull('e.ends_on')->orWhere('e.ends_on', '>', $start))
            ->get(['p.section_id', 'p.year_id', 'p.starts_on', 'p.ends_on', 'e.starts_on as enrollment_start', 'e.ends_on as enrollment_end',
                'y.starts_on as year_start', 'y.ends_on as year_end']);
        if ($contexts->isEmpty()) {
            return [];
        }

        $sections = $contexts->pluck('section_id')->unique()->all();
        $slots = DB::table('teaching_slots as sl')
            ->join('class_subjects as cs', fn ($j) => $j->on('cs.school_id', '=', 'sl.school_id')->on('cs.id', '=', 'sl.class_subject_id'))
            ->join('subjects as subj', fn ($j) => $j->on('subj.school_id', '=', 'cs.school_id')->on('subj.id', '=', 'cs.subject_id'))
            ->join('teaching_rooms as rm', fn ($j) => $j->on('rm.school_id', '=', 'sl.school_id')->on('rm.id', '=', 'sl.room_id'))
            ->join('teaching_periods as pr', fn ($j) => $j->on('pr.school_id', '=', 'sl.school_id')->on('pr.id', '=', 'sl.period_id'))
            ->join('staff as st', fn ($j) => $j->on('st.school_id', '=', 'sl.school_id')->on('st.id', '=', 'sl.teacher_id'))
            ->where('sl.school_id', $school)->whereIn('sl.section_id', $sections)
            ->where(fn ($q) => $q->whereNull('sl.effective_from')->orWhere('sl.effective_from', '<', $until))
            ->where(fn ($q) => $q->whereNull('sl.effective_until')->orWhere('sl.effective_until', '>', $start))
            ->orderBy('sl.weekday')->orderBy('pr.starts_at')->orderBy('sl.id')->limit(1001)
            ->get(['sl.id', 'sl.section_id', 'sl.year_id', 'sl.weekday', 'sl.effective_from', 'sl.effective_until',
                'subj.name as subject', 'rm.name as room', 'pr.starts_at', 'pr.ends_at', 'st.name as teacher']);
        abort_if($slots->count() > 1000, 409, 'The timetable requires school office review.');
        $substitutions = DB::table('teaching_substitutions as su')
            ->join('staff as st', fn ($j) => $j->on('st.school_id', '=', 'su.school_id')->on('st.id', '=', 'su.teacher_id'))
            ->where('su.school_id', $school)->whereIn('su.slot_id', $slots->pluck('id'))
            ->where('su.on', '>=', $start)->where('su.on', '<', $until)->get(['su.slot_id', 'su.on', 'st.name'])
            ->keyBy(fn ($r) => $r->slot_id.':'.$r->on);
        $holidays = StudentData::scoped('school_holidays', $school)->whereIn('year_id', $contexts->pluck('year_id')->unique())
            ->where('kind', 'holiday')->where('is_active', true)->where('starts_on', '<', $until)->where('ends_on', '>', $start)
            ->get(['year_id', 'starts_on', 'ends_on']);

        return $slots->map(function ($r) use ($monday, $contexts, $substitutions, $holidays) {
            $date = $monday->addDays((int) $r->weekday - 1)->toDateString();
            $context = $contexts->contains(fn ($c) => (int) $c->year_id === (int) $r->year_id && (int) $c->section_id === (int) $r->section_id
                && $date >= max($c->starts_on, $c->enrollment_start, $c->year_start, $r->effective_from ?? $c->year_start)
                && $date < min($c->ends_on ?? $c->year_end, $c->enrollment_end ?? $c->year_end, $c->year_end, $r->effective_until ?? $c->year_end));
            if (! $context || $holidays->contains(fn ($h) => (int) $h->year_id === (int) $r->year_id && $h->starts_on <= $date && $h->ends_on > $date)) {
                return null;
            }
            $cover = $substitutions->get($r->id.':'.$date);

            return ['date' => $date, 'subject' => $r->subject, 'starts_at' => substr($r->starts_at, 0, 5),
                'ends_at' => substr($r->ends_at, 0, 5), 'teacher' => $cover?->name ?? $r->teacher, 'room' => $r->room];
        })->filter()->values()->all();
    }
}
