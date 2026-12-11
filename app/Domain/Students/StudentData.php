<?php

namespace App\Domain\Students;

use App\Models\School;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class StudentData
{
    public static function scoped(string $table, int $school): Builder
    {
        return DB::table($table)->where($table.'.school_id', $school);
    }

    public static function find(string $table, int $school, int $id): object
    {
        $row = self::scoped($table, $school)->where($table.'.id', $id)->first();
        abort_if($row === null, 404, 'Record not found in this school.');

        return $row;
    }

    public static function require(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    public static function validate(array $data, array $rules, bool $partial = false): array
    {
        foreach (array_diff(array_keys($data), array_keys($rules)) as $field) {
            throw ValidationException::withMessages([$field => 'This field is not supported.']);
        }
        if ($partial) {
            $rules = array_map(static fn ($rule) => ['sometimes', ...$rule], $rules);
        }

        $validated = Validator::make($data, $rules)->validate();
        foreach ($validated as $key => &$value) {
            if ($value !== null && (str_ends_with($key, '_id') || $key === 'expected_version')) {
                $value = (int) $value;
            }
            if ($value !== null && ($key === 'is_primary' || $key === 'can_pick_up')) {
                $value = (bool) $value;
            }
        }
        unset($value);

        return $validated;
    }

    public static function id(): array
    {
        return ['required', 'integer', 'min:1'];
    }

    public static function phone(bool $required = false): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:32', 'regex:/\A(?=(?:\D*\d){5})\+?[0-9][0-9 ().-]*[0-9]\z/D'];
    }

    public static function date(): array
    {
        return ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01'];
    }

    public static function placementRules(): array
    {
        return ['year_id' => self::id(), 'year_class_id' => self::id(), 'section_id' => self::id(), 'starts_on' => self::date()];
    }

    public static function profileRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'date_of_birth' => self::date(),
            'contact_phone' => self::phone(),
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public static function today(School $school): string
    {
        return today($school->settings()->value('timezone') ?? 'Asia/Karachi')->toDateString();
    }

    public static function identity(School $school, array $input, ?int $except = null): string
    {
        $simple = mb_strtolower(Str::squish($input['name']));
        self::require($simple !== '', 'name', 'Enter a student name.');
        self::require($input['date_of_birth'] < self::today($school), 'date_of_birth', 'Date of birth must be before today.');
        $key = hash('sha256', $simple.'|'.$input['date_of_birth']);
        $match = self::scoped('students', $school->id)->where('identity_fingerprint', $key)
            ->when($except !== null, fn (Builder $q) => $q->where('id', '!=', $except))->exists();
        self::require(! $match, 'name', 'A student with this exact name and birth date already exists. Review the record and use existing-student enrollment if appropriate.');

        return $key;
    }

    public static function target(School $school, array $placement, ?int $ignorePlacement = null, bool $checkCapacity = true): object
    {
        $year = self::scoped('academic_years', $school->id)->where('id', $placement['year_id'])->first();
        self::require($year !== null, 'year_id', 'Select an academic year from this school.');
        abort_if($year->status === 'closed', 409, 'This academic year is closed and read-only.');
        self::require($placement['starts_on'] >= $year->starts_on && $placement['starts_on'] < $year->ends_on,
            'starts_on', 'The effective date must be within this academic year.');

        $section = self::scoped('sections', $school->id)
            ->join('year_classes', 'year_classes.id', '=', 'sections.year_class_id')
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->where('sections.year_id', $placement['year_id'])
            ->where('sections.year_class_id', $placement['year_class_id'])
            ->where('sections.id', $placement['section_id'])
            ->where('sections.is_active', true)->where('year_classes.is_active', true)->where('classes.is_active', true)
            ->select('sections.*')->first();
        self::require($section !== null, 'section_id', 'Select an active section in the selected class and year.');
        if ($checkCapacity && $section->capacity !== null) {
            // A candidate occupies the remainder of the year. Check the peak, not just headcount today.
            $intervals = self::scoped('enrollment_placements', $school->id)
                ->where('year_id', $year->id)->where('section_id', $section->id)
                ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $placement['starts_on']))
                ->when($ignorePlacement !== null, fn (Builder $q) => $q->where('id', '!=', $ignorePlacement))
                ->get(['starts_on', 'ends_on']);
            $events = [];
            foreach ($intervals as $interval) {
                $start = max($interval->starts_on, $placement['starts_on']);
                $end = $interval->ends_on ?? $year->ends_on;
                if ($end > $start) {
                    $events[$start] = ($events[$start] ?? 0) + 1;
                    $events[$end] = ($events[$end] ?? 0) - 1;
                }
            }
            ksort($events);
            $active = 0;
            foreach ($events as $delta) {
                $active += $delta;
                self::require($active < $section->capacity, 'section_id', 'This section has reached its configured capacity during this placement.');
            }
        }

        return $year;
    }

    public static function insert(string $table, int $school, array $fields): int
    {
        return DB::table($table)->insertGetId($fields + ['school_id' => $school, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function update(string $table, int $school, int $id, array $fields): void
    {
        self::scoped($table, $school)->where('id', $id)->update($fields + ['updated_at' => now()]);
    }

    public static function reference(School $school, string $sequence, string $prefix): string
    {
        // All callers run inside the school write lock.
        $row = self::scoped('school_sequences', $school->id)->where('sequence_type', $sequence);
        $issued = (int) $row->value('last_value');
        $next = $issued + 1;
        if ($issued === 0) {
            DB::table('school_sequences')->insert(['school_id' => $school->id, 'sequence_type' => $sequence, 'last_value' => $next]);
        } else {
            $row->update(['last_value' => $next]);
        }

        return $prefix.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
    }

    public static function search(Builder $query, array $columns, ?string $needle): void
    {
        if ($needle === null || $needle === '') {
            return;
        }
        $literal = '%'.strtr($needle, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->where(function (Builder $nested) use ($columns, $literal): void {
            foreach ($columns as $column) {
                $nested->orWhereRaw($column." LIKE ? ESCAPE '!'", [$literal]);
            }
        });
    }

    public static function page(Builder $query, array $filter, callable $project): array
    {
        $page = $query->paginate((int) ($filter['per_page'] ?? 25), page: (int) ($filter['page'] ?? 1));

        return [
            'data' => $project($page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ];
    }

    public static function fields(object $row, array $fields): array
    {
        $data = array_intersect_key((array) $row, array_flip($fields));
        foreach ($data as $key => &$value) {
            if ($value !== null && ($key === 'id' || str_ends_with($key, '_id') || $key === 'version')) {
                $value = (int) $value;
            }
            if ($key === 'is_primary' || $key === 'can_pick_up') {
                $value = (bool) $value;
            }
        }
        unset($value);

        return $data;
    }
}
