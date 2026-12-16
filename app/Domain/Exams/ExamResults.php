<?php

namespace App\Domain\Exams;

use App\Domain\Students\StudentData;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ExamResults
{
    public function publish(object $exam): void
    {
        $school = (int) $exam->school_id;
        $id = (int) $exam->id;
        $subjects = ExamData::query('exam_subjects', $school, $id)->orderBy('scheduled_on')->orderBy('starts_at')->orderBy('id')->get();
        $marks = ExamData::query('exam_marks', $school, $id)->get()->groupBy('student_id');
        $bands = $exam->grading_snapshot === null ? [] : json_decode($exam->grading_snapshot, true, flags: JSON_THROW_ON_ERROR)['bands'];
        foreach (ExamData::query('exam_roster', $school, $id)->orderBy('student_id')->get() as $student) {
            $entry = ($marks[$student->student_id] ?? collect())->keyBy('exam_subject_id');
            $earned = $maximum = 0;
            $items = [];
            foreach ($subjects as $subject) {
                $mark = $entry[$subject->id];
                if ($mark->status !== 'exempt') {
                    $maximum += (int) $subject->max_hundredths;
                    $earned += (int) $mark->score_hundredths;
                }
                $items[] = ['exam_subject_id' => (int) $subject->id, 'name' => $subject->name, 'status' => $mark->status,
                    'score_hundredths' => $mark->score_hundredths === null ? null : (int) $mark->score_hundredths, 'max_hundredths' => (int) $subject->max_hundredths];
            }
            $points = self::rounded($earned, $maximum);
            $scaled = $earned * 10000;
            $outcome = $maximum === 0 ? 'not_assessed' : ($scaled >= $maximum * (int) $exam->pass_basis_points ? 'pass' : 'fail');
            $grade = null;
            if ($maximum > 0) {
                foreach ($bands as $band) {
                    if ($scaled >= $maximum * $band['min'] && ($scaled < $maximum * $band['max'] || $band['max'] === 10000)) {
                        $grade = $band['name'];
                        break;
                    }
                }
            }
            $official = ['student_id' => (int) $student->student_id, 'enrollment_id' => (int) $student->enrollment_id,
                'placement_id' => (int) $student->placement_id, 'revision' => ((int) $exam->published_revision) + 1,
                'earned_hundredths' => $earned, 'max_hundredths' => $maximum, 'percentage_basis_points' => $points,
                'outcome' => $outcome, 'grade' => $grade];
            $snapshot = $official + ['name' => $student->name, 'admission_no' => $student->admission_no, 'subjects' => $items,
                'published_at' => now()->utc()->toIso8601String()];
            StudentData::insert('exam_results', $school, ['exam_id' => $id, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR)] + $official);
        }
    }

    public static function rounded(int $earned, int $maximum): ?int
    {
        return $maximum === 0 ? null : intdiv($earned * 10000 + intdiv($maximum, 2), $maximum);
    }

    public function forExam(User $actor, int $id, ?int $revision = null): array
    {
        ExamAccess::require($actor, 'exams.results', true);
        $exam = StudentData::find('exams', $actor->school_id, $id);
        $version = $revision ?? $exam->published_revision;
        abort_if($version < 1 || $version > $exam->published_revision, 404, 'Published exam results not found.');
        $results = ExamData::query('exam_results', $actor->school_id, $id)->where('revision', $version)
            ->orderBy('student_id')->get()->map(fn ($row) => json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR))->all();
        $aggregate = [];
        foreach ($results as $result) {
            foreach ($result['subjects'] as $subject) {
                $key = $subject['exam_subject_id'];
                $aggregate[$key] ??= ['exam_subject_id' => $key, 'name' => $subject['name'],
                    'scored' => 0, 'absent' => 0, 'exempt' => 0, 'earned' => 0, 'maximum' => 0];
                $aggregate[$key][$subject['status']]++;
                if ($subject['status'] !== 'exempt') {
                    $aggregate[$key]['earned'] += (int) $subject['score_hundredths'];
                    $aggregate[$key]['maximum'] += $subject['max_hundredths'];
                }
            }
        }
        foreach ($aggregate as &$summary) {
            $summary['average_basis_points'] = self::rounded($summary['earned'], $summary['maximum']);
            unset($summary['earned'], $summary['maximum']);
        }

        return ['exam' => ExamData::project($exam), 'revision' => (int) $version, 'results' => $results, 'performance' => array_values($aggregate)];
    }

    public function student(User $actor, int $student): array
    {
        ExamAccess::require($actor, 'exams.results', true);
        StudentData::find('students', $actor->school_id, $student);

        return DB::table('exam_results as r')->join('exams', fn ($j) => $j->on('exams.school_id', '=', 'r.school_id')
            ->on('exams.id', '=', 'r.exam_id')->on('exams.published_revision', '=', 'r.revision'))
            ->where('r.school_id', $actor->school_id)->where('r.student_id', $student)->orderByDesc('exams.roster_on')
            ->orderByDesc('exams.id')->limit(100)->get(['exams.*', 'r.snapshot'])->map(fn ($record) => ['exam' => ExamData::project($record),
                'result' => json_decode($record->snapshot, true, flags: JSON_THROW_ON_ERROR)])->all();
    }

    public function card(User $actor, int $id, int $student, ?int $revision = null): array
    {
        ExamAccess::require($actor, 'exams.results', true);
        $exam = StudentData::find('exams', $actor->school_id, $id);
        $version = $revision ?? (int) $exam->published_revision;
        abort_if($version < 1 || $version > $exam->published_revision, 404, 'Published report card not found.');
        $record = ExamData::query('exam_results', $actor->school_id, $id)->where('student_id', $student)->where('revision', $version)->first();
        abort_if($record === null, 404, 'Published report card not found.');

        return [$exam, json_decode($record->snapshot, true, flags: JSON_THROW_ON_ERROR)];
    }
}
