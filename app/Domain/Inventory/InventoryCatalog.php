<?php

namespace App\Domain\Inventory;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class InventoryCatalog
{
    private const TABLES = ['vendors' => InventoryAccess::VENDORS, 'items' => InventoryAccess::ITEMS, 'assets' => InventoryAccess::ASSETS,
        'categories' => InventoryAccess::CATEGORIES];

    public function __construct(private readonly AccessAdministration $writes) {}

    public function records(User $actor, string $resource, array $input): array
    {
        InventoryAccess::check($actor);
        $table = self::TABLES[$resource];
        $states = $resource === 'assets' ? 'available,assigned,maintenance,retired' : 'active,inactive';
        $rules = InventoryAccess::paging() + ['status' => ['sometimes', 'in:'.$states]];
        if ($resource === 'items') {
            $rules['category_id'] = ['sometimes', 'integer', 'min:1'];
        }
        $filter = StudentData::validate($input, $rules);
        $query = $this->filtered($actor->school_id, $resource, $filter)->orderBy("{$table}.name")->orderBy("{$table}.id");

        return StudentData::page($query, $filter, fn ($rows) => array_map(fn ($row) => self::project($resource, $row), $rows));
    }

    /** Live stock position. A summary counts SKUs, not incompatible units. */
    public function stockReport(User $actor, array $input): array
    {
        InventoryAccess::check($actor);
        $filter = StudentData::validate($input, InventoryAccess::paging() + [
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', 'in:active,inactive'],
            'stock_state' => ['sometimes', 'in:out,reorder,adequate'],
        ]);
        $filter += ['status' => 'active'];

        return DB::transaction(function () use ($actor, $filter): array {
            $rows = DB::query()->fromSub($this->filtered($actor->school_id, 'items', $filter), 'positions');
            $counts = (clone $rows)->selectRaw('COUNT(*) AS item_count,
                COALESCE(SUM(CASE WHEN stock = 0 THEN 1 ELSE 0 END), 0) AS out_count,
                COALESCE(SUM(CASE WHEN stock > 0 AND stock <= reorder_level THEN 1 ELSE 0 END), 0) AS reorder_count,
                COALESCE(SUM(CASE WHEN stock > reorder_level THEN 1 ELSE 0 END), 0) AS adequate_count')->first();
            switch ($filter['stock_state'] ?? null) {
                case 'out':
                    $rows->where('stock', 0);
                    break;
                case 'reorder':
                    $rows->where('stock', '>', 0)->whereColumn('stock', '<=', 'reorder_level');
                    break;
                case 'adequate':
                    $rows->whereColumn('stock', '>', 'reorder_level');
                    break;
            }

            return ['summary' => array_map('intval', (array) $counts)] + StudentData::page(
                $rows->orderBy('name')->orderBy('id'), $filter, fn ($items) => array_map(fn ($row) => self::project('items', $row), $items));
        });
    }

    private function filtered(int $school, string $resource, array $filter): Builder
    {
        $table = self::TABLES[$resource];
        $query = $this->query($resource, $school);
        StudentData::search($query, ["{$table}.code", "{$table}.name"], $filter['q'] ?? null);
        if (isset($filter['status'])) {
            $resource === 'assets' ? $query->where("{$table}.status", $filter['status'])
                : $query->where("{$table}.is_active", $filter['status'] === 'active');
        }
        if (isset($filter['category_id'])) {
            StudentData::find(InventoryAccess::CATEGORIES, $school, $filter['category_id']);
            $query->where("{$table}.category_id", $filter['category_id']);
        }

        return $query;
    }

    public function staffOptions(User $actor, array $input): array
    {
        InventoryAccess::check($actor);
        $filter = StudentData::validate($input, InventoryAccess::paging());
        $query = StudentData::scoped('staff', $actor->school_id)->where('is_active', true);
        StudentData::search($query, ['name', 'employee_no'], $filter['q'] ?? null);

        return StudentData::page($query->orderBy('name')->orderBy('id')->select(['id', 'name', 'employee_no']), $filter,
            fn ($rows) => array_map(fn ($row) => StudentData::fields($row, ['id', 'name', 'employee_no']), $rows));
    }

    private function query(string $resource, int $school): Builder
    {
        $table = self::TABLES[$resource];
        $query = StudentData::scoped($table, $school)->select("{$table}.*");
        if (in_array($resource, ['items', 'assets'], true)) {
            $query->leftJoin(InventoryAccess::VENDORS.' as vendor', fn ($join) => $join->on('vendor.school_id', '=', "{$table}.school_id")
                ->on('vendor.id', '=', "{$table}.vendor_id"))->addSelect('vendor.name as vendor_name');
        }
        if ($resource === 'items') {
            $query->leftJoin(InventoryAccess::CATEGORIES.' as classification', fn ($join) => $join->on('classification.school_id', '=', "{$table}.school_id")
                ->on('classification.id', '=', "{$table}.category_id"))->addSelect('classification.name as category_name');
            $query->selectSub(DB::table(InventoryAccess::STOCK.' as movement')->selectRaw('COALESCE(SUM(movement.delta), 0)')
                ->whereColumn('movement.school_id', "{$table}.school_id")->whereColumn('movement.item_id', "{$table}.id"), 'stock');
        }
        if ($resource === 'assets') {
            $query->leftJoin('staff as holder', fn ($join) => $join->on('holder.school_id', '=', "{$table}.school_id")
                ->on('holder.id', '=', "{$table}.staff_id"))->addSelect('holder.name as staff_name');
        }

        return $query;
    }

    public function save(User $actor, string $resource, ?int $id, array $input): array
    {
        InventoryAccess::check($actor, true);
        $table = self::TABLES[$resource];
        $rules = ['code' => ['required', 'string', 'max:40', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D'],
            'name' => ['required', 'string', 'max:160']];
        $active = ['is_active' => ['sometimes', 'boolean']];
        $vendor = ['vendor_id' => ['sometimes', 'nullable', 'integer', 'min:1']];
        $rules += match ($resource) {
            'vendors' => ['email' => ['nullable', 'email:rfc', 'max:254'], 'phone' => StudentData::phone()] + $active,
            'categories' => $active,
            'items' => ['category_id' => ['sometimes', 'nullable', 'integer', 'min:1'], 'unit' => ['required', 'string', 'max:24'], 'reorder_level' => ['sometimes', 'integer', 'between:0,1000000']] + $vendor + $active,
            'assets' => ['serial_number' => ['nullable', 'string', 'max:100']] + $vendor,
        };
        $version = null;
        if ($id !== null) {
            // expected_version is mandatory separately; remaining editable fields are optional.
            $version = StudentData::validate(['expected_version' => $input['expected_version'] ?? null],
                ['expected_version' => ['required', 'integer', 'min:1']])['expected_version'];
            unset($input['expected_version']);
        }
        $data = StudentData::validate($input, $rules, $id !== null);
        if (isset($data['code'])) {
            $data['code'] = strtoupper($data['code']);
        }
        foreach (['name', 'unit'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = trim($data[$field]);
                StudentData::require($data[$field] !== '', $field, 'Enter a value.');
            }
        }
        StudentData::require($data !== [], 'name', 'Send at least one editable field.');

        return $this->writes->write($actor, function (School $school, User $current) use ($resource, $id, $data, $version, $table): array {
            InventoryAccess::check($current, true);
            $row = $id === null ? null : StudentData::find($table, $school->id, $id);
            if ($row !== null) {
                abort_if((int) $row->version !== $version, 409, 'The record changed. Reload before saving.');
                abort_if($resource === 'assets' && $row->status === 'retired', 409, 'Retired assets cannot be edited.');
            }
            if (isset($data['code'])) {
                StudentData::require(! StudentData::scoped($table, $school->id)->where('code', $data['code'])
                    ->when($id !== null, fn ($q) => $q->where('id', '<>', $id))->exists(), 'code', 'This code is already in use.');
            }
            if (array_key_exists('vendor_id', $data)) {
                InventoryAccess::vendor($school->id, $data['vendor_id'], ($row?->vendor_id === null || (int) $row->vendor_id !== $data['vendor_id']));
            }
            if (isset($data['category_id'])) {
                $category = StudentData::find(InventoryAccess::CATEGORIES, $school->id, $data['category_id']);
                StudentData::require((bool) $category->is_active || (int) $row?->category_id === $data['category_id'],
                    'category_id', 'Select an active category.');
            }
            if ($row !== null && $resource === 'items' && array_key_exists('is_active', $data) && ! $data['is_active']) {
                abort_if(InventoryAccess::balance($school->id, $id) !== 0, 409, 'An item with stock cannot be deactivated.');
            }
            if ($row !== null && $resource === 'items' && isset($data['unit']) && $row->unit !== $data['unit']) {
                abort_if(StudentData::scoped(InventoryAccess::STOCK, $school->id)->where('item_id', $id)->exists(), 409,
                    'A unit with movement history cannot be changed. Use a separate item for a different unit.');
            }
            if ($id === null) {
                $id = StudentData::insert($table, $school->id, $data);
                if ($resource === 'assets') {
                    StudentData::insert(InventoryAccess::HISTORY, $school->id, ['asset_id' => $id, 'action' => 'created', 'to_status' => 'available',
                        'asset_version' => 1, 'recorded_on' => StudentData::today($school), 'actor_id' => $current->id]);
                }
            } else {
                StudentData::update($table, $school->id, $id, $data + ['version' => $row->version + 1]);
            }
            Audit::record($school->id, $current->id, 'inventory.'.$resource.($row === null ? '.created' : '.updated'), $table, $id,
                ['fields' => array_keys($data)]);

            return self::project($resource, $this->query($resource, $school->id)->where("{$table}.id", $id)->first());
        });
    }

    public static function project(string $resource, object $row): array
    {
        $fields = ['id', 'code', 'name', 'version'];
        $fields = match ($resource) {
            'vendors' => [...$fields, 'email', 'phone', 'is_active'],
            'categories' => [...$fields, 'is_active'],
            'items' => [...$fields, 'unit', 'reorder_level', 'is_active', 'vendor_id', 'vendor_name', 'category_id', 'category_name'],
            'assets' => [...$fields, 'serial_number', 'status', 'staff_id', 'staff_name', 'vendor_id', 'vendor_name'],
        };
        $out = StudentData::fields($row, $fields);
        if (array_key_exists('is_active', $out)) {
            $out['is_active'] = (bool) $out['is_active'];
        }
        if ($resource === 'items') {
            $out['stock'] = (int) $row->stock;
            $out['reorder_level'] = (int) $row->reorder_level;
        }

        return $out;
    }
}
