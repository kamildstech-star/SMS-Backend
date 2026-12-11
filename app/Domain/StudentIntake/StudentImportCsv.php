<?php

namespace App\Domain\StudentIntake;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

final class StudentImportCsv
{
    public const MAX_KIB = 512;

    private const MAX_ROWS = 200;

    private const MAX_LINES = 4000;

    private const REQUIRED = ['name', 'date_of_birth', 'year_id', 'year_class_id', 'section_id', 'starts_on'];

    private const OPTIONAL = ['email', 'contact_phone', 'address'];

    /**
     * @return array{digest:string,records:list<array{row:int,values:array,errors:array}>}
     */
    public function read(UploadedFile $file): array
    {
        if (strtolower($file->getClientOriginalExtension()) !== 'csv') {
            $this->invalid('Choose a UTF-8 CSV file ending in .csv.');
        }
        $bytes = file_get_contents($file->getPathname(), length: self::MAX_KIB * 1024 + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_KIB * 1024 || preg_match('//u', $bytes) !== 1
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $bytes)) {
            $this->invalid('Use a UTF-8 CSV file no larger than 512 KiB.');
        }
        $digest = hash('sha256', $bytes);
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        $lines = $this->records($bytes);
        if ($lines === []) {
            $this->invalid('The CSV needs headings and at least one student row.');
        }
        $headers = array_map(static fn (string $value): string => strtolower(trim($value)), array_shift($lines)['values']);
        $missing = array_diff(self::REQUIRED, $headers);
        $unknown = array_diff($headers, [...self::REQUIRED, ...self::OPTIONAL]);
        if ($missing !== [] || $unknown !== [] || count($headers) !== count(array_unique($headers))) {
            $this->invalid('Required CSV columns: '.implode(', ', self::REQUIRED).'. Optional: '.implode(', ', self::OPTIONAL).'. Use each column at most once.');
        }
        if ($lines === []) {
            $this->invalid('The CSV needs at least one student row.');
        }
        $records = [];
        foreach ($lines as $line) {
            if (count($line['values']) !== count($headers)) {
                $records[] = [
                    'row' => $line['row'], 'values' => [],
                    'errors' => ['record' => ['This row does not have the same number of columns as the header.']],
                ];

                continue;
            }
            $values = array_combine($headers, array_map(static function (string $value): ?string {
                $trimmed = trim($value);

                return $trimmed === '' ? null : $trimmed;
            }, $line['values']));
            $errors = [];
            foreach (self::REQUIRED as $field) {
                if ($values[$field] === null) {
                    $errors[$field] = ['This cell is required for student enrollment.'];
                }
            }
            $records[] = ['row' => $line['row'], 'values' => $values, 'errors' => $errors];
        }

        return ['digest' => $digest, 'records' => $records];
    }

    /**
     * Parse comma-delimited CSV with doubled quotes and CR/LF/CRLF lines.
     * Unlike a permissive reader, reject misquoted data rather than silently folding rows.
     *
     * @return list<array{row:int,values:list<string>}>
     */
    private function records(string $bytes): array
    {
        $records = [];
        $fields = [];
        $field = '';
        $state = 'new';
        $line = $row = 1;
        $finish = function () use (&$records, &$fields, &$field, &$row, &$state, &$line): void {
            $fields[] = $field;
            if (count($fields) > 1 || trim($field) !== '') {
                $records[] = ['row' => $row, 'values' => $fields];
                if (count($records) > self::MAX_ROWS + 1) {
                    $this->invalid('The CSV can contain up to '.self::MAX_ROWS.' student rows.');
                }
            }
            $fields = [];
            $field = '';
            $state = 'new';
            $row = $line;
        };

        for ($i = 0, $length = strlen($bytes); $i < $length; $i++) {
            $character = $bytes[$i];
            if ($character === "\r" || $character === "\n") {
                if ($character === "\r" && ($bytes[$i + 1] ?? null) === "\n") {
                    $i++;
                }
                $line++;
                if ($line > self::MAX_LINES) {
                    $this->invalid('The CSV contains too many lines.');
                }
                if ($state === 'quoted') {
                    $field .= "\n";
                } else {
                    $finish();
                }

                continue;
            }
            if ($state === 'quoted') {
                if ($character === '"' && ($bytes[$i + 1] ?? null) === '"') {
                    $field .= '"';
                    $i++;
                } elseif ($character === '"') {
                    $state = 'closed';
                } else {
                    $field .= $character;
                }

                continue;
            }
            if ($character === ',') {
                $fields[] = $field;
                if (count($fields) > 20) {
                    $this->invalid('Too many columns at CSV line '.$row.'.');
                }
                $field = '';
                $state = 'new';

                continue;
            }
            if ($state === 'closed' || ($character === '"' && $state !== 'new')) {
                $this->invalid('Check the quotation marks at CSV line '.$row.'.');
            }
            if ($character === '"') {
                $state = 'quoted';
            } else {
                $field .= $character;
                $state = 'plain';
            }
        }
        if ($state === 'quoted') {
            $this->invalid('A quoted cell was not closed at CSV line '.$row.'.');
        }
        $finish();

        return $records;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
