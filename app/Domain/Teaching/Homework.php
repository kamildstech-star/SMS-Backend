<?php

namespace App\Domain\Teaching;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class Homework
{
    public const ROSTER_LIMIT = 300;

    public function __construct(private readonly AccessAdministration $writes) {}

    public function list(User $actor, array $input, bool $assignedOnly = false): array
    {
        TeachingAccess::require($actor, 'homework.view');
        $d = StudentData::validate($input, [
            'year_id' => ['integer', 'min:1'], 'section_id' => ['integer', 'min:1'],
            'status' => ['in:draft,published,closed'], 'q' => ['string', 'max:100'],
        ]);
        $year = $d['year_id'] ?? TeachingAccess::current($actor->school_id);
        if ($year === null) {
            return [];
        }
        StudentData::find('academic_years', $actor->school_id, $year);
        $scope = $this->scope($actor, $assignedOnly)->where('hw.year_id', $year)
            ->when(isset($d['section_id']), fn ($q) => $q->where('hw.section_id', $d['section_id']))
            ->when(isset($d['status']), fn ($q) => $q->where('hw.status', $d['status']));
        StudentData::search($scope, ['hw.title'], $d['q'] ?? null);

        return $this->project($scope->orderByDesc('hw.id')->limit(100)->get()->all(), $actor->school_id);
    }

    public function show(User $actor, int $id): array
    {
        TeachingAccess::require($actor, 'homework.view');

        return $this->project([$this->one($actor, $id)], $actor->school_id)[0];
    }

