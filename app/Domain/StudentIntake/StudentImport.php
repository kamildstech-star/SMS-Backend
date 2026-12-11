<?php

namespace App\Domain\StudentIntake;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentRecords;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class StudentImport
{
    private const PREVIEW_SECONDS = 600;

    private const FORMAT = 'sms.student-import.v1';

    public function __construct(private readonly AccessAdministration $access, private readonly StudentRecords $students) {}

    public function authorize(User $actor): void
    {
        abort_unless($actor->allows('students.view') && $actor->allows('students.import'), 403, 'You do not have access to student imports.');
    }

    public function preview(User $actor, array $csv): array
    {
        $this->authorize($actor);
        $school = $actor->school()->firstOrFail();

        try {
            [, $summary] = $this->validateRows($school, $csv['records']);
        } catch (QueryException) {
            abort(503, 'The import preview could not be completed.');
        }
        if ($summary['invalid_rows'] === 0) {
            $summary['preview_token'] = Crypt::encryptString(json_encode([
                'format' => self::FORMAT,
                'school' => $school->id,
                'actor' => $actor->id,
                'epoch' => $actor->session_epoch,
                'digest' => $csv['digest'],
                'expires' => now()->timestamp + self::PREVIEW_SECONDS,
            ], JSON_THROW_ON_ERROR));
        }

        return $summary;
    }

