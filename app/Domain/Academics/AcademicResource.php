<?php

namespace App\Domain\Academics;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

enum AcademicResource: string
{
    case Years = 'years';
    case Terms = 'terms';
    case Classes = 'classes';
    case YearClasses = 'year-classes';
    case Sections = 'sections';
    case Subjects = 'subjects';
    case ClassSubjects = 'class-subjects';
    case Staff = 'staff';
    case Assignments = 'teacher-assignments';
    case Holidays = 'holidays';
    case GradingScales = 'grading-scales';

    public function table(): string
    {
        return match ($this) {
            self::Years => 'academic_years',
            self::Terms => 'academic_terms',
            self::Assignments => 'teacher_assignments',
            self::Holidays => 'school_holidays',
            default => str_replace('-', '_', $this->value),
        };
    }

    public function yearScoped(): bool
    {
        return in_array($this, [self::Terms, self::YearClasses, self::Sections, self::ClassSubjects, self::Assignments, self::Holidays], true);
    }

    public function fields(): array
    {
        return array_keys($this->rules());
    }

    public function immutable(): array
    {
        return match ($this) {
            self::Terms, self::Holidays => ['year_id'],
            self::YearClasses => ['year_id', 'class_id'],
            self::Sections => ['year_id', 'year_class_id'],
            self::ClassSubjects => ['year_id', 'year_class_id', 'subject_id'],
            self::Staff => ['employee_no'],
            self::GradingScales => ['code', 'name', 'bands'],
            self::Assignments => ['year_id', 'year_class_id', 'section_id', 'class_subject_id', 'staff_id', 'role'],
            default => [],
        };
    }

    public function uniqueFields(): array
    {
        return match ($this) {
            self::Years, self::Classes, self::Subjects => ['code'],
            self::Terms => ['year_id', 'code'],
            self::YearClasses => ['year_id', 'class_id'],
            self::Sections => ['year_id', 'year_class_id', 'code'],
            self::ClassSubjects => ['year_id', 'year_class_id', 'subject_id'],
            self::Staff => ['employee_no'],
            self::Assignments => ['section_id', 'staff_id', 'class_subject_id', 'starts_on'],
            self::Holidays => ['year_id', 'name', 'starts_on', 'ends_on'],
            self::GradingScales => [],
        };
    }

    public function writeInput(array $input, ?object $existing): array
    {
        // Failing on unknown keys makes it clear which fields are actually writable.
        foreach (array_diff(array_keys($input), $this->fields()) as $key) {
            throw ValidationException::withMessages([$key => 'This field cannot be changed here.']);
        }
        $rules = $this->rules();
        if ($existing !== null) {
            foreach ($rules as &$fieldRules) {
                if (! in_array('sometimes', $fieldRules, true)) {
                    array_unshift($fieldRules, 'sometimes');
                }
            }
            unset($fieldRules);
        }
        foreach (['code', 'employee_no'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = strtoupper(trim($input[$key]));
            }
        }
        if ($this === self::GradingScales) {
            $rules += [
                'bands.*' => ['required', 'array:name,min_score,max_score'],
                'bands.*.name' => ['required', 'string', 'max:50', 'distinct:ignore_case'],
                'bands.*.min_score' => ['required', 'regex:/\A(?:100|[0-9]{1,2})(?:\.[0-9]{1,2})?\z/D'],
                'bands.*.max_score' => ['required', 'regex:/\A(?:100|[0-9]{1,2})(?:\.[0-9]{1,2})?\z/D'],
            ];
        }
        $changes = Validator::make($input, $rules)->validate();
        $identifiers = array_filter($this->fields(), fn (string $key) => str_ends_with($key, '_id') || $key === 'capacity');
        foreach ($identifiers as $key) {
            if (isset($changes[$key])) {
                $changes[$key] = (int) $changes[$key];
            }
        }
        foreach (['is_active', 'is_elective', 'is_teaching_eligible'] as $key) {
            if (isset($changes[$key])) {
                $changes[$key] = (bool) $changes[$key];
            }
        }

        return $changes;
    }

    public function project(object $row): array
    {
        $data = ['id' => (int) $row->id] + Arr::only((array) $row, $this->fields());
        foreach ($data as $key => &$value) {
            if (str_starts_with($key, 'is_')) {
                $value = (bool) $value;
            } elseif ($value !== null && (str_ends_with($key, '_id') || $key === 'capacity')) {
                $value = (int) $value;
            }
        }
        unset($value);

        return $data;
    }

    public function defaults(): array
    {
        return match ($this) {
            self::YearClasses => ['grading_scale_id' => null],
            self::Sections => ['capacity' => null],
            self::ClassSubjects => ['is_elective' => false],
            self::Staff => ['user_id' => null, 'is_teaching_eligible' => true],
            self::Assignments => ['class_subject_id' => null, 'ends_on' => null],
            default => [],
        } + ($this === self::Years ? [] : ['is_active' => true]);
    }

    private function rules(): array
    {
        $id = ['required', 'integer', 'min:1'];
        $nullableId = ['nullable', 'integer', 'min:1'];
        $active = ['sometimes', 'required', 'boolean'];
        $code = ['required', 'string', 'max:40', 'regex:/\A[A-Z0-9][A-Z0-9_-]*\z/D'];
        $name = ['required', 'string', 'max:160'];
        $date = ['required', 'date_format:Y-m-d'];
        $dates = ['starts_on' => $date, 'ends_on' => $date];
        $codeName = ['code' => $code, 'name' => $name];
        $year = ['year_id' => $id];

        return match ($this) {
            self::Years => $codeName + $dates,
            self::Terms => $year + $codeName + $dates,
            self::Classes, self::Subjects => $codeName,
            self::YearClasses => $year + ['class_id' => $id, 'grading_scale_id' => $nullableId],
            self::Sections => $year + ['year_class_id' => $id] + $codeName + ['capacity' => ['nullable', 'integer', 'min:1', 'max:10000']],
            self::ClassSubjects => $year + ['year_class_id' => $id, 'subject_id' => $id, 'is_elective' => $active],
            self::Staff => ['employee_no' => $code, 'name' => $name, 'user_id' => $nullableId, 'is_teaching_eligible' => $active],
            self::Assignments => $year + [
                'year_class_id' => $id, 'section_id' => $id, 'class_subject_id' => $nullableId,
                'staff_id' => $id, 'role' => ['required', Rule::in(['homeroom', 'subject'])], 'starts_on' => $date,
                'ends_on' => ['nullable', 'date_format:Y-m-d'],
            ],
            self::Holidays => $year + ['name' => $name, 'kind' => ['required', Rule::in(['holiday', 'event'])]] + $dates,
            self::GradingScales => $codeName + ['bands' => ['required', 'array', 'list', 'min:1', 'max:20']],
        } + ($this === self::Years ? [] : ['is_active' => $active]);
    }
}