    public function save(User $actor, ?int $id, array $input): array
    {
        TeachingAccess::require($actor, 'homework.view', 'homework.manage');
        $rules = ['year_id' => StudentData::id(), 'section_id' => StudentData::id(), 'class_subject_id' => StudentData::id(),
            'title' => ['required', 'string', 'max:140'], 'instructions' => ['required', 'string', 'max:4000'], 'due_on' => StudentData::date()];
        $d = StudentData::validate($input, $id === null ? $rules : array_map(fn ($r) => ['sometimes', ...$r], $rules)
            + ['expected_version' => StudentData::id()]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d) {
            $old = $id === null ? null : $this->writable($current, $id, $d['expected_version'], true);
            $fields = array_diff_key($d, ['expected_version' => true]) + ($old ? StudentData::fields($old, [
                'year_id', 'section_id', 'class_subject_id', 'title', 'instructions', 'due_on',
            ]) : []);
            $section = TeachingAccess::context($school->id, $fields, true);
            $year = StudentData::find('academic_years', $school->id, $fields['year_id']);
            $today = TeachingAccess::today($school);
            $this->assigned($current, $fields['year_id'], $fields['section_id'], $fields['class_subject_id'], $today);
            StudentData::require($fields['due_on'] >= max($today, $year->starts_on) && $fields['due_on'] < $year->ends_on,
                'due_on', 'Choose today or a later date inside this academic year.');
            $fields['title'] = trim($fields['title']);
            $fields['instructions'] = trim($fields['instructions']);
            StudentData::require($fields['title'] !== '', 'title', 'Enter an assignment title.');
            StudentData::require($fields['instructions'] !== '', 'instructions', 'Enter assignment instructions.');
            $fields['year_class_id'] = (int) $section->year_class_id;
            if ($old) {
                $changesContext = (int) $old->year_id !== $fields['year_id'] || (int) $old->section_id !== $fields['section_id']
                    || (int) $old->class_subject_id !== $fields['class_subject_id'];
                abort_if($changesContext && StudentData::scoped('homework_attachments', $school->id)->where('homework_id', $id)->exists(),
                    409, 'Remove draft attachments before changing the audience.');
                StudentData::update('homework_assignments', $school->id, $id, $fields + ['version' => $old->version + 1]);
            } else {
                $id = StudentData::insert('homework_assignments', $school->id, $fields + ['created_by' => $current->id]);
            }
            Audit::record($school->id, $current->id, 'homework.draft.saved', 'homework_assignments', $id);

            return $this->show($current, $id);
        });
    }

    public function transition(User $actor, int $id, array $input, bool $publish): array
    {
        TeachingAccess::require($actor, 'homework.view', 'homework.manage');
        $d = StudentData::validate($input, ['expected_version' => StudentData::id()]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $d, $publish) {
            $row = $this->writable($current, $id, $d['expected_version'], $publish);
            $today = TeachingAccess::today($school);
            if ($publish) {
                $year = StudentData::find('academic_years', $school->id, $row->year_id);
                TeachingAccess::context($school->id, StudentData::fields($row, ['year_id', 'section_id', 'class_subject_id']), true);
                StudentData::require($today >= $year->starts_on && $today < $year->ends_on && $today <= $row->due_on,
                    'due_on', 'Publish within the active year no later than the assignment deadline.');
                $roster = TeachingAccess::roster($school->id, $row->year_id, $today)->where('p.section_id', $row->section_id)
                    ->limit(self::ROSTER_LIMIT + 1)->get(['p.student_id', 'p.enrollment_id']);
                StudentData::require($roster->isNotEmpty() && $roster->count() <= self::ROSTER_LIMIT && $roster->pluck('student_id')->unique()->count() === $roster->count(),
                    'section_id', 'Publication requires a consistent roster of 1–300 enrolled pupils.');
                $stamp = now();
                DB::table('homework_receipts')->insert($roster->map(fn ($p) => [
                    'school_id' => $school->id, 'year_id' => $row->year_id, 'homework_id' => $id,
                    'student_id' => $p->student_id, 'enrollment_id' => $p->enrollment_id, 'recorded_by' => $current->id,
                    'created_at' => $stamp, 'updated_at' => $stamp,
                ])->all());
            } else {
                abort_unless($row->status === 'published', 409, 'Only published work can be closed.');
            }
            StudentData::update('homework_assignments', $school->id, $id, [
                'status' => $publish ? 'published' : 'closed',
                'published_on' => $publish ? $today : $row->published_on,
                'version' => $row->version + 1,
            ]);
            Audit::record($school->id, $current->id, 'homework.'.($publish ? 'published' : 'closed'), 'homework_assignments', $id);

            return $this->show($current, $id);
        });
    }

    public function submissions(User $actor, int $id): array
    {
        TeachingAccess::require($actor, 'homework.view');
        $row = $this->one($actor, $id);
        abort_if($row->status === 'draft', 409, 'Publish before recording offline submissions.');

        return DB::table('homework_receipts as hr')
            ->join('students as stu', fn ($j) => $j->on('stu.school_id', '=', 'hr.school_id')->on('stu.id', '=', 'hr.student_id'))
            ->leftJoin('portal_homework_uploads as upload', fn ($j) => $j->on('upload.school_id', '=', 'hr.school_id')
                ->on('upload.homework_id', '=', 'hr.homework_id')->on('upload.student_id', '=', 'hr.student_id'))
            ->where('hr.school_id', $actor->school_id)->where('hr.homework_id', $id)->orderBy('stu.name')->orderBy('stu.id')
            ->get(['hr.student_id', 'stu.name as student_name', 'stu.admission_no', 'hr.received_on', 'hr.feedback', 'hr.score', 'upload.id as upload_id'])
            ->map(fn ($r) => StudentData::fields($r, ['student_id', 'student_name', 'admission_no', 'received_on', 'feedback']) + [
                'source' => $r->received_on === null ? null : ($r->upload_id === null ? 'offline' : 'online'),
                'status' => $r->received_on === null ? 'not_received' : ($r->score === null && $r->feedback === null ? 'received' : 'reviewed'),
                'late' => $r->received_on !== null && $r->received_on > $row->due_on,
                'score' => $r->score === null ? null : (int) $r->score,
            ])->all();
    }

    public function record(User $actor, int $id, int $student, array $input): array
    {
        TeachingAccess::require($actor, 'homework.view', 'homework.manage');
        $score = $input['score'] ?? null;
        StudentData::require($score === null || is_int($score), 'score', 'Enter a whole-number score between 0 and 100.');
        $d = StudentData::validate($input, ['expected_version' => StudentData::id(), 'received_on' => StudentData::date(),
            'feedback' => ['nullable', 'string', 'max:1500'], 'score' => ['nullable', 'integer', 'min:0', 'max:100']]);

        return $this->writes->write($actor, function (School $school, User $current) use ($id, $student, $d) {
            $row = $this->writable($current, $id, $d['expected_version']);
            abort_if($row->status === 'draft', 409, 'Publish before recording offline submissions.');
            $receipt = StudentData::scoped('homework_receipts', $school->id)->where('homework_id', $id)->where('student_id', $student)->first();
            abort_if($receipt === null, 404, 'The pupil is not on the published roster.');
            abort_if(StudentData::scoped('portal_homework_uploads', $school->id)->where('homework_id', $id)
                ->where('student_id', $student)->exists(), 409, 'Review this online submission in the portal submissions panel.');
            abort_if($row->status === 'closed' && $receipt->received_on !== $d['received_on'], 409, 'Closed work accepts feedback on existing receipts only.');
            StudentData::require($d['received_on'] >= $row->published_on && $d['received_on'] <= TeachingAccess::today($school),
                'received_on', 'Enter a receipt date between publication and today.');
            $updates = ['received_on' => $d['received_on'], 'recorded_by' => $current->id];
            if (array_key_exists('feedback', $d)) {
                $feedback = trim($d['feedback'] ?? '');
                $updates['feedback'] = $feedback === '' ? null : $feedback;
            }
            if (array_key_exists('score', $d)) {
                $updates['score'] = $d['score'];
            }
            StudentData::update('homework_receipts', $school->id, $receipt->id, $updates);
            StudentData::update('homework_assignments', $school->id, $id, ['version' => $row->version + 1]);
            Audit::record($school->id, $current->id, 'homework.offline_receipt.recorded', 'homework_assignments', $id, ['receipt_id' => (int) $receipt->id]);

            return $this->show($current, $id);
        });
    }

    public function one(User $actor, int $id): object
    {
        TeachingAccess::require($actor, 'homework.view');
        $row = $this->scope($actor)->where('hw.id', $id)->first();
        abort_if($row === null, 404, 'Homework not found.');

        return $row;
    }

    /** Called under the school lock by private file mutations. */
    public function writable(User $actor, int $id, int $version, bool $draft = false): object
    {
        TeachingAccess::require($actor, 'homework.view', 'homework.manage');
        $row = $this->one($actor, $id);
        $year = StudentData::find('academic_years', $actor->school_id, $row->year_id);
        abort_if($year->status !== 'open', 409, 'This academic year is not open for changes.');
        abort_if((int) $row->version !== $version, 409, 'Homework changed. Reload before saving.');
        abort_if($draft && $row->status !== 'draft', 409, 'Published homework details and attachments are read-only.');

        return $row;
    }

    private function assigned(User $actor, int $year, int $section, int $course, string $on): void
    {
        if ($actor->allows('homework.all')) {
            return;
        }
        $allowed = TeachingAccess::on(TeachingAccess::assignments($actor->school_id)->where('st.user_id', $actor->id)
            ->where('ta.year_id', $year)->where('ta.section_id', $section)->where('ta.class_subject_id', $course)->where('ta.role', 'subject'), $on)->exists();
        abort_unless($allowed, 403, 'This subject is not currently assigned to your account.');
    }

    private function scope(User $actor, bool $assignedOnly = false): Builder
    {
        $q = DB::table('homework_assignments as hw')
            ->join('sections as se', fn ($j) => $j->on('se.school_id', '=', 'hw.school_id')->on('se.id', '=', 'hw.section_id'))
            ->join('year_classes as yc', fn ($j) => $j->on('yc.school_id', '=', 'hw.school_id')->on('yc.id', '=', 'hw.year_class_id'))
            ->join('classes as cl', fn ($j) => $j->on('cl.school_id', '=', 'yc.school_id')->on('cl.id', '=', 'yc.class_id'))
            ->join('class_subjects as cs', fn ($j) => $j->on('cs.school_id', '=', 'hw.school_id')->on('cs.id', '=', 'hw.class_subject_id'))
            ->join('subjects as sb', fn ($j) => $j->on('sb.school_id', '=', 'cs.school_id')->on('sb.id', '=', 'cs.subject_id'))
            ->where('hw.school_id', $actor->school_id)->select(['hw.*', 'se.name as section_name', 'cl.name as class_name', 'sb.name as subject_name']);
        if ($assignedOnly || ! $actor->allows('homework.all')) {
            $q->whereExists(TeachingAccess::on(TeachingAccess::assignments($actor->school_id)->where('st.user_id', $actor->id)
                ->where('ta.role', 'subject')->whereColumn('ta.year_id', 'hw.year_id')->whereColumn('ta.section_id', 'hw.section_id')
                ->whereColumn('ta.class_subject_id', 'hw.class_subject_id'), TeachingAccess::today($actor->school))->selectRaw('1'));
        }

        return $q;
    }

    private function project(array $rows, int $school): array
    {
        $attachments = $rows === [] ? collect() : StudentData::scoped('homework_attachments', $school)->whereIn('homework_id', array_column($rows, 'id'))
            ->orderBy('id')->get(['id', 'homework_id', 'name', 'mime', 'size'])->groupBy('homework_id');
        $published = array_filter($rows, fn ($r) => $r->status !== 'draft');
        $completion = $published === [] ? collect() : DB::table('homework_receipts as hr')
            ->join('homework_assignments as hw', fn ($j) => $j->on('hw.school_id', '=', 'hr.school_id')->on('hw.id', '=', 'hr.homework_id'))
            ->where('hr.school_id', $school)->whereIn('hr.homework_id', array_column($published, 'id'))
            ->select('hr.homework_id')->groupBy('hr.homework_id')
            ->selectRaw('count(*) as roster_count')
            ->selectRaw('count(hr.received_on) as received_count')
            ->selectRaw('sum(case when hr.received_on is not null and (hr.score is not null or hr.feedback is not null) then 1 else 0 end) as reviewed_count')
            ->selectRaw('sum(case when hr.received_on > hw.due_on then 1 else 0 end) as late_count')
            ->get()->keyBy('homework_id');

        return array_map(function ($r) use ($attachments, $completion): array {
            $counts = $completion->get($r->id);
            $total = (int) ($counts->roster_count ?? 0);
            $received = (int) ($counts->received_count ?? 0);

            return StudentData::fields($r, ['id', 'year_id', 'section_id', 'class_subject_id', 'title', 'instructions',
                'due_on', 'published_on', 'section_name', 'class_name', 'subject_name', 'status', 'version']) + [
                    'attachments' => ($attachments->get($r->id) ?? collect())->map(fn ($file) => StudentData::fields($file, ['id', 'name', 'mime'])
                        + ['size' => (int) $file->size])->all(),
                    'completion' => $r->status === 'draft' ? null : [
                        'total' => $total,
                        'received' => $received,
                        'not_received' => $total - $received,
                        'reviewed' => (int) ($counts->reviewed_count ?? 0),
                        'late' => (int) ($counts->late_count ?? 0),
                    ],
                ];
        }, $rows);
    }
}
