<?php

namespace App\Domain\Portal;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Domain\Teaching\Homework;
use App\Domain\Teaching\HomeworkFiles;
use App\Domain\Teaching\TeachingAccess;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PortalHomework
{
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(
        private readonly AccessAdministration $writes,
        private readonly Homework $office,
        private readonly HomeworkFiles $files,
    ) {}

    public function assignments(User $actor, int $student): array
    {
        PortalAccess::student($actor, $student);
        $kind = PortalAccess::kind($actor);
        $rows = $this->visible($actor->school_id, $student)->orderByDesc('hw.id')->limit(100)->get()->all();

        return $this->project($actor, $student, $kind, $rows);
    }

    public function submit(User $actor, int $student, int $id, UploadedFile $file): array
    {
        PortalAccess::student($actor, $student, true);
        $this->one($actor, $student, $id);
        $mime = $this->files->mime($file);
        $original = Str::ascii(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $safe = trim((string) preg_replace('/[^A-Za-z0-9 _.-]+/', '-', $original), ' .-_');
        $name = (substr($safe, 0, 106) ?: 'homework').'.'.self::EXTENSIONS[$mime];
        $size = (int) $file->getSize();
        $digest = hash_file('sha256', $file->getPathname());
        abort_unless(is_string($digest), 422, 'The uploaded file could not be read.');
        $key = 'phase-eight-submissions/'.Str::uuid();
        $persistedFile = false;
        try {
            return $this->writes->write($actor, function (School $school, User $current) use ($student, $id, $file, $mime, $name, $size, $digest, $key, &$persistedFile) {
                PortalAccess::student($current, $student, true);
                $row = $this->one($current, $student, $id);
                // Exact replays do not create additional files, marks, counts or audit entries.
                if ($row->upload_id !== null) {
                    abort_unless(hash_equals($row->digest, $digest), 409, 'Work is already submitted. Contact the school to correct it.');

                    return $this->project($current, $student, 'student', [$row])[0];
                }
                $today = StudentData::today($school);
                abort_unless($this->writableDay($row, $today) && $row->received_on === null
                    && $this->currentlyPlaced($school->id, $student, $today, [$row])->has($row->enrollment_id.':'.$row->section_id),
                    409, 'Online submission is unavailable for this assignment or work was already received.');
                try {
                    $persistedFile = Storage::disk('local')->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) === $key;
                } catch (Throwable) {
                    abort(503, 'Private file storage is unavailable.');
                }
                abort_unless($persistedFile, 503, 'Private file storage is unavailable.');
                StudentData::insert('portal_homework_uploads', $school->id, [
                    'homework_id' => $id, 'student_id' => $student, 'submitted_by' => $current->id,
                    'name' => $name, 'mime' => $mime, 'size' => $size, 'digest' => $digest, 'key' => $key,
                ]);
                StudentData::update('homework_receipts', $school->id, $row->receipt_id, [
                    'received_on' => $today, 'recorded_by' => $current->id,
                ]);
                StudentData::update('homework_assignments', $school->id, $id, ['version' => $row->version + 1]);
                Audit::record($school->id, $current->id, 'portal.homework.submitted', 'homework_assignments', $id, ['student_id' => $student]);

                return $this->project($current, $student, 'student', [$this->one($current, $student, $id)])[0];
            });
        } catch (Throwable $e) {
            if ($persistedFile) {
                try {
                    Storage::disk('local')->delete($key);
                } catch (Throwable) {
                    // Unreferenced bytes remain on private storage, never exposed as a URL.
                }
            }
            throw $e;
        }
    }

    public function attachment(User $actor, int $student, int $assignment, int $attachment): StreamedResponse
    {
        PortalAccess::student($actor, $student);
        $this->one($actor, $student, $assignment);
        $file = StudentData::scoped('homework_attachments', $actor->school_id)->where('homework_id', $assignment)->where('id', $attachment)->first();
        abort_if($file === null, 404, 'Attachment unavailable.');

        return $this->stream($actor, $assignment, $file, 'phase-seven-homework', 'portal.homework.attachment_downloaded');
    }

    public function learnerFile(User $actor, int $student, int $assignment): StreamedResponse
    {
        PortalAccess::student($actor, $student);
        $this->one($actor, $student, $assignment);

        return $this->stream($actor, $assignment, $this->upload($actor->school_id, $assignment, $student),
            'phase-eight-submissions', 'portal.homework.submission_downloaded');
    }

    public function teacherFile(User $actor, int $assignment, int $student): StreamedResponse
    {
        $this->office->one($actor, $assignment);

        return $this->stream($actor, $assignment, $this->upload($actor->school_id, $assignment, $student),
            'phase-eight-submissions', 'portal.homework.staff_downloaded');
    }

    public function teacherRows(User $actor, int $assignment): array
    {
        $row = $this->office->one($actor, $assignment);

        return $this->staffRows($actor, $row);
    }

    public function review(User $actor, int $assignment, int $student, array $input): array
    {
        TeachingAccess::require($actor, 'homework.view', 'homework.manage');
        $score = $input['score'] ?? null;
        StudentData::require($score === null || is_int($score), 'score', 'Enter a whole-number score between 0 and 100.');
        $d = StudentData::validate($input, ['expected_version' => StudentData::id(),
            'score' => ['nullable', 'integer', 'min:0', 'max:100'], 'feedback' => ['nullable', 'string', 'max:1500']]);
        StudentData::require(array_key_exists('score', $d) || array_key_exists('feedback', $d), 'score', 'Provide a score or feedback.');

        return $this->writes->write($actor, function (School $school, User $current) use ($assignment, $student, $d) {
            $row = $this->office->writable($current, $assignment, $d['expected_version']);
            abort_unless(in_array($row->status, ['published', 'closed'], true), 409, 'Only published assignments can be reviewed.');
            $this->upload($school->id, $assignment, $student);
            $receipt = StudentData::scoped('homework_receipts', $school->id)->where('homework_id', $assignment)
                ->where('student_id', $student)->whereNotNull('received_on')->first();
            abort_if($receipt === null, 409, 'The frozen receipt could not be confirmed.');
            $changes = ['recorded_by' => $current->id];
            if (array_key_exists('score', $d)) {
                $changes['score'] = $d['score'];
            }
            if (array_key_exists('feedback', $d)) {
                $feedback = trim($d['feedback'] ?? '');
                $changes['feedback'] = $feedback === '' ? null : $feedback;
            }
            StudentData::update('homework_receipts', $school->id, $receipt->id, $changes);
            StudentData::update('homework_assignments', $school->id, $assignment, ['version' => $row->version + 1]);
            Audit::record($school->id, $current->id, 'portal.homework.reviewed', 'homework_assignments', $assignment, ['student_id' => $student]);

            return $this->staffRows($current, $this->office->one($current, $assignment), $student)[0];
        });
    }

    private function visible(int $school, int $student): Builder
    {
        return DB::table('homework_assignments as hw')
            ->join('homework_receipts as hr', fn ($j) => $j->on('hr.school_id', '=', 'hw.school_id')->on('hr.homework_id', '=', 'hw.id'))
            ->join('academic_years as yr', fn ($j) => $j->on('yr.school_id', '=', 'hw.school_id')->on('yr.id', '=', 'hw.year_id'))
            ->join('class_subjects as cs', fn ($j) => $j->on('cs.school_id', '=', 'hw.school_id')->on('cs.id', '=', 'hw.class_subject_id'))
            ->join('subjects as sb', fn ($j) => $j->on('sb.school_id', '=', 'cs.school_id')->on('sb.id', '=', 'cs.subject_id'))
            ->leftJoin('portal_homework_uploads as ph', fn ($j) => $j->on('ph.school_id', '=', 'hr.school_id')
                ->on('ph.homework_id', '=', 'hr.homework_id')->on('ph.student_id', '=', 'hr.student_id'))
            ->where('hw.school_id', $school)->where('hr.student_id', $student)
            ->whereIn('hw.status', ['published', 'closed'])->whereNotNull('hw.published_on')
            ->select(['hw.*', 'hr.id as receipt_id', 'hr.enrollment_id', 'hr.received_on', 'hr.score', 'hr.feedback', 'yr.status as academic_year_status',
                'yr.starts_on', 'yr.ends_on', 'sb.name as subject_name', 'ph.id as upload_id', 'ph.name as upload_name',
                'ph.size as upload_size', 'ph.created_at as submitted_at', 'ph.digest']);
    }

    private function one(User $actor, int $student, int $id): object
    {
        $row = $this->visible($actor->school_id, $student)->where('hw.id', $id)->first();
        abort_if($row === null, 404, 'Homework unavailable.');

        return $row;
    }

    private function upload(int $school, int $assignment, int $student): object
    {
        $row = StudentData::scoped('portal_homework_uploads', $school)->where('homework_id', $assignment)->where('student_id', $student)->first();
        abort_if($row === null, 404, 'Submission unavailable.');

        return $row;
    }

    private function project(User $actor, int $student, string $kind, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $today = StudentData::today($actor->school);
        $placements = $kind === 'student' ? $this->currentlyPlaced($actor->school_id, $student, $today, $rows) : collect();
        $files = StudentData::scoped('homework_attachments', $actor->school_id)->whereIn('homework_id', array_column($rows, 'id'))
            ->orderBy('id')->get(['id', 'homework_id', 'name', 'mime', 'size'])->groupBy('homework_id');

        return array_map(fn ($row) => StudentData::fields($row, ['id', 'title', 'instructions', 'status', 'due_on', 'published_on', 'subject_name', 'academic_year_status']) + [
            'can_submit' => $row->upload_id === null && $row->received_on === null && $this->writableDay($row, $today) && $placements->has($row->enrollment_id.':'.$row->section_id),
            'attachments' => $files->get($row->id, collect())->map(fn ($file) => StudentData::fields($file, ['id', 'name', 'mime']) + ['size' => (int) $file->size])->all(),
            'work' => $this->work($row, $row->due_on) + ['online' => $row->upload_id === null ? null : [
                'name' => $row->upload_name, 'size' => (int) $row->upload_size, 'submitted_at' => $row->submitted_at,
            ]],
        ], $rows);
    }

    private function currentlyPlaced(int $school, int $student, string $today, array $assignments): Collection
    {
        return DB::table('enrollment_placements as p')
            ->join('enrollments as e', fn ($j) => $j->on('e.school_id', '=', 'p.school_id')->on('e.id', '=', 'p.enrollment_id'))
            ->join('students as st', fn ($j) => $j->on('st.school_id', '=', 'p.school_id')->on('st.id', '=', 'p.student_id'))
            ->where('p.school_id', $school)->where('p.student_id', $student)
            ->where('st.status', 'active')->where('e.status', 'active')->whereIn('p.enrollment_id', array_unique(array_column($assignments, 'enrollment_id')))
            ->where('p.starts_on', '<=', $today)->where('e.starts_on', '<=', $today)
            ->where(fn ($q) => $q->whereNull('p.ends_on')->orWhere('p.ends_on', '>', $today))
            ->where(fn ($q) => $q->whereNull('e.ends_on')->orWhere('e.ends_on', '>', $today))
            ->get(['p.enrollment_id', 'p.section_id'])->keyBy(fn ($r) => $r->enrollment_id.':'.$r->section_id);
    }

    private function writableDay(object $row, string $today): bool
    {
        return $row->status === 'published' && $row->academic_year_status === 'open'
            && $today >= max($row->published_on, $row->starts_on) && $today < $row->ends_on;
    }

    private function work(object $row, string $due): array
    {
        return ['status' => $row->received_on === null ? 'not_received' : ($row->score === null && $row->feedback === null ? 'received' : 'reviewed'),
            'received_on' => $row->received_on, 'late' => $row->received_on !== null && $row->received_on > $due,
            'score' => $row->score === null ? null : (int) $row->score, 'feedback' => $row->feedback];
    }

    private function staffRows(User $actor, object $row, ?int $only = null): array
    {
        return DB::table('portal_homework_uploads as u')
            ->join('homework_receipts as hr', fn ($j) => $j->on('hr.school_id', '=', 'u.school_id')->on('hr.homework_id', '=', 'u.homework_id')->on('hr.student_id', '=', 'u.student_id'))
            ->join('students as stu', fn ($j) => $j->on('stu.school_id', '=', 'u.school_id')->on('stu.id', '=', 'u.student_id'))
            ->where('u.school_id', $actor->school_id)->where('u.homework_id', $row->id)
            ->when($only !== null, fn ($q) => $q->where('u.student_id', $only))
            ->orderBy('stu.name')->orderBy('stu.id')->get(['u.student_id', 'stu.name as student_name', 'stu.admission_no',
                'u.name as filename', 'u.size', 'u.created_at as submitted_at', 'hr.received_on', 'hr.score', 'hr.feedback'])
            ->map(fn ($file) => StudentData::fields($file, ['student_id', 'student_name', 'admission_no', 'filename', 'submitted_at']) +
                $this->work($file, $row->due_on) + ['size' => (int) $file->size, 'assignment_version' => (int) $row->version])->all();
    }

    private function stream(User $actor, int $assignment, object $file, string $namespace, string $event): StreamedResponse
    {
        abort_unless(preg_match('~\A'.preg_quote($namespace, '~').'/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z~D', $file->key) === 1,
            404, 'File unavailable.');
        $disk = Storage::disk('local');
        try {
            abort_unless($disk->exists($file->key), 404, 'File unavailable.');
            $stream = $disk->readStream($file->key);
        } catch (FilesystemException) {
            abort(503, 'Private file storage is unavailable.');
        }
        abort_unless(is_resource($stream), 404, 'File unavailable.');
        $metadata = fstat($stream);
        if ($metadata === false || $metadata['size'] !== (int) $file->size) {
            fclose($stream);
            abort(404, 'File unavailable.');
        }
        try {
            Audit::record($actor->school_id, $actor->id, $event, 'homework_assignments', $assignment, ['file_id' => (int) $file->id]);
        } catch (Throwable $failure) {
            fclose($stream);
            throw $failure;
        }

        return response()->streamDownload(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $file->name, ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) $file->size,
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => 'sandbox']);
    }
}
