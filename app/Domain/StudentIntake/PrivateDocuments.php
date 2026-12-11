<?php

namespace App\Domain\StudentIntake;

use App\Domain\Access\AccessAdministration;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class PrivateDocuments
{
    public const MAX_KIB = 5120;

    public const KINDS = ['identity', 'address', 'prior_school', 'consent', 'other'];

    private const MIME_EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private readonly AccessAdministration $access) {}

    public function authorize(User $user, DocumentOwner $owner, bool $write = false): void
    {
        abort_unless($user->allows($owner->viewPermission()) && $user->allows('documents.view')
            && (! $write || ($user->allows('documents.manage') && $user->allows($owner->updatePermission()))),
            403, 'You do not have access to these documents.');
    }

    public function page(User $user, DocumentOwner $owner, int $parent, int $perPage, int $page): array
    {
        $this->authorize($user, $owner);
        $this->parent($user->school_id, $owner, $parent);

        $list = $this->documents($user->school_id, $owner, $parent)->orderByDesc('d.id')
            ->paginate($perPage, ['d.id', 'd.kind', 'd.created_at', 'a.original_name', 'a.mime_type', 'a.size_bytes'], 'page', $page);

        return [
            'data' => array_map($this->project(...), $list->items()),
            'meta' => [
                'current_page' => $list->currentPage(), 'last_page' => $list->lastPage(),
                'per_page' => $list->perPage(), 'total' => $list->total(),
            ],
        ];
    }

    public function upload(User $user, DocumentOwner $owner, int $parent, string $kind, UploadedFile $file): array
    {
        $this->authorize($user, $owner, true);
        $this->parent($user->school_id, $owner, $parent, write: true);
        $mime = $this->validateContent($file);
        $name = $this->filename($file, $mime);
        $storageKey = 'phase-three-documents/'.Str::uuid();
        $disk = Storage::disk('local');
        $stored = false;

        try {
            return $this->access->write($user, function (School $school, User $current) use ($owner, $parent, $kind, $file, $storageKey, $disk, $mime, $name, &$stored) {
                $this->authorize($current, $owner, true);
                $this->parent($school->id, $owner, $parent, write: true);

                // The stable random key survives transaction retries; write range is private local storage only.
                $result = $disk->putFileAs(dirname($storageKey), $file, basename($storageKey), ['visibility' => 'private']);
                abort_unless($result === $storageKey, 503, 'Private document storage is unavailable.');
                $stored = true;
                $now = now();
                $attachment = DB::table('attachments')->insertGetId([
                    'school_id' => $school->id, 'uploaded_by' => $current->id,
                    'subject_type' => $owner->table(), 'subject_id' => $parent,
                    'disk' => 'local', 'storage_key' => $storageKey, 'original_name' => $name, 'mime_type' => $mime,
                    'size_bytes' => $file->getSize(), 'created_at' => $now, 'updated_at' => $now,
                ]);
                $id = DB::table($owner->documentTable())->insertGetId([
                    'school_id' => $school->id, $owner->foreignKey() => $parent, 'attachment_id' => $attachment,
                    'kind' => $kind, 'created_at' => $now, 'updated_at' => $now,
                ]);

                Audit::record($school->id, $current->id, 'documents.uploaded', $owner->documentTable(), $id, [
                    'owner_id' => $parent, 'kind' => $kind,
                ]);

                return $this->project((object) [
                    'id' => $id, 'kind' => $kind, 'original_name' => $name, 'mime_type' => $mime,
                    'size_bytes' => $file->getSize(), 'created_at' => $now,
                ]);
            });
        } catch (Throwable $exception) {
            try {
                if ($stored || $disk->exists($storageKey)) {
                    $disk->delete($storageKey);
                }
            } catch (Throwable) {
                // Cleanup is best effort; do not publish file paths or original names in logs.
            }
            if ($exception instanceof QueryException) {
                // Query exceptions may interpolate private filenames into logs.
                abort(503, 'The document could not be saved.');
            }

            throw $exception;
        }
    }

    public function download(User $user, DocumentOwner $owner, int $parent, int $document): StreamedResponse
    {
        $this->authorize($user, $owner);
        $this->parent($user->school_id, $owner, $parent);
        $row = $this->documents($user->school_id, $owner, $parent)->where('d.id', $document)
            ->first(['d.kind', 'a.original_name', 'a.disk', 'a.storage_key']);

        abort_unless($row && $row->disk === 'local'
            && preg_match('/\Aphase-three-documents\/[a-f0-9-]{36}\z/D', $row->storage_key), 404, 'Document not found.');
        $disk = Storage::disk('local');
        abort_unless($disk->fileExists($row->storage_key), 404, 'Document not found.');

        Audit::record($user->school_id, $user->id, 'documents.downloaded', $owner->documentTable(), $document, [
            'owner_id' => $parent,
        ]);

        return $disk->download($row->storage_key, $row->original_name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function parent(int $school, DocumentOwner $owner, int $parent, bool $write = false): object
    {
        $columns = $owner === DocumentOwner::Application ? ['id', 'status', 'year_id'] : ['id', 'status'];
        $row = DB::table($owner->table())->where(['school_id' => $school, 'id' => $parent])->first($columns);
        abort_if(! $row, 404, 'Record not found.');
        if ($write && $owner === DocumentOwner::Application) {
            abort_unless(in_array($row->status, ['draft', 'submitted', 'in_review'], true),
                409, 'The application is final and its documents are read-only.');
            $status = DB::table('academic_years')->where(['school_id' => $school, 'id' => $row->year_id])->value('status');
            abort_unless(in_array($status, ['planned', 'open'], true), 409, 'The application year is closed and its documents are read-only.');
        }

        return $row;
    }

    private function documents(int $school, DocumentOwner $owner, int $parent): Builder
    {
        return DB::table($owner->documentTable().' as d')
            ->join('attachments as a', function ($join): void {
                $join->on('a.school_id', '=', 'd.school_id')->on('a.id', '=', 'd.attachment_id');
            })
            ->where('d.school_id', $school)->where('d.'.$owner->foreignKey(), $parent)
            ->where('a.subject_type', $owner->table())->where('a.subject_id', $parent);
    }

    private function project(object $row): array
    {
        return [
            'id' => (int) $row->id, 'kind' => $row->kind, 'filename' => $row->original_name,
            'mime_type' => $row->mime_type, 'size_bytes' => (int) $row->size_bytes,
            'created_at' => CarbonImmutable::parse($row->created_at)->toISOString(),
        ];
    }

    private function validateContent(UploadedFile $file): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
        $invalid = static function (): never {
            throw ValidationException::withMessages(['file' => 'Upload a valid PDF, JPEG or PNG document.']);
        };

        if (! is_string($mime) || ! isset(self::MIME_EXTENSIONS[$mime])) {
            $invalid();
        }
        $bytes = file_get_contents($file->getPathname());
        if ($bytes === false) {
            $invalid();
        }
        if ($mime === 'application/pdf') {
            if (! str_starts_with($bytes, '%PDF-') || ! str_ends_with(rtrim($bytes), '%%EOF')) {
                $invalid();
            }
        } else {
            $dimensions = @getimagesize($file->getPathname());
            if ($dimensions === false || $dimensions['mime'] !== $mime || $dimensions[0] * $dimensions[1] > 25_000_000) {
                $invalid();
            }
            $trailer = $mime === 'image/jpeg' ? "\xFF\xD9" : "\x00\x00\x00\x00IEND\xAE\x42\x60\x82";
            if (! str_ends_with($bytes, $trailer)) {
                $invalid();
            }
        }

        return $mime;
    }

    private function filename(UploadedFile $file, string $mime): string
    {
        $base = pathinfo(basename(str_replace('\\', '/', $file->getClientOriginalName())), PATHINFO_FILENAME);
        $name = trim((string) preg_replace('/[^A-Za-z0-9 _.-]+/', '-', Str::ascii($base)), ' .-_');

        return (substr($name, 0, 120) ?: 'document').'.'.self::MIME_EXTENSIONS[$mime];
    }
}
