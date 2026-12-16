<?php

namespace App\Domain\Exams;

use App\Domain\Students\StudentData;
use App\Models\User;
use Illuminate\Database\Query\Builder;

final class ExamData
{
    public const HEADER = ['id', 'exam_type_id', 'year_id', 'year_class_id', 'term_id', 'section_id', 'roster_on',
        'name', 'pass_basis_points', 'status', 'version', 'published_revision', 'published_at', 'type_name',
        'year_name', 'class_name', 'section_name', 'term_name'];

    public static function project(object $row): array
    {
        $view = StudentData::fields($row, self::HEADER);
        foreach (['pass_basis_points', 'published_revision'] as $key) {
            $view[$key] = (int) $view[$key];
        }

        return $view;
    }

    public static function detail(User $actor, object $exam): array
    {
        $school = (int) $actor->school_id;
        $subjects = ExamAccess::subjects($actor, $exam)->orderBy('es.scheduled_on')->orderBy('es.starts_at')->orderBy('es.id')
            ->get(['es.id', 'es.class_subject_id', 'es.name', 'es.max_hundredths', 'es.scheduled_on', 'es.starts_at', 'es.ends_at'])
            ->map(fn ($row) => StudentData::fields($row, ['id', 'class_subject_id', 'name', 'scheduled_on'])
                + ['max_hundredths' => (int) $row->max_hundredths, 'starts_at' => substr($row->starts_at, 0, 5), 'ends_at' => substr($row->ends_at, 0, 5)]);
        $book = self::query('exam_roster', $school, (int) $exam->id)->orderBy('name')->orderBy('student_id')
            ->get(['student_id', 'enrollment_id', 'placement_id', 'name', 'admission_no']);
        $marks = self::query('exam_marks', $school, (int) $exam->id)->whereIn('exam_subject_id', $subjects->pluck('id'))->orderBy('id')
            ->get()->map(fn ($row) => StudentData::fields($row, ['exam_subject_id', 'student_id', 'status'])
                + ['score_hundredths' => $row->score_hundredths === null ? null : (int) $row->score_hundredths]);

        return self::project($exam) + ['subjects' => $subjects, 'roster' => $book, 'marks' => $marks];
    }

    public static function query(string $table, int $school, int $exam): Builder
    {
        return StudentData::scoped($table, $school)->where('exam_id', $exam);
    }

    public static function decimalBasisPoints(string $decimal): int
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}
