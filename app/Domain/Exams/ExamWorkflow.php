<?php

namespace App\Domain\Exams;

use App\Domain\Access\AccessAdministration;
use App\Domain\Attendance\AttendanceRoster;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class ExamWorkflow
{
    private const VERSION = ['required', 'integer', 'between:1,4294967294'];

    private const LIMIT_SUBJECTS = 40;

    public function __construct(private AccessAdministration $writes, private ExamResults $results, private AttendanceRoster $calendar) {}

    public function configure(User $actor, int $id, ?int $subject, array $input, bool $remove = false): array
    {
        ExamAccess::require($actor, 'exams.manage', true);
        $rules = ['expected_version' => self::VERSION];
        if (! $remove) {
            $rules += ['class_subject_id' => StudentData::id(), 'max_hundredths' => ['required', 'integer', 'between:1,1000000'],
                'scheduled_on' => StudentData::date(), 'starts_at' => ['required', 'date_format:H:i'],
                'ends_at' => ['required', 'date_format:H:i', 'after:starts_at']];
        }
        $d = StudentData::validate($input, $rules);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $subject, $remove, $d) {
            ExamAccess::require($current, 'exams.manage', true);
            $exam = $this->writable($current, $id, $d['expected_version']);
            abort_unless($exam->status === 'draft' && (int) $exam->published_revision === 0
                && ! ExamData::query('exam_marks', $school->id, $id)->exists(), 409, 'Subject configuration is frozen after marking begins.');
            $target = $subject === null ? null : ExamData::query('exam_subjects', $school->id, $id)->where('id', $subject)->first();
            abort_if($subject !== null && $target === null, 404, 'Exam subject not found.');
            if ($remove) {
                ExamData::query('exam_subjects', $school->id, $id)->where('id', $subject)->delete();

                return $this->advance($current, $exam, 'subject.removed', [], ['exam_subject_id' => $subject]);
            }
            $term = StudentData::find('academic_terms', $school->id, $exam->term_id);
            StudentData::require($d['scheduled_on'] >= $exam->roster_on && $d['scheduled_on'] >= $term->starts_on && $d['scheduled_on'] < $term->ends_on,
                'scheduled_on', 'Schedule assessments within the active term and on or after the roster date.');
            StudentData::require($this->calendar->holiday($school->id, $exam->year_id, $d['scheduled_on']) === null,
                'scheduled_on', 'The selected date is a school holiday.');
            $course = ExamCatalog::courseQuery($school->id)->where('class_subjects.year_class_id', $exam->year_class_id)
                ->where('class_subjects.id', $d['class_subject_id'])->first(['s.name', 'class_subjects.id']);
            StudentData::require($course !== null, 'class_subject_id', 'Choose a subject assigned to this class.');
            $subjects = ExamData::query('exam_subjects', $school->id, $id);
            StudentData::require($target !== null || (clone $subjects)->count() < self::LIMIT_SUBJECTS,
                'class_subject_id', 'An exam can include at most 40 subjects.');
            StudentData::require(! (clone $subjects)->where('class_subject_id', $d['class_subject_id'])
                ->when($target, fn ($q) => $q->where('id', '!=', $target->id))->exists(), 'class_subject_id', 'This subject is already scheduled for this exam.');
            $overlap = DB::table('exam_subjects as es')->join('exams as e', fn ($j) => $j->on('e.school_id', '=', 'es.school_id')->on('e.id', '=', 'es.exam_id'))
                ->where('e.school_id', $school->id)->where('e.year_id', $exam->year_id)->where('e.section_id', $exam->section_id)
                ->where('es.scheduled_on', $d['scheduled_on'])->where('es.starts_at', '<', $d['ends_at'].':00')
                ->where('es.ends_at', '>', $d['starts_at'].':00')->when($target, fn ($q) => $q->where('es.id', '!=', $target->id))->exists();
            StudentData::require(! $overlap, 'starts_at', 'This section already has an overlapping assessment.');
            $values = Arr::except($d, ['expected_version']) + ['name' => $course->name];
            $values['starts_at'] .= ':00';
            $values['ends_at'] .= ':00';
            if ($target === null) {
                $subject = StudentData::insert('exam_subjects', $school->id, $values + ['exam_id' => $id, 'year_id' => $exam->year_id, 'year_class_id' => $exam->year_class_id]);
            } else {
                StudentData::update('exam_subjects', $school->id, $target->id, $values);
            }

            return $this->advance($current, $exam, 'subject.saved', [], ['exam_subject_id' => $subject]);
        });
    }

    public function mark(User $actor, int $id, array $input): array
    {
        ExamAccess::require($actor, 'exams.mark');
        $d = StudentData::validate($input, ['expected_version' => self::VERSION, 'exam_subject_id' => StudentData::id(),
            'records' => ['required', 'array', 'list', 'min:1', 'max:250']]);
        $records = validator(['records' => $d['records']], ['records.*' => ['required', 'array:student_id,status,score_hundredths'],
            'records.*.student_id' => ['required', 'integer', 'min:1', 'distinct'],
            'records.*.status' => ['required', 'in:scored,absent,exempt'],
            'records.*.score_hundredths' => ['nullable', 'integer', 'between:0,1000000']])->validate()['records'];

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d, $records) {
            ExamAccess::require($current, 'exams.mark');
            $exam = $this->writable($current, $id, $d['expected_version']);
            abort_unless($exam->status === 'draft', 409, 'Only draft marks may be edited.');
            $subject = ExamAccess::subjects($current, $exam)->where('es.id', $d['exam_subject_id'])->first();
            abort_if($subject === null, 403, 'You are not allowed to mark this subject in this section.');
            StudentData::require($this->assessmentEnded($subject, $school), 'exam_subject_id', 'Marks cannot be recorded before the assessment ends.');
            $roster = ExamData::query('exam_roster', $school->id, $id)->pluck('student_id')->map(fn ($value) => (int) $value)->all();
            foreach ($records as $i => $record) {
                StudentData::require(in_array((int) $record['student_id'], $roster, true), "records.$i.student_id", 'This student is not in the frozen exam roster.');
                $score = $record['score_hundredths'] ?? null;
                StudentData::require($record['status'] === 'scored' ? (is_int($score) && $score <= $subject->max_hundredths) : $score === null,
                    "records.$i.score_hundredths", 'Enter an integer score within the subject maximum, or no score for absence or exemption.');
                DB::table('exam_marks')->upsert([['school_id' => $school->id, 'exam_id' => $id,
                    'exam_subject_id' => $subject->id, 'student_id' => (int) $record['student_id'], 'status' => $record['status'],
                    'score_hundredths' => $score, 'recorded_by' => $current->id, 'created_at' => now(), 'updated_at' => now()]],
                    ['school_id', 'exam_subject_id', 'student_id'], ['status', 'score_hundredths', 'recorded_by', 'updated_at']);
            }

            return $this->advance($current, $exam, 'marks.saved', [], ['exam_subject_id' => $subject->id, 'count' => count($records)]);
        });
    }

    public function action(User $actor, int $id, string $action, array $input): array
    {
        $grant = match ($action) {
            'submit' => 'exams.submit',
            'approve' => 'exams.approve',
            'publish' => 'exams.publish',
            'revise', 'reopen', 'refresh-roster' => 'exams.manage',
        };
        ExamAccess::require($actor, $grant, true);
        $reasonRequired = in_array($action, ['revise', 'reopen', 'refresh-roster'], true);
        $d = StudentData::validate($input, ['expected_version' => self::VERSION]
            + ($reasonRequired ? ['reason' => ['required', 'string', 'min:3', 'max:500']] : []));

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $action, $d, $grant) {
            ExamAccess::require($current, $grant, true);
            $exam = $this->writable($current, $id, $d['expected_version']);
            if ($action === 'refresh-roster') {
                return $this->refreshRoster($current, $exam, $d['reason']);
            }
            if (in_array($action, ['submit', 'publish'], true) && (int) $exam->published_revision === 0) {
                $this->assertRoster($exam);
            }
            $updates = match ($action) {
                'submit' => $this->submit($exam, $current),
                'approve' => $this->approve($exam, $current),
                'publish' => $this->publish($exam),
                'revise', 'reopen' => $this->reopen($exam, $action, $d['reason']),
            };

            return $this->advance($current, $exam, $action, $updates, isset($d['reason']) ? ['reason' => $d['reason']] : []);
        });
    }

    private function writable(User $actor, int $id, int $version): object
    {
        $exam = ExamAccess::scope($actor)->where('exams.id', $id)->first();
        abort_if($exam === null, 404, 'Exam not found or unavailable.');
        abort_unless((int) $exam->version === $version, 409, 'The exam has changed. Reload before saving.');
        $year = StudentData::find('academic_years', $actor->school_id, $exam->year_id);
        abort_unless($year->status === 'open', 409, 'The academic year is not open for changes.');

        return $exam;
    }

    private function submit(object $exam, User $actor): array
    {
        abort_unless($exam->status === 'draft', 409, 'Only a draft exam may be submitted.');
        $school = $actor->school_id;
        $subjects = ExamData::query('exam_subjects', $school, $exam->id)->count();
        $latest = ExamData::query('exam_subjects', $school, $exam->id)->orderByDesc('scheduled_on')->orderByDesc('ends_at')->first();
        StudentData::require($latest !== null && $this->assessmentEnded($latest, $actor->school), 'exam', 'Wait until all scheduled assessments have finished.');
        $roster = ExamData::query('exam_roster', $school, $exam->id)->count();
        $marks = ExamData::query('exam_marks', $school, $exam->id)->count();
        StudentData::require($subjects > 0 && $roster > 0 && $marks === $subjects * $roster, 'exam', 'Complete an explicit status or score for every subject and student before submitting.');

        return ['status' => 'submitted', 'submitted_by' => $actor->id, 'approved_by' => null];
    }

    private function eligible(object $exam): Collection
    {
        $scope = (object) ['id' => $exam->section_id, 'year_id' => $exam->year_id, 'year_class_id' => $exam->year_class_id];
        $eligible = $this->calendar->eligible($exam->school_id, $scope, $exam->roster_on);
        $this->calendar->assertLimit($eligible);

        return $eligible->keyBy('student_id');
    }

    private function samePlacement(object $a, ?object $b): bool
    {
        return $b !== null && (int) $a->enrollment_id === (int) $b->enrollment_id
            && (int) $a->placement_id === (int) $b->placement_id;
    }

    private function assertRoster(object $exam): void
    {
        $current = $this->eligible($exam);
        $frozen = ExamData::query('exam_roster', $exam->school_id, $exam->id)->get();
        abort_unless($frozen->count() === $current->count() && $frozen->every(fn ($row) => $this->samePlacement($row, $current->get($row->student_id))),
            409, 'The dated roster has changed. Reopen the unpublished exam as a draft, then refresh its roster before submitting.');
    }

    private function refreshRoster(User $actor, object $exam, string $reason): array
    {
        abort_unless($exam->status === 'draft' && (int) $exam->published_revision === 0, 409, 'Only unpublished draft rosters can be refreshed.');
        $current = $this->eligible($exam);
        StudentData::require($current->isNotEmpty(), 'exam', 'There are no eligible students for the frozen date and section.');
        $scope = ExamData::query('exam_roster', $exam->school_id, $exam->id);
        $frozen = (clone $scope)->get()->keyBy('student_id');
        $remove = $frozen->reject(fn ($row) => $this->samePlacement($row, $current->get($row->student_id)))->keys()->all();
        $add = $current->reject(fn ($row) => $this->samePlacement($row, $frozen->get($row->student_id)));
        $cleared = 0;
        if ($remove !== []) {
            $cleared = ExamData::query('exam_marks', $exam->school_id, $exam->id)->whereIn('student_id', $remove)->delete();
            $scope->whereIn('student_id', $remove)->delete();
        }
        foreach ($add as $row) {
            StudentData::insert('exam_roster', $exam->school_id, ['exam_id' => $exam->id,
                'year_id' => $exam->year_id, 'year_class_id' => $exam->year_class_id, 'section_id' => $exam->section_id,
                'student_id' => $row->student_id, 'enrollment_id' => $row->enrollment_id, 'placement_id' => $row->placement_id,
                'name' => $row->student_name, 'admission_no' => $row->admission_no]);
        }

        return $this->advance($actor, $exam, 'roster.refreshed', [], ['reason' => $reason, 'removed' => count($remove), 'added' => $add->count(), 'draft_marks_cleared' => $cleared]);
    }

    private function assessmentEnded(object $subject, School $school): bool
    {
        $now = now($school->settings?->timezone ?? 'Asia/Karachi')->format('Y-m-d H:i:s');

        return $now >= $subject->scheduled_on.' '.$subject->ends_at;
    }

    private function approve(object $exam, User $actor): array
    {
        abort_unless($exam->status === 'submitted', 409, 'Only a submitted exam may be approved.');
        abort_if((int) $exam->submitted_by === $actor->id, 403, 'A different staff member must approve this exam.');

        return ['status' => 'approved', 'approved_by' => $actor->id];
    }

    private function publish(object $exam): array
    {
        abort_unless($exam->status === 'approved', 409, 'Only an approved exam may be published.');
        $this->results->publish($exam);

        return ['status' => 'published', 'published_revision' => ((int) $exam->published_revision) + 1, 'published_at' => now()];
    }

    private function reopen(object $exam, string $action, string $reason): array
    {
        abort_unless($action === 'revise' ? $exam->status === 'published' : in_array($exam->status, ['submitted', 'approved'], true),
            409, 'This exam is not in a state that can be reopened.');
        StudentData::require(mb_strlen(trim($reason)) >= 3, 'reason', 'Provide a reason.');

        return ['status' => 'draft', 'submitted_by' => null, 'approved_by' => null];
    }

    private function advance(User $actor, object $exam, string $action, array $fields, array $details): array
    {
        $version = ((int) $exam->version) + 1;
        StudentData::update('exams', $actor->school_id, $exam->id, $fields + ['version' => $version]);
        Audit::record($actor->school_id, $actor->id, 'exams.'.$action, 'exam', $exam->id, $details + ['version' => $version]);

        return ExamData::detail($actor, StudentData::find('exams', $actor->school_id, $exam->id));
    }
}
