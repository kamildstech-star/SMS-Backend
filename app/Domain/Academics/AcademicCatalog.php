<?php

namespace App\Domain\Academics;

use App\Domain\Access\AccessAdministration;
use App\Domain\Assessments\AssessmentHistory;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AcademicCatalog
{
    public const VIEW = 'academics.view';

    public const MANAGE = 'academics.manage';

    public const ACTIVATE = 'academics.years.activate';

    public const CLOSE = 'academics.years.close';

    public function __construct(private readonly AccessAdministration $access, private readonly AcademicIntegrity $integrity) {}

    public function authorize(User $actor, string $permission = self::VIEW): void
    {
        abort_unless($actor->allows(self::VIEW) && $actor->allows($permission), 403, 'You do not have access to this academic action.');
        if (in_array($permission, [self::ACTIVATE, self::CLOSE], true)) {
            abort_unless($actor->isSchoolAdmin(), 403, 'Only an authorized School Admin can change the academic year lifecycle.');
        }
    }

    public function currentYear(int $school): ?int
    {
        $id = $this->owned('active_academic_years', $school)->value('year_id');

        return $id === null ? null : (int) $id;
    }

    public function page(User $actor, AcademicResource $resource, array $filters): array
    {
        $this->authorize($actor);
        $school = $actor->school_id;
        $query = $this->owned($resource->table(), $school);
        if (isset($filters['year_id'])) {
            abort_unless($resource->yearScoped(), 422, 'Year filtering is not supported for this catalog.');
            $this->record('academic_years', $school, (int) $filters['year_id']);
            $query->where('year_id', (int) $filters['year_id']);
        }
        AcademicListFilters::apply($query, $resource, $filters);
        if ($resource === AcademicResource::Years) {
            $query->orderByDesc('starts_on');
        }
        $page = $query->orderBy('id')->paginate((int) ($filters['per_page'] ?? 30));
        $current = $resource === AcademicResource::Years ? $this->currentYear($school) : null;
        $bands = $resource === AcademicResource::GradingScales ? $this->bands($school, array_column($page->items(), 'id')) : [];

        return $this->paginator($page, array_map(
            fn (object $row) => $this->project($resource, $row, $current, $bands),
            $page->items()
        ));
    }

    public function accountOptions(User $actor, array $filters): array
    {
        $this->authorize($actor, self::MANAGE);
        $scope = $actor->school_id;
        $staff = isset($filters['staff_id']) ? $this->record('staff', $scope, (int) $filters['staff_id']) : null;
        $query = DB::table('users')->select('id', 'name')->where('school_id', $scope)
            ->where(function (Builder $q) use ($staff) {
                $q->where('is_active', true);
                if ($staff?->user_id !== null) {
                    $q->orWhere('id', $staff->user_id);
                }
            })->whereNotExists(function (Builder $q) use ($staff) {
                $q->selectRaw('1')->from('staff')->whereColumn('staff.user_id', 'users.id')
                    ->whereColumn('staff.school_id', 'users.school_id');
                if ($staff !== null) {
                    $q->where('staff.id', '!=', $staff->id);
                }
            });
        $page = $query->orderBy('name')->orderBy('id')->paginate((int) ($filters['per_page'] ?? 30));

        return $this->paginator($page, array_map(fn (object $user) => ['id' => (int) $user->id, 'name' => $user->name], $page->items()));
    }

    public function show(User $actor, AcademicResource $resource, int $id): array
    {
        $this->authorize($actor);

        return $this->detail($resource, $actor->school_id, $id);
    }

    public function save(User $actor, AcademicResource $resource, ?int $id, array $input): array
    {
        $this->authorize($actor, self::MANAGE);

        return $this->access->write($actor, function (School $school, User $current) use ($resource, $id, $input) {
            $this->authorize($current, self::MANAGE);
            $table = $resource->table();
            $previous = $id === null ? null : $this->record($table, $school->id, $id);
            if ($resource === AcademicResource::Years) {
                abort_if($previous?->status === 'closed', 409, 'Closed academic years are read-only.');
            } elseif ($resource->yearScoped() && $previous !== null) {
                $year = $this->record('academic_years', $school->id, $previous->year_id);
                abort_if($year->status === 'closed', 409, 'The selected academic year is closed.');
            }
            if ($resource === AcademicResource::GradingScales && $previous !== null && array_diff(array_keys($input), ['is_active']) !== []) {
                throw ValidationException::withMessages(['bands' => 'Create a new version to change the grade scale or its bands.']);
            }
            $changes = $resource->writeInput($input, $previous);
            $before = $previous !== null ? $resource->project($previous) : $resource->defaults();
            foreach ($resource->immutable() as $field) {
                if ($previous !== null && array_key_exists($field, $changes) && $changes[$field] !== $before[$field]) {
                    throw ValidationException::withMessages([$field => 'This identity field cannot be changed. Configure a new record instead.']);
                }
            }
            $merged = array_replace($before, $changes);
            $this->integrity->check($resource, $school->id, $merged, $previous);
            $now = now();
            if ($previous === null) {
                $values = Arr::except($merged, ['bands']);
                if ($resource === AcademicResource::GradingScales) {
                    $values['version'] = 1 + (int) $this->owned($table, $school->id)->where('code', $merged['code'])->max('version');
                }
                $id = DB::table($table)->insertGetId($values + ['school_id' => $school->id, 'created_at' => $now, 'updated_at' => $now]);
                if ($resource === AcademicResource::GradingScales) {
                    $bands = $this->integrity->gradeBands($merged['bands']);
                    DB::table('grading_bands')->insert(array_map(fn (array $band) => $band + [
                        'school_id' => $school->id, 'grading_scale_id' => $id, 'created_at' => $now, 'updated_at' => $now,
                    ], $bands));
                }
                Audit::record($school->id, $current->id, 'academics.created', $table, $id, ['fields' => array_keys($changes)]);
            } else {
                $changes = array_filter($changes, fn ($value, string $key) => $value !== $before[$key], ARRAY_FILTER_USE_BOTH);
                if ($changes !== []) {
                    $currentYear = ($changes['is_active'] ?? true) === false
                        && in_array($resource, [AcademicResource::Terms, AcademicResource::Sections], true)
                        ? $this->currentYear($school->id) : null;
                    // Only guard loss of a currently usable prerequisite. A legacy incomplete
                    // year can still be repaired without editing unrelated records or cascading.
                    $protected = $currentYear !== null && $merged['year_id'] === $currentYear
                        && $this->yearHasActivePrerequisite($resource, $school->id, $currentYear);
                    $this->owned($table, $school->id)->where('id', $id)->update($changes + ['updated_at' => $now]);
                    if ($protected) {
                        abort_unless($this->yearHasActivePrerequisite($resource, $school->id, $currentYear), 409,
                            'Keep an active term and class section in the current year. Configure a replacement first.');
                    }
                    Audit::record($school->id, $current->id, 'academics.updated', $table, $id, ['fields' => array_keys($changes)]);
                }
            }

            return $this->detail($resource, $school->id, $id);
        });
    }

    public function activate(User $actor, int $id, ?int $expectedCurrent): array
    {
        $this->authorize($actor, self::ACTIVATE);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $expectedCurrent) {
            $this->authorize($current, self::ACTIVATE);
            $target = $this->record('academic_years', $school->id, $id);
            abort_if($target->status === 'closed', 409, 'A closed academic year cannot become current.');
            $previousId = $this->currentYear($school->id);
            abort_unless($previousId === $id || $previousId === $expectedCurrent, 409,
                'The current academic year changed. Reload and review the new year before confirming.');

            // An explicit school configuration prerequisite, not a change in enrollment or business state.
            abort_unless($this->integrity->yearReady($school->id, $id), 409, 'Set up an active term and class section before activating this year.');
            if ($previousId === $id) {
                return $this->project(AcademicResource::Years, $target, $id);
            }

            $now = now();
            if ($previousId === null) {
                DB::table('active_academic_years')->insert([
                    'school_id' => $school->id, 'year_id' => $id, 'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $this->owned('active_academic_years', $school->id)->update(['year_id' => $id, 'updated_at' => $now]);
            }
            if ($target->status === 'planned') {
                $this->owned('academic_years', $school->id)->where('id', $id)->update(['status' => 'open', 'updated_at' => $now]);
            }
            Audit::record($school->id, $current->id, 'academics.year_activated', 'academic_years', $id, ['previous_year_id' => $previousId]);

            return $this->detail(AcademicResource::Years, $school->id, $id);
        });
    }

    public function close(User $actor, int $id): array
    {
        $this->authorize($actor, self::CLOSE);

        return $this->access->write($actor, function (School $school, User $current) use ($id) {
            $this->authorize($current, self::CLOSE);
            $year = $this->record('academic_years', $school->id, $id);
            abort_if($this->currentYear($school->id) === $id, 409, 'Activate an eligible replacement year before closing the current year.');
            if ($year->status !== 'closed') {
                abort_unless($year->status === 'open', 409, 'Only an open academic year can be closed.');
                abort_if(AssessmentHistory::hasInProgressExams($school->id, $id), 409,
                    'Complete and publish exams with recorded marks or pending review before closing this academic year.');
                $this->owned('academic_years', $school->id)->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
                Audit::record($school->id, $current->id, 'academics.year_closed', 'academic_years', $id);
            }

            return $this->detail(AcademicResource::Years, $school->id, $id);
        });
    }

    private function yearHasActivePrerequisite(AcademicResource $resource, int $school, int $year): bool
    {
        return $resource === AcademicResource::Terms
            ? $this->integrity->yearHasActiveTerm($school, $year)
            : $this->integrity->yearHasActiveSection($school, $year);
    }

    private function detail(AcademicResource $resource, int $school, int $id): array
    {
        $row = $this->record($resource->table(), $school, $id);
        $current = $resource === AcademicResource::Years ? $this->currentYear($school) : null;
        $bands = $resource === AcademicResource::GradingScales ? $this->bands($school, [$id]) : [];

        return $this->project($resource, $row, $current, $bands);
    }

    private function bands(int $school, array $ids): array
    {
        return $this->owned('grading_bands', $school)->whereIn('grading_scale_id', $ids)->orderBy('position')->get()
            ->groupBy('grading_scale_id')->map(fn ($bands) => $bands->map(fn (object $band) => [
                'name' => $band->name,
                'min_score' => number_format((float) $band->min_score, 2, '.', ''),
                'max_score' => number_format((float) $band->max_score, 2, '.', ''),
            ])->all())->all();
    }

    private function project(AcademicResource $resource, object $row, ?int $current, array $bands = []): array
    {
        return $resource->project($row) + match ($resource) {
            AcademicResource::Years => ['status' => $row->status, 'is_current' => $current === (int) $row->id],
            AcademicResource::GradingScales => ['version' => (int) $row->version, 'bands' => $bands[$row->id] ?? []],
            default => [],
        };
    }

    private function record(string $table, int $school, int $id): object
    {
        $record = $this->owned($table, $school)->where('id', $id)->first();
        abort_if($record === null, 404, 'Academic record not found.');

        return $record;
    }

    private function owned(string $table, int $school): Builder
    {
        return DB::table($table)->where('school_id', $school);
    }

    private function paginator(LengthAwarePaginator $page, array $items): array
    {
        return [
            'data' => $items,
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ];
    }
}
