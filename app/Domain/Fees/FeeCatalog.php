<?php

namespace App\Domain\Fees;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;

final class FeeCatalog
{
    private const HEAD = ['id', 'code', 'name', 'is_active'];

    private const STRUCTURE = ['id', 'year_id', 'year_class_id', 'name', 'starts_on', 'late_fee_paisa', 'created_by'];

    private const ITEM = ['id', 'fee_head_id', 'label', 'amount_paisa', 'position'];

    private const ASSIGNMENT = ['id', 'student_id', 'year_id', 'enrollment_id', 'fee_structure_id', 'starts_on', 'created_by'];

    private const CONCESSION = ['id', 'student_id', 'year_id', 'enrollment_id', 'starts_on', 'ends_on', 'kind', 'amount_paisa', 'reason', 'created_by'];

    public function __construct(private readonly AccessAdministration $access) {}

    public function heads(User $actor, array $filter): array
    {
        FeeBillingData::authorize($actor);
        $query = StudentData::scoped('fee_heads', $actor->school_id)->orderBy('code');
        StudentData::search($query, ['code', 'name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => array_map(
            fn (object $row) => FeeBillingData::project($row, self::HEAD), $rows));
    }

    public function head(User $actor, ?int $id, array $input): array
    {
        FeeBillingData::authorize($actor, 'fees.configure');
        $data = StudentData::validate($input, $id === null ? [
            'code' => ['required', 'string', 'max:32', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/D'],
            'name' => ['required', 'string', 'max:120'],
        ] : ['is_active' => ['required', 'boolean']]);

        return $this->access->write($actor, function (School $school, User $current) use ($id, $data) {
            FeeBillingData::authorize($current, 'fees.configure');
            FeeBillingData::requirePKR($school);
            if ($id === null) {
                $data['code'] = strtoupper($data['code']);
                StudentData::require(! StudentData::scoped('fee_heads', $school->id)->where('code', $data['code'])->exists(),
                    'code', 'A fee head already uses this code.');
                $id = StudentData::insert('fee_heads', $school->id, $data);
                Audit::record($school->id, $current->id, 'fees.head_created', 'fee_heads', $id);
            } else {
                $head = StudentData::find('fee_heads', $school->id, $id);
                if ((bool) $head->is_active !== (bool) $data['is_active']) {
                    StudentData::update('fee_heads', $school->id, $id, ['is_active' => (bool) $data['is_active']]);
                    Audit::record($school->id, $current->id, 'fees.head_availability_changed', 'fee_heads', $id);
                }
            }

            return FeeBillingData::project(StudentData::find('fee_heads', $school->id, $id), self::HEAD);
        });
    }

    public function structures(User $actor, array $filter): array
    {
        FeeBillingData::authorize($actor);
        $query = StudentData::scoped('fee_structures', $actor->school_id)->orderByDesc('starts_on')->orderByDesc('id');
        if (isset($filter['year_id'])) {
            StudentData::find('academic_years', $actor->school_id, $filter['year_id']);
            $query->where('year_id', $filter['year_id']);
        }
        StudentData::search($query, ['name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn (array $rows) => $this->structureRows($actor->school_id, $rows));
    }

    public function structure(User $actor, int $id): array
    {
        FeeBillingData::authorize($actor);

        return $this->structureRows($actor->school_id, [StudentData::find('fee_structures', $actor->school_id, $id)])[0];
    }

    public function createStructure(User $actor, array $input): array
    {
        FeeBillingData::authorize($actor, 'fees.configure');
        $data = StudentData::validate($input, [
            'year_id' => StudentData::id(), 'year_class_id' => StudentData::id(), 'name' => ['required', 'string', 'max:120'],
            'starts_on' => StudentData::date(), 'late_fee_paisa' => ['sometimes', ...FeeBillingData::money()],
            'items' => ['required', 'list', 'min:1', 'max:30'],
            'items.*' => ['required', 'array:fee_head_id,amount_paisa'],
            'items.*.fee_head_id' => [...StudentData::id(), 'distinct'],
            'items.*.amount_paisa' => FeeBillingData::money(1),
        ]);

        return $this->access->write($actor, function (School $school, User $current) use ($data) {
            FeeBillingData::authorize($current, 'fees.configure');
            FeeBillingData::requirePKR($school);
            FeeBillingData::dateWithin($data['starts_on'], FeeBillingData::year($school, $data['year_id'], true), 'starts_on');
            $class = StudentData::scoped('year_classes', $school->id)->where('year_id', $data['year_id'])
                ->where('id', $data['year_class_id'])->first();
            StudentData::require($class !== null, 'year_class_id', 'Choose a class offering in this school and year.');
            StudentData::require(! StudentData::scoped('fee_structures', $school->id)->where('year_class_id', $data['year_class_id'])
                ->where('starts_on', $data['starts_on'])->exists(), 'starts_on', 'This class offering already has a fee plan starting on that date.');
            $items = $data['items'];
            $late = (int) ($data['late_fee_paisa'] ?? 0);
            StudentData::require(array_sum(array_column($items, 'amount_paisa')) + $late <= FeeAccess::MAX_PAISA,
                'items', 'The total of the plan and possible late fee exceeds the supported limit.');
            $heads = StudentData::scoped('fee_heads', $school->id)->whereIn('id', array_column($items, 'fee_head_id'))
                ->where('is_active', true)->pluck('name', 'id');
            StudentData::require($heads->count() === count($items), 'items', 'Choose distinct, active fee heads from this school.');
            unset($data['items'], $data['late_fee_paisa']);
            $id = StudentData::insert('fee_structures', $school->id, $data + ['late_fee_paisa' => $late, 'created_by' => $current->id]);
            foreach ($items as $index => $item) {
                StudentData::insert('fee_structure_items', $school->id, [
                    'fee_structure_id' => $id, 'fee_head_id' => (int) $item['fee_head_id'],
                    'label' => $heads[$item['fee_head_id']], 'amount_paisa' => (int) $item['amount_paisa'], 'position' => $index + 1,
                ]);
            }
            Audit::record($school->id, $current->id, 'fees.structure_created', 'fee_structures', $id,
                ['year_id' => $data['year_id'], 'item_count' => count($items)]);

            return $this->structureRows($school->id, [StudentData::find('fee_structures', $school->id, $id)])[0];
        });
    }

    public function directives(User $actor, array $filter, bool $concession): array
    {
        FeeBillingData::authorize($actor);
        $query = StudentData::scoped($concession ? 'fee_concessions' : 'student_fee_assignments', $actor->school_id)
            ->orderByDesc('starts_on')->orderByDesc('id');
        if (isset($filter['enrollment_id'])) {
            StudentData::find('enrollments', $actor->school_id, $filter['enrollment_id']);
            $query->where('enrollment_id', $filter['enrollment_id']);
        }

        return StudentData::page($query, $filter, fn (array $rows) => array_map(
            fn (object $row) => FeeBillingData::project($row, $concession ? self::CONCESSION : self::ASSIGNMENT), $rows));
    }

    public function directive(User $actor, array $input, bool $concession): array
    {
        FeeBillingData::authorize($actor, 'fees.configure');
        $rules = ['enrollment_id' => StudentData::id(), 'starts_on' => StudentData::date()];
        $rules += $concession ? ['ends_on' => ['nullable', ...array_slice(StudentData::date(), 1)],
            'reason' => ['required', 'string', 'max:500'], 'amount_paisa' => FeeBillingData::money(),
            'kind' => ['sometimes', 'required', 'string', 'in:concession,scholarship'],
        ] : ['fee_structure_id' => StudentData::id()];
        $data = StudentData::validate($input, $rules);

        return $this->access->write($actor, function (School $school, User $current) use ($data, $concession) {
            FeeBillingData::authorize($current, 'fees.configure');
            FeeBillingData::requirePKR($school);
            $enrollment = StudentData::find('enrollments', $school->id, $data['enrollment_id']);
            $year = FeeBillingData::year($school, $enrollment->year_id, true);
            FeeBillingData::dateWithin($data['starts_on'], $year, 'starts_on');
            StudentData::require($data['starts_on'] >= $enrollment->starts_on &&
                ($enrollment->ends_on === null || $data['starts_on'] < $enrollment->ends_on),
                'starts_on', 'Choose a date during this enrollment.');
            $table = $concession ? 'fee_concessions' : 'student_fee_assignments';
            StudentData::require(! StudentData::scoped($table, $school->id)->where('enrollment_id', $enrollment->id)
                ->where('starts_on', $data['starts_on'])->exists(), 'starts_on', 'This enrollment already has a revision on that date.');
            if ($concession) {
                $end = $data['ends_on'] ?? null;
                StudentData::require($end === null || ($end > $data['starts_on'] && $end <= $year->ends_on),
                    'ends_on', 'End date must be after the start and no later than the year end.');
                $data['kind'] ??= 'concession';
            } else {
                $offering = StudentData::scoped('enrollment_placements', $school->id)->where('enrollment_id', $enrollment->id)
                    ->where('starts_on', '<=', $data['starts_on'])
                    ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>', $data['starts_on']))->value('year_class_id');
                $plan = StudentData::scoped('fee_structures', $school->id)->where('id', $data['fee_structure_id'])
                    ->where('year_id', $year->id)->where('year_class_id', $offering)
                    ->where('starts_on', '<=', $data['starts_on'])->exists();
                StudentData::require($plan, 'fee_structure_id', 'Select a plan effective for this enrollment’s class on the selected date.');
            }
            $id = StudentData::insert($table, $school->id, $data + [
                'student_id' => $enrollment->student_id, 'year_id' => $year->id, 'created_by' => $current->id,
            ]);
            Audit::record($school->id, $current->id, $concession ? 'fees.concession_created' : 'fees.assignment_created', $table, $id,
                $concession ? ['kind' => $data['kind']] : []);

            return FeeBillingData::project(StudentData::find($table, $school->id, $id), $concession ? self::CONCESSION : self::ASSIGNMENT);
        });
    }

    private function structureRows(int $school, array $rows): array
    {
        $ids = array_column($rows, 'id');
        $items = StudentData::scoped('fee_structure_items', $school)->whereIn('fee_structure_id', $ids)
            ->orderBy('position')->get()->groupBy('fee_structure_id');

        return array_map(fn (object $row) => FeeBillingData::project($row, self::STRUCTURE) + [
            'items' => $items->get($row->id, collect())->map(fn (object $item) => FeeBillingData::project($item, self::ITEM))->values()->all(),
        ], $rows);
    }
}
