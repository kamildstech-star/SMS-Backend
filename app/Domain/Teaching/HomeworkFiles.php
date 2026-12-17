<?php

namespace App\Domain\Teaching;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class HomeworkFiles
{
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public function __construct(private readonly AccessAdministration $writes, private readonly Homework $homework) {}

    public function upload(User $actor, int $id, int $version, UploadedFile $file): array
    {
        TeachingAccess::require($actor, 'homework.view', 'homework.manage');
        $this->homework->writable($actor, $id, $version, true);
        $mime = $this->mime($file);
        $safe = trim((string) preg_replace('/[^A-Za-z0-9 _.-]+/', '-', Str::ascii(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))), ' .-_');
        $name = (substr($safe, 0, 110) ?: 'assignment').'.'.self::EXTENSIONS[$mime];
        $key = 'phase-seven-homework/'.Str::uuid();
        $disk = Storage::disk('local');
        $stored = false;
        try {
            return $this->writes->write($actor, function (School $school, User $current) use ($id, $version, $file, $mime, $name, $key, $disk, &$stored) {
                $row = $this->homework->writable($current, $id, $version, true);
                $count = StudentData::scoped('homework_attachments', $school->id)->where('homework_id', $id)->count();
                StudentData::require($count < 5, 'file', 'An assignment can have at most five attachments.');
                try {
                    $stored = $disk->putFileAs(dirname($key), $file, basename($key), ['visibility' => 'private']) === $key;
                } catch (Throwable) {
                    abort(503, 'Private file storage is unavailable.');
                }
                abort_unless($stored, 503, 'Private file storage is unavailable.');
                $attachment = StudentData::insert('homework_attachments', $school->id, [
                    'homework_id' => $id, 'key' => $key, 'name' => $name, 'mime' => $mime, 'size' => $file->getSize(),
                ]);
                StudentData::update('homework_assignments', $school->id, $id, ['version' => $row->version + 1]);
                Audit::record($school->id, $current->id, 'homework.file.added', 'homework_assignments', $id, ['attachment_id' => $attachment]);

                return $this->homework->show($current, $id);
            });
        } catch (Throwable $failure) {
            $this->cleanup($key);
            if ($failure instanceof QueryException) {
                abort(503, 'The file could not be saved.');
            }
            throw $failure;
        }
    }

    public function delete(User $actor, int $id, int $attachment, int $version): array
    {
        $key = null;
        $data = $this->writes->write($actor, function (School $school, User $current) use ($id, $attachment, $version, &$key) {
            $row = $this->homework->writable($current, $id, $version, true);
            $file = $this->file($school->id, $id, $attachment);
            $key = $file->key;
            StudentData::scoped('homework_attachments', $school->id)->where('id', $attachment)->delete();
            StudentData::update('homework_assignments', $school->id, $id, ['version' => $row->version + 1]);
            Audit::record($school->id, $current->id, 'homework.file.removed', 'homework_assignments', $id, ['attachment_id' => $attachment]);

            return $this->homework->show($current, $id);
        });
        if ($key !== null) {
            $this->cleanup($key);
        }

        return $data;
    }

    public function download(User $actor, int $id, int $attachment): StreamedResponse
    {
        $this->homework->one($actor, $id);
        $file = $this->file($actor->school_id, $id, $attachment);
        try {
            $disk = Storage::disk('local');
            abort_unless($disk->exists($file->key), 404, 'Attachment unavailable.');
            $stream = $disk->readStream($file->key);
        } catch (FilesystemException) {
            abort(503, 'Private file storage is unavailable.');
        }
        abort_unless(is_resource($stream), 404, 'Attachment unavailable.');
        $stat = fstat($stream);
        if ($stat === false || $stat['size'] !== (int) $file->size) {
            fclose($stream);
            abort(404, 'Attachment unavailable.');
        }
        try {
            Audit::record($actor->school_id, $actor->id, 'homework.file.downloaded', 'homework_assignments', $id, ['attachment_id' => $attachment]);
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
        }, $file->name, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $file->size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ]);
    }

    private function file(int $school, int $id, int $attachment): object
    {
        $file = StudentData::scoped('homework_attachments', $school)->where('homework_id', $id)->where('id', $attachment)->first();
        abort_if($file === null || ! $this->validKey($file->key), 404, 'Attachment not found.');

        return $file;
    }

    private function mime(UploadedFile $file): string
    {
        $bytes = file_get_contents($file->getPathname());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
        $valid = $bytes !== false && strlen($bytes) >= 12 && strlen($bytes) <= 5 * 1024 * 1024 && isset(self::EXTENSIONS[$mime]);
        if ($valid && $mime === 'application/pdf') {
            $names = preg_replace_callback('/#([a-fA-F0-9]{2})/', fn ($m) => chr(hexdec($m[1])), $bytes);
            $valid = str_starts_with($bytes, '%PDF-') && str_ends_with(rtrim($bytes), '%%EOF')
                && ! preg_match('~/\s*(JavaScript|JS|OpenAction|AA|Launch|EmbeddedFiles?|RichMedia|SubmitForm|XFA|Encrypt|ObjStm)\b~i', $names);
        } elseif ($valid) {
            $picture = @getimagesize($file->getPathname());
            $valid = $picture !== false && $picture['mime'] === $mime && $picture[0] * $picture[1] <= 25_000_000
                && str_ends_with($bytes, $mime === 'image/jpeg' ? "\xFF\xD9" : "\x00\x00\x00\x00IEND\xAE\x42\x60\x82");
        }
        StudentData::require($valid, 'file', 'Use a valid image or a plain PDF without scripts, attachments or encryption (maximum 5 MiB).');

        return $mime;
    }

    private function validKey(string $key): bool
    {
        return preg_match('~\Aphase-seven-homework/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z~D', $key) === 1;
    }

    private function cleanup(string $key): void
    {
        if ($this->validKey($key)) {
            try {
                Storage::disk('local')->delete($key);
            } catch (Throwable) {
                // The failed cleanup is an unreachable private file, never a public URL.
            }
        }
    }
}
