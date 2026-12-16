<?php

namespace App\Domain\Academics;

use App\Domain\Assessments\AssessmentHistory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcademicIntegrity
{
    public function check(AcademicResource $resource, int $school, array $row, ?object $previous): void
    {
        $id = $previous->id ?? null;
        $fingerprint = $resource->uniqueFields();
        if ($fingerprint !== []) {
            $query = $this->owned($resource->table(), $school)->when($id, fn (Builder $q) => $q->where('id', '!=', $id));
            foreach ($fingerprint as $key) {
                $query->where($key, $row[$key]);
            }
            $this->require(! $query->exists(), end($fingerprint), 'This record already exists in the selected scope.');
        }

        $year = $resource->yearScoped() ? $this->reference('academic_years', $school, 'year_id', $row['year_id']) : null;
        if ($year !== null) {
            abort_if($year->status === 'closed', 409, 'The selected academic year is closed.');
        }
        if (isset($row['starts_on'])) {
            $this->require($row['starts_on'] >= '1900-01-01', 'starts_on', 'Enter a start date in 1900 or later.');
            $this->require($row['ends_on'] === null || $row['starts_on'] < $row['ends_on'], 'ends_on', 'The end date must be later than the start date.');
            if ($year !== null) {
                $this->require($row['starts_on'] >= $year->starts_on && $row['starts_on'] < $year->ends_on,
                    'starts_on', 'The start date must fall within the selected year.');
                $this->require($row['ends_on'] === null || $row['ends_on'] <= $year->ends_on,
                    'ends_on', 'The end date cannot go beyond the selected year.');
            }
        }

        if ($resource === AcademicResource::Years) {
            $overlaps = $this->overlap($this->owned('academic_years', $school), $row['starts_on'], $row['ends_on'], $id);
            $this->require(! $overlaps, 'starts_on', 'Academic years cannot overlap.');
            if ($id !== null && ($row['starts_on'] !== $previous->starts_on || $row['ends_on'] !== $previous->ends_on)) {
                foreach (['academic_terms', 'school_holidays', 'teacher_assignments', 'enrollments', 'enrollment_placements'] as $table) {
                    $outside = $this->owned($table, $school)->where('year_id', $id)->where(function (Builder $q) use ($row) {
                        $q->where('starts_on', '<', $row['starts_on'])
                            ->orWhere('starts_on', '>=', $row['ends_on'])
                            ->orWhere('ends_on', '>', $row['ends_on']);
                    })->exists();
                    $this->require(! $outside, 'ends_on', 'The year cannot exclude dates already assigned to this year.');
                }
                $attendanceOutside = $this->owned('attendance_sessions', $school)->where('year_id', $id)
                    ->where(fn (Builder $q) => $q->where('attendance_date', '<', $row['starts_on'])
                        ->orWhere('attendance_date', '>=', $row['ends_on']))->exists();
                $leaveOutside = $this->owned('student_leave_requests', $school)->where('year_id', $id)->where('status', 'approved')
                    ->where(fn (Builder $q) => $q->where('starts_on', '<', $row['starts_on'])
                        ->orWhere('ends_on', '>=', $row['ends_on']))->exists();
                $this->require(! $attendanceOutside && ! $leaveOutside, 'ends_on',
                    'The year cannot exclude an attendance register or approved student leave.');
                $this->require(! AssessmentHistory::outsidePeriod($school, 'year_id', $id, $row['starts_on'], $row['ends_on']),
                    'ends_on', 'The year cannot exclude a scheduled assessment or its roster date.');
            }
        }
        if ($resource === AcademicResource::Terms && $id !== null
            && ($row['starts_on'] !== $previous->starts_on || $row['ends_on'] !== $previous->ends_on)) {
            $this->require(! AssessmentHistory::outsidePeriod($school, 'term_id', $id, $row['starts_on'], $row['ends_on']),
                'ends_on', 'The term cannot exclude a scheduled assessment or its roster date.');
        }
        if ($resource === AcademicResource::Terms && $row['is_active']) {
            $scope = $this->owned('academic_terms', $school)->where('year_id', $row['year_id'])->where('is_active', true);
            $this->require(! $this->overlap($scope, $row['starts_on'], $row['ends_on'], $id),
                'starts_on', 'Active terms in the same year cannot overlap.');
        }

        if (isset($row['year_class_id'])) {
            $class = $this->reference('year_classes', $school, 'year_class_id', $row['year_class_id'], ['year_id' => $row['year_id']]);
            if ($row['is_active']) {
                $catalogClass = $this->reference('classes', $school, 'year_class_id', $class->class_id);
                $this->require($class->is_active && $catalogClass->is_active, 'year_class_id', 'Choose an active class for this year.');
            }
        }
        if ($resource === AcademicResource::YearClasses) {
            $class = $this->reference('classes', $school, 'class_id', $row['class_id']);
            $this->require(! $row['is_active'] || $class->is_active, 'class_id', 'Choose an active class.');
            if ($row['grading_scale_id'] !== null) {
                $scale = $this->reference('grading_scales', $school, 'grading_scale_id', $row['grading_scale_id']);
                $unchanged = $previous !== null && (int) $previous->grading_scale_id === $row['grading_scale_id'];
                $this->require($scale->is_active || $unchanged, 'grading_scale_id', 'Choose an active grading scale version.');
            }
        }

        if ($resource === AcademicResource::ClassSubjects) {
            $subject = $this->reference('subjects', $school, 'subject_id', $row['subject_id']);
            $this->require(! $row['is_active'] || $subject->is_active, 'subject_id', 'Choose an active subject.');
        }

        if ($resource === AcademicResource::Staff && $row['user_id'] !== null) {
            $user = $this->reference('users', $school, 'user_id', $row['user_id']);
            $unchanged = $previous !== null && (int) $previous->user_id === $row['user_id'];
            $this->require($user->is_active || $unchanged, 'user_id', 'Only an active account can be newly linked.');
            $existingLink = $this->owned('staff', $school)->where('user_id', $row['user_id'])
                ->when($id, fn (Builder $q) => $q->where('id', '!=', $id))->exists();
            $this->require(! $existingLink, 'user_id', 'This account is already linked to a staff record.');
        }

        if ($resource === AcademicResource::Assignments) {
            $this->assignment($school, $row, $year, $id);
        }

        if ($previous !== null && isset($row['is_active']) && $previous->is_active
            && (! $row['is_active'] || ($resource === AcademicResource::Staff
                && $previous->is_teaching_eligible && ! $row['is_teaching_eligible']))) {
            $this->guardActiveDependents($resource, $school, $id);
        }

        if (in_array($resource, [AcademicResource::Classes, AcademicResource::Subjects], true) && $previous !== null
            && ($row['code'] !== $previous->code || $row['name'] !== $previous->name)) {
            $isClass = $resource === AcademicResource::Classes;
            $referenced = $this->owned($isClass ? 'year_classes' : 'class_subjects', $school)
                ->where($isClass ? 'class_id' : 'subject_id', $id)->exists();
            abort_if($referenced, 409, 'A referenced catalog code and name are retained for academic history.');
        }
    }

    public function yearReady(int $school, int $year): bool
    {
        return $this->yearHasActiveTerm($school, $year) && $this->yearHasActiveSection($school, $year);
    }

    public function yearHasActiveTerm(int $school, int $year): bool
    {
        return $this->owned('academic_terms', $school)->where('year_id', $year)->where('is_active', true)->exists();
    }

    public function yearHasActiveSection(int $school, int $year): bool
    {
        return DB::table('sections')
            ->join('year_classes', 'year_classes.id', '=', 'sections.year_class_id')
            ->join('classes', 'classes.id', '=', 'year_classes.class_id')
            ->where('sections.school_id', $school)->where('sections.year_id', $year)
            ->where('sections.is_active', true)->where('year_classes.is_active', true)->where('classes.is_active', true)->exists();
    }

    private function guardActiveDependents(AcademicResource $resource, int $school, int $id): void
    {
        $dependencies = match ($resource) {
            AcademicResource::Classes => [['year_classes', 'class_id', 'class offerings']],
            AcademicResource::Subjects => [['class_subjects', 'subject_id', 'class subjects']],
            AcademicResource::YearClasses => [
                ['sections', 'year_class_id', 'sections'],
                ['class_subjects', 'year_class_id', 'class subjects'],
                ['teacher_assignments', 'year_class_id', 'teacher assignments'],
            ],
            AcademicResource::Sections => [['teacher_assignments', 'section_id', 'teacher assignments']],
            AcademicResource::ClassSubjects => [['teacher_assignments', 'class_subject_id', 'teacher assignments']],
            AcademicResource::Staff => [['teacher_assignments', 'staff_id', 'teacher assignments']],
            default => [],
        };

        foreach ($dependencies as [$table, $foreign, $name]) {
            $used = $this->owned($table, $school)->where($foreign, $id)->where('is_active', true)
                ->whereExists(function (Builder $query) use ($table) {
                    $query->selectRaw('1')->from('academic_years')
                        ->whereColumn('academic_years.school_id', "{$table}.school_id")
                        ->whereColumn('academic_years.id', "{$table}.year_id")
                        ->whereIn('academic_years.status', ['planned', 'open']);
                })->exists();
            abort_if($used, 409, "Deactivate or replace the active {$name} in non-closed years first.");
        }
    }

    public function gradeBands(array $input): array
    {
        $expected = 0;
        $bands = [];
        foreach ($input as $index => $band) {
            $min = $this->score($band['min_score']);
            $max = $this->score($band['max_score']);
            $this->require($min === $expected, "bands.{$index}.min_score", sprintf('The lower bound must be %.2f.', $expected / 100));
            $this->require($max > $min && $max <= 10000, "bands.{$index}.max_score", 'Enter a higher upper bound no greater than 100.');
            $bands[] = ['position' => $index + 1, 'name' => $band['name'],
                'min_score' => $this->decimal($min), 'max_score' => $this->decimal($max)];
            $expected = $max;
        }
        $this->require($expected === 10000, 'bands', 'Bands must cover all scores from 0 to 100.');

        return $bands;
    }

    private function assignment(int $school, array $row, object $year, ?int $id): void
    {
        $sectionScope = ['year_id' => $row['year_id'], 'year_class_id' => $row['year_class_id']];
        $section = $this->reference('sections', $school, 'section_id', $row['section_id'], $sectionScope);
        $this->require(! $row['is_active'] || $section->is_active, 'section_id', 'Choose an active section.');
        $staff = $this->reference('staff', $school, 'staff_id', $row['staff_id']);
        $this->require(! $row['is_active'] || ($staff->is_active && $staff->is_teaching_eligible), 'staff_id', 'Choose active staff who can teach.');
        $this->require(($row['role'] === 'subject') === ($row['class_subject_id'] !== null), 'class_subject_id',
            'A subject teacher needs a class subject; a homeroom teacher does not.');
        if ($row['class_subject_id'] !== null) {
            $link = $this->reference('class_subjects', $school, 'class_subject_id', $row['class_subject_id'], $sectionScope);
            if ($row['is_active']) {
                $subject = $this->reference('subjects', $school, 'class_subject_id', $link->subject_id);
                $this->require($link->is_active && $subject->is_active, 'class_subject_id', 'Choose an active class subject.');
            }
        }
        if ($row['is_active']) {
            $scope = $this->owned('teacher_assignments', $school)->where('section_id', $row['section_id'])
                ->where('staff_id', $row['staff_id'])->where('class_subject_id', $row['class_subject_id'])->where('is_active', true);
            $this->require(! $this->overlap($scope, $row['starts_on'], $row['ends_on'] ?? $year->ends_on, $id),
                'starts_on', 'This staff member already has an overlapping assignment in this section and role.');
        }
    }

    private function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function score(int|float|string $score): int
    {
        $pieces = explode('.', (string) $score, 2);

        return (int) $pieces[0] * 100 + (int) str_pad($pieces[1] ?? '', 2, '0');
    }

    private function reference(string $table, int $school, string $field, int $id, array $within = []): object
    {
        $result = $this->owned($table, $school)->where('id', $id)->where($within)->first();
        $this->require($result !== null, $field, 'Choose a record from the selected school and academic scope.');

        return $result;
    }

    private function overlap(Builder $query, string $start, string $end, ?int $except): bool
    {
        return $query->when($except, fn (Builder $q) => $q->where('id', '!=', $except))
            ->where('starts_on', '<', $end)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $start))->exists();
    }

    private function owned(string $table, int $school): Builder
    {
        return DB::table($table)->where('school_id', $school);
    }

    private function require(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
