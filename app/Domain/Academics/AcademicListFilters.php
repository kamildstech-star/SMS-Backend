<?php

namespace App\Domain\Academics;

use Illuminate\Database\Query\Builder;

final class AcademicListFilters
{
    public static function statuses(AcademicResource $resource): array
    {
        return $resource === AcademicResource::Years ? ['planned', 'open', 'closed', 'current'] : ['active', 'inactive'];
    }

    public static function apply(Builder $query, AcademicResource $resource, array $filters): void
    {
        $table = $resource->table();
        $status = $filters['status'] ?? null;
        if ($status !== null) {
            if ($resource !== AcademicResource::Years) {
                $query->where($table.'.is_active', $status === 'active');
            } elseif ($status === 'current') {
                $query->whereExists(fn (Builder $pointer) => $pointer->selectRaw('1')->from('active_academic_years')
                    ->whereColumn('active_academic_years.school_id', $table.'.school_id')->whereColumn('active_academic_years.year_id', $table.'.id'));
            } else {
                $query->where($table.'.status', $status);
            }
        }

        $needle = trim($filters['q'] ?? '');
        if ($needle === '') {
            return;
        }

        $pattern = '%'.strtr(mb_strtolower($needle), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $query->where(function (Builder $match) use ($resource, $table, $pattern): void {
            $columns = match ($resource) {
                AcademicResource::Staff => ['name', 'employee_no'],
                AcademicResource::Holidays => ['name', 'kind'],
                AcademicResource::Assignments => ['role'],
                AcademicResource::YearClasses, AcademicResource::ClassSubjects => [],
                default => ['name', 'code'],
            };
            self::like($match, $table, $columns, $pattern);
            if ($resource === AcademicResource::YearClasses) {
                self::related($match, $table, 'classes', 'class_id', ['name', 'code'], $pattern);
                self::related($match, $table, 'grading_scales', 'grading_scale_id', ['name', 'code'], $pattern);
            }
            if (in_array($resource, [AcademicResource::Sections, AcademicResource::ClassSubjects, AcademicResource::Assignments], true)) {
                self::related($match, $table, 'year_classes', 'year_class_id', [], $pattern,
                    fn (Builder $offering) => self::related($offering, 'year_classes', 'classes', 'class_id', ['name', 'code'], $pattern));
            }
            if ($resource === AcademicResource::ClassSubjects) {
                self::related($match, $table, 'subjects', 'subject_id', ['name', 'code'], $pattern);
            }
            if ($resource === AcademicResource::Assignments) {
                self::related($match, $table, 'staff', 'staff_id', ['name', 'employee_no'], $pattern);
                self::related($match, $table, 'sections', 'section_id', ['name', 'code'], $pattern);
                self::related($match, $table, 'class_subjects', 'class_subject_id', [], $pattern,
                    fn (Builder $mapping) => self::related($mapping, 'class_subjects', 'subjects', 'subject_id', ['name', 'code'], $pattern));
            }
        });
    }

    private static function like(Builder $query, string $table, array $columns, string $pattern): void
    {
        // Table and column names are internal allowlists. Only a bound pattern reaches SQL.
        foreach ($columns as $column) {
            $query->orWhereRaw("LOWER({$table}.{$column}) LIKE ? ESCAPE '!'", [$pattern]);
        }
    }

    private static function related(Builder $query, string $parent, string $related, string $foreignKey, array $columns, string $pattern, ?callable $extra = null): void
    {
        $query->orWhereExists(function (Builder $subquery) use ($parent, $related, $foreignKey, $columns, $pattern, $extra): void {
            $subquery->selectRaw('1')->from($related)
                ->whereColumn($related.'.school_id', $parent.'.school_id')
                ->whereColumn($related.'.id', $parent.'.'.$foreignKey)
                ->where(function (Builder $match) use ($related, $columns, $pattern, $extra): void {
                    self::like($match, $related, $columns, $pattern);
                    $extra?->__invoke($match);
                });
        });
    }
}