    public function commit(User $actor, array $csv, string $previewToken, string $requestKey): array
    {
        $this->authorize($actor);
        try {
            return $this->access->write($actor, function (School $school, User $current) use ($csv, $previewToken, $requestKey) {
                $this->authorize($current);
                $existing = DB::table('student_import_batches')->where([
                    'school_id' => $school->id, 'requested_by' => $current->id, 'request_key' => $requestKey,
                ])->first();
                if ($existing !== null) {
                    abort_unless(hash_equals($existing->source_sha256, $csv['digest']), 409,
                        'This import request key has already been used for a different file.');

                    return $this->success((int) $existing->id, (int) $existing->row_count, replayed: true);
                }

                $this->requirePreview($school, $current, $csv['digest'], $previewToken);
                [$rows, $summary] = $this->validateRows($school, $csv['records']);
                if ($summary['invalid_rows'] !== 0) {
                    throw new ImportStudentRowsRejected($summary);
                }

                $now = now();
                $batch = DB::table('student_import_batches')->insertGetId([
                    'school_id' => $school->id, 'requested_by' => $current->id,
                    'request_key' => $requestKey, 'source_sha256' => $csv['digest'], 'row_count' => count($rows),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                foreach ($rows as $line => $validated) {
                    try {
                        $student = $this->students->importCreate($school, $current, $validated);
                    } catch (ValidationException $error) {
                        throw new ImportStudentRowsRejected($this->summary(count($rows), [$line => $error->errors()]));
                    } catch (HttpExceptionInterface $error) {
                        if (! in_array($error->getStatusCode(), [404, 409, 422], true)) {
                            throw $error;
                        }
                        throw new ImportStudentRowsRejected($this->summary(count($rows), [
                            $line => ['record' => ['This row no longer meets the student or enrollment rules.']],
                        ]));
                    }
                    DB::table('student_import_rows')->insert([
                        'school_id' => $school->id, 'batch_id' => $batch, 'source_row' => $line,
                        'student_id' => $student['id'], 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }

                Audit::record($school->id, $current->id, 'students.imported', 'student_import_batches', $batch, [
                    'row_count' => count($rows),
                ]);

                return $this->success($batch, count($rows), replayed: false);
            });
        } catch (QueryException) {
            // Database exception messages may interpolate names and contact information.
            abort(503, 'The import could not be completed. No rows were imported.');
        }
    }

    /**
     * @return array{0:array<int,array>,1:array}
     */
    private function validateRows(School $school, array $records): array
    {
        $rows = [];
        $errors = [];
        $identities = [];
        foreach ($records as $record) {
            $line = $record['row'];
            if ($record['errors'] !== []) {
                $errors[$line] = $record['errors'];

                continue;
            }
            $data = $record['values'];
            if ($data['name'] !== null && $data['date_of_birth'] !== null) {
                // Match StudentData's identity normalization used when the rows are committed.
                $identities[mb_strtolower(Str::squish($data['name']))."\x1F".$data['date_of_birth']][] = $line;
            }
            try {
                $rows[$line] = $this->students->validateImport($school, $data);
            } catch (ValidationException $error) {
                $errors[$line] = $error->errors();
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [404, 409, 422], true)) {
                    throw $error;
                }
                $errors[$line] = ['record' => ['The selected year, class or section is not available for this student.']];
            }
        }

        foreach ($identities as $lines) {
            if (count($lines) < 2) {
                continue;
            }
            foreach ($lines as $line) {
                $errors[$line]['name'][] = 'This name and date of birth repeat within the CSV.';
                unset($rows[$line]);
            }
        }

        $this->validateBatchCapacity($school, $rows, $errors);

        return [$rows, $this->summary(count($records), $errors)];
    }

    private function validateBatchCapacity(School $school, array &$rows, array &$errors): void
    {
        $groups = [];
        foreach ($rows as $line => $row) {
            $groups[$row['year_id'].':'.$row['section_id']][$line] = $row;
        }

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $target = reset($group);
            $section = DB::table('sections')->where([
                'school_id' => $school->id, 'year_id' => $target['year_id'], 'id' => $target['section_id'],
            ])->first(['capacity']);
            $yearEnd = DB::table('academic_years')->where(['school_id' => $school->id, 'id' => $target['year_id']])->value('ends_on');
            if (! $section || $section->capacity === null || $yearEnd === null) {
                // Each row has already been validated against its selected target. Commit rechecks the school under lock.
                continue;
            }
            $firstStart = min(array_column($group, 'starts_on'));
            $intervals = DB::table('enrollment_placements')->where([
                'school_id' => $school->id, 'year_id' => $target['year_id'], 'section_id' => $target['section_id'],
            ])->where(function ($query) use ($firstStart): void {
                $query->whereNull('ends_on')->orWhere('ends_on', '>', $firstStart);
            })->get(['starts_on', 'ends_on']);
            $events = [];
            foreach ($intervals as $interval) {
                $start = max($interval->starts_on, $firstStart);
                $end = min($interval->ends_on ?? $yearEnd, $yearEnd);
                if ($start < $end) {
                    $events[$start] = ($events[$start] ?? 0) + 1;
                    $events[$end] = ($events[$end] ?? 0) - 1;
                }
            }

            // Model preceding CSV rows as additional placements, without writing any student or enrollment.
            foreach ($group as $line => $row) {
                $start = $row['starts_on'];
                $events[$start] = ($events[$start] ?? 0) + 1;
                $events[$yearEnd] = ($events[$yearEnd] ?? 0) - 1;
                ksort($events);
                $occupied = 0;
                foreach ($events as $date => $delta) {
                    $occupied += $delta;
                    if ($date >= $start && $date < $yearEnd && $occupied > $section->capacity) {
                        $errors[$line]['section_id'][] = 'This section is over its configured capacity when earlier rows in this CSV are included.';
                        unset($rows[$line]);
                        $events[$start]--;
                        $events[$yearEnd]++;

                        break;
                    }
                }
            }
        }
    }

    private function requirePreview(School $school, User $actor, string $digest, string $token): void
    {
        try {
            $value = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $value = null;
        }
        if (! is_array($value) || ($value['format'] ?? null) !== self::FORMAT
            || ($value['school'] ?? null) !== $school->id || ($value['actor'] ?? null) !== $actor->id
            || ($value['epoch'] ?? null) !== $actor->session_epoch || ($value['expires'] ?? 0) <= now()->timestamp
            || ! is_string($value['digest'] ?? null) || ! hash_equals($value['digest'], $digest)) {
            throw ValidationException::withMessages(['preview_token' => 'Preview this exact file again before importing.']);
        }
    }

    private function summary(int $total, array $errors): array
    {
        ksort($errors, SORT_NUMERIC);
        $list = [];
        foreach ($errors as $line => $fields) {
            $list[] = ['row' => $line, 'errors' => $fields];
        }

        return [
            'total_rows' => $total, 'valid_rows' => $total - count($list), 'invalid_rows' => count($list),
            'errors' => $list,
        ];
    }

    private function success(int $batch, int $total, bool $replayed): array
    {
        return $this->summary($total, []) + ['batch_id' => $batch, 'created_rows' => $total, 'replayed' => $replayed];
    }
}
