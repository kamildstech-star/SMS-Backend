<?php

namespace App\Domain\Payroll;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final class PayrollCatalog
{
    public function __construct(private readonly AccessAdministration $writes) {}

    public function options(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::VIEW);
        $data = StudentData::validate($input, ['q' => ['nullable', 'string', 'max:160']]);
        $query = StudentData::scoped('staff', $actor->school_id);
        StudentData::search($query, ['staff.name', 'staff.employee_no'], $data['q'] ?? null);
        $staff = $query->orderByDesc('is_active')->orderBy('name')->orderBy('id')->limit(101)
            ->get(['id', 'name', 'employee_no', 'is_active']);

        return [
            'currency' => 'PKR',
            'school_date' => StudentData::today($actor->school),
            'staff' => $staff->take(100)->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'employee_no' => $row->employee_no,
                'is_active' => (bool) $row->is_active,
            ])->values()->all(),
            'staff_truncated' => $staff->count() > 100,
        ];
    }

    public function components(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::VIEW);
        $filter = StudentData::validate($input, PayrollAccess::paging() + ['active' => ['sometimes', 'boolean']]);
        $query = StudentData::scoped('payroll_components', $actor->school_id)
            ->when(array_key_exists('active', $filter), fn (Builder $q) => $q->where('is_active', (bool) $filter['active']))
            ->orderBy('code')->orderBy('id');

        return StudentData::page($query, $filter, static fn (array $rows) => array_map(self::component(...), $rows));
    }

    public function saveComponent(User $actor, ?int $id, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::CONFIGURE);
        $rules = ['name' => ['required', 'string', 'max:100'], 'is_active' => ['sometimes', 'boolean']];
        if ($id === null) {
            $rules += ['code' => ['required', 'string', 'regex:/\\A[A-Za-z0-9][A-Za-z0-9_-]{0,23}\\z/D'], 'kind' => ['required', 'in:allowance,deduction']];
        }
        $data = StudentData::validate($input, $rules, $id !== null);
        if (isset($data['name'])) {
            $data['name'] = Str::squish($data['name']);
            StudentData::require($data['name'] !== '', 'name', 'Enter a component name.');
        }
        if (isset($data['is_active'])) {
            $data['is_active'] = (bool) $data['is_active'];
        }

        return $this->writes->write($actor, function (School $school, User $current) use ($data, $id): array {
            PayrollAccess::require($current, PayrollAccess::CONFIGURE);
            if ($id !== null) {
                StudentData::find('payroll_components', $school->id, $id);
                if ($data !== []) {
                    StudentData::update('payroll_components', $school->id, $id, $data);
                    Audit::record($school->id, $current->id, 'payroll.component_updated', 'payroll_component', $id, ['fields' => array_keys($data)]);
                }
            } else {
                $normalized = array_replace($data, ['code' => strtoupper($data['code'])]);
                StudentData::require(! StudentData::scoped('payroll_components', $school->id)->where('code', $normalized['code'])->exists(),
                    'code', 'A component with this code already exists.');
                $id = StudentData::insert('payroll_components', $school->id, $normalized);
                Audit::record($school->id, $current->id, 'payroll.component_created', 'payroll_component', $id);
            }

            return self::component(StudentData::find('payroll_components', $school->id, $id));
        });
    }

    public function structures(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::VIEW);
        $filter = StudentData::validate($input, PayrollAccess::paging() + ['staff_id' => ['sometimes', 'integer', 'min:1']]);
        if (isset($filter['staff_id'])) {
            StudentData::find('staff', $actor->school_id, $filter['staff_id']);
        }

        $query = StudentData::scoped('payroll_structures', $actor->school_id)
            ->when(isset($filter['staff_id']), fn (Builder $q) => $q->where('staff_id', $filter['staff_id']))
            ->orderByDesc('starts_on')->orderByDesc('version')->orderByDesc('id');

        return StudentData::page($query, $filter, function (array $rows) use ($actor): array {
            $items = StudentData::scoped('payroll_structure_items', $actor->school_id)
                ->whereIn('structure_id', array_map(fn ($row) => $row->id, $rows))->orderBy('component_id')->get()->groupBy('structure_id');

            return array_map(fn ($row) => self::structure($row, ($items->get($row->id) ?? collect())->map(self::item(...))->values()->all()), $rows);
        });
    }

    /** @return array{data: array, created: bool} */
    public function storeStructure(User $actor, array $input): array
    {
        PayrollAccess::require($actor, PayrollAccess::CONFIGURE);
        $data = StudentData::validate($input, [
            'staff_id' => StudentData::id(),
            'starts_on' => StudentData::date(),
            'base_paisa' => ['required'],
            'items' => ['present', 'array', 'max:30'],
            'items.*' => ['required', 'array:component_id,amount_paisa'],
            'items.*.component_id' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.amount_paisa' => ['required'],
            'expected_structure_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        StudentData::require(substr($data['starts_on'], 8) === '01', 'starts_on', 'Choose the first day of a payroll month.');
        StudentData::require(array_is_list($data['items']), 'items', 'Send a list of salary components.');
        PayrollAccess::amount($data['base_paisa'], 'base_paisa', 1);
        $amounts = [];
        foreach ($data['items'] as $i => $item) {
            $key = (int) $item['component_id'];
            StudentData::require(! isset($amounts[$key]), "items.{$i}.component_id", 'Choose each component only once.');
            PayrollAccess::amount($item['amount_paisa'], "items.{$i}.amount_paisa", 1);
            $amounts[$key] = $item['amount_paisa'];
        }
        ksort($amounts);

        return $this->writes->write($actor, function (School $school, User $current) use ($data, $amounts): array {
            PayrollAccess::require($current, PayrollAccess::CONFIGURE);
            $staff = StudentData::find('staff', $school->id, $data['staff_id']);
            PayrollAccess::requireDifferentStaff($current, $staff);
            $latest = StudentData::scoped('payroll_structures', $school->id)->where('staff_id', $staff->id)
                ->where('starts_on', $data['starts_on'])->orderByDesc('version')->first();
            if ($latest !== null) {
                $previousItems = self::structureItems($school->id, $latest->id);
                $previousAmounts = array_column($previousItems, 'amount_paisa', 'component_id');
                if ((int) $latest->base_paisa === $data['base_paisa'] && $previousAmounts === $amounts) {
                    return ['data' => self::structure($latest, $previousItems), 'created' => false];
                }
            }
            abort_if($latest !== null && ($data['expected_structure_id'] ?? null) !== (int) $latest->id,
                409, 'This salary structure already exists or changed. Reload it and explicitly adopt a new revision.');
            abort_if($latest === null && isset($data['expected_structure_id']), 409, 'The expected salary structure no longer matches this period.');
            StudentData::require((bool) $staff->is_active, 'staff_id', 'Choose an active staff member.');
            $components = StudentData::scoped('payroll_components', $school->id)->where('is_active', true)
                ->whereIn('id', array_keys($amounts))->orderBy('id')->get();
            StudentData::require($components->count() === count($amounts), 'items', 'Choose active salary components from this school.');
            $items = $components->map(fn ($c) => ['component_id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name,
                'kind' => $c->kind, 'amount_paisa' => $amounts[$c->id]])->all();
            self::totals($data['base_paisa'], $items);
            $id = StudentData::insert('payroll_structures', $school->id, [
                'staff_id' => $staff->id, 'created_by' => $current->id, 'starts_on' => $data['starts_on'],
                'base_paisa' => $data['base_paisa'], 'version' => $latest === null ? 1 : $latest->version + 1,
            ]);
            foreach ($items as $item) {
                StudentData::insert('payroll_structure_items', $school->id, $item + ['structure_id' => $id]);
            }
            Audit::record($school->id, $current->id, 'payroll.structure_created', 'payroll_structure', $id, ['supersedes_id' => $latest?->id]);

            return ['data' => self::structure(StudentData::find('payroll_structures', $school->id, $id), $items), 'created' => true];
        });
    }

    public static function effective(int $school, int $staff, string $month): object
    {
        $row = StudentData::scoped('payroll_structures', $school)->where('staff_id', $staff)
            ->where('starts_on', '<=', $month.'-01')->orderByDesc('starts_on')->orderByDesc('version')->first();
        StudentData::require($row !== null, 'staff_id', 'No salary structure is effective for this staff member and month.');

        return $row;
    }

    public static function structureItems(int $school, int $structure): array
    {
        return StudentData::scoped('payroll_structure_items', $school)->where('structure_id', $structure)
            ->orderBy('component_id')->get()->map(self::item(...))->all();
    }

    public static function totals(int $base, array $items, bool $allowNoCashDue = false): array
    {
        $allowances = $deductions = 0;
        foreach ($items as $item) {
            if ($item['kind'] === 'allowance') {
                $allowances += $item['amount_paisa'];
            } else {
                $deductions += $item['amount_paisa'];
            }
        }
        $gross = $base + $allowances;
        StudentData::require($gross <= PayrollAccess::MAX_PAISA, 'items', 'Gross salary exceeds the payroll limit.');
        StudentData::require($allowNoCashDue ? $deductions <= $gross : $deductions < $gross, 'items',
            $allowNoCashDue ? 'Deductions cannot exceed gross salary.' : 'Configured deductions must be lower than gross salary.');

        return ['base_paisa' => $base, 'allowances_paisa' => $allowances, 'deductions_paisa' => $deductions, 'net_paisa' => $gross - $deductions];
    }

    private static function component(object $row): array
    {
        return ['id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name,
            'kind' => $row->kind, 'is_active' => (bool) $row->is_active];
    }

    private static function structure(object $row, array $items): array
    {
        return ['id' => (int) $row->id, 'staff_id' => (int) $row->staff_id, 'starts_on' => $row->starts_on,
            'base_paisa' => (int) $row->base_paisa, 'version' => (int) $row->version, 'items' => $items];
    }

    private static function item(object $row): array
    {
        return ['component_id' => (int) $row->component_id, 'code' => $row->code,
            'name' => $row->name, 'kind' => $row->kind, 'amount_paisa' => (int) $row->amount_paisa];
    }
}
