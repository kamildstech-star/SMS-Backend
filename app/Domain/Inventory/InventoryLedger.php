<?php

namespace App\Domain\Inventory;

use App\Domain\Access\AccessAdministration;
use App\Domain\Students\StudentData;
use App\Models\School;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

final class InventoryLedger
{
    public function __construct(private readonly AccessAdministration $writes) {}

    public function moves(User $actor, int $item, array $input): array
    {
        InventoryAccess::check($actor);
        StudentData::find(InventoryAccess::ITEMS, $actor->school_id, $item);
        $filter = StudentData::validate($input, InventoryAccess::paging());
        $table = InventoryAccess::STOCK;
        $query = StudentData::scoped($table, $actor->school_id)->where("{$table}.item_id", $item)
            ->leftJoin(InventoryAccess::VENDORS.' as vendor', fn ($j) => $j->on('vendor.school_id', '=', "{$table}.school_id")
                ->on('vendor.id', '=', "{$table}.vendor_id"))
            ->join('users as operator', fn ($j) => $j->on('operator.school_id', '=', "{$table}.school_id")
                ->on('operator.id', '=', "{$table}.actor_id"))
            ->orderByDesc("{$table}.id")->select("{$table}.*", 'vendor.name as vendor_name', 'operator.name as actor_name')
            ->selectSub(DB::table($table.' as reversal')->select('reversal.id')
                ->whereColumn('reversal.school_id', "{$table}.school_id")->whereColumn('reversal.item_id', "{$table}.item_id")
                ->whereColumn('reversal.reversal_of_id', "{$table}.id")->limit(1), 'reversed_by_id');

        StudentData::search($query, ["{$table}.kind", "{$table}.reason", 'vendor.name', 'operator.name'], $filter['q'] ?? null);

        return DB::transaction(fn () => ['stock' => InventoryAccess::balance($actor->school_id, $item)]
            + StudentData::page($query, $filter, fn ($rows) => array_map(self::movement(...), $rows)));
    }

    public function move(User $actor, int $item, array $input): array
    {
        InventoryAccess::check($actor, true);
        $payload = StudentData::validate($input, [
            'kind' => ['required', 'in:receipt,issue,reversal'], 'quantity' => ['sometimes', 'integer', 'between:1,1000000'],
            'vendor_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reversal_of_id' => ['sometimes', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:500'], 'request_key' => InventoryAccess::uuid(),
        ]);
        $kind = $payload['kind'];
        if ($kind === 'reversal') {
            StudentData::require(isset($payload['reversal_of_id']), 'reversal_of_id', 'Select the original movement.');
            StudentData::require(! array_key_exists('quantity', $payload), 'quantity', 'A reversal must match the original quantity.');
        } else {
            StudentData::require(is_int($payload['quantity'] ?? null), 'quantity', 'Enter a positive whole-number quantity.');
            StudentData::require(! array_key_exists('reversal_of_id', $payload), 'reversal_of_id', 'Only a reversal may link an original movement.');
        }
        StudentData::require($kind === 'receipt' || ! isset($payload['vendor_id']), 'vendor_id', 'A vendor can only be recorded for a receipt.');
        $reason = trim($payload['reason']);
        StudentData::require($reason !== '', 'reason', 'Enter the movement reason.');
        $requestKey = strtolower($payload['request_key']);
        $hash = InventoryAccess::fingerprint([$item, $kind, $payload['quantity'] ?? null, $payload['reversal_of_id'] ?? null,
            $payload['vendor_id'] ?? null, $reason]);

        return $this->writes->write($actor, function (School $school, User $current) use ($item, $payload, $kind, $reason, $requestKey, $hash): array {
            InventoryAccess::check($current, true);
            $record = StudentData::find(InventoryAccess::ITEMS, $school->id, $item);
            $prior = StudentData::scoped(InventoryAccess::STOCK, $school->id)->where('request_key', $requestKey)->first();
            if ($prior !== null) {
                $this->matchReplay($prior, $current, $hash);

                return ['data' => self::movement($prior), 'created' => false];
            }
            abort_unless($record->is_active, 409, 'Reactivate this item before recording a movement.');
            $reverses = $payload['reversal_of_id'] ?? null;
            $vendor = $payload['vendor_id'] ?? null;
            if ($reverses !== null) {
                $original = StudentData::scoped(InventoryAccess::STOCK, $school->id)
                    ->where('item_id', $item)->where('id', $reverses)->first();
                abort_if($original === null, 404, 'The movement is not recorded for this item.');
                abort_if($original->kind === 'reversal' || StudentData::scoped(InventoryAccess::STOCK, $school->id)
                    ->where('reversal_of_id', $reverses)->exists(), 409, 'This movement cannot be reversed again.');
                $delta = -1 * (int) $original->delta;
                $vendor = $original->vendor_id;
            } else {
                InventoryAccess::vendor($school->id, $vendor);
                $delta = ($kind === 'issue' ? -1 : 1) * $payload['quantity'];
            }
            $after = InventoryAccess::balance($school->id, $item) + $delta;
            abort_if($after < 0, 409, 'This movement would make stock negative. No entry was recorded.');
            abort_if($after > 1000000000, 409, 'The resulting stock exceeds the supported whole-unit inventory limit.');
            $id = StudentData::insert(InventoryAccess::STOCK, $school->id, [
                'item_id' => $item, 'kind' => $kind, 'delta' => $delta, 'reversal_of_id' => $reverses,
                'vendor_id' => $vendor, 'recorded_on' => StudentData::today($school), 'reason' => $reason,
                'request_key' => $requestKey, 'fingerprint' => $hash, 'actor_id' => $current->id,
            ]);
            Audit::record($school->id, $current->id, 'inventory.stock.'.$kind, InventoryAccess::STOCK, $id, ['item_id' => $item]);

            return ['data' => self::movement(StudentData::find(InventoryAccess::STOCK, $school->id, $id)), 'created' => true];
        });
    }

    public function assetHistory(User $actor, int $asset, array $input): array
    {
        InventoryAccess::check($actor);
        StudentData::find(InventoryAccess::ASSETS, $actor->school_id, $asset);
        $filter = StudentData::validate($input, InventoryAccess::paging());
        $table = InventoryAccess::HISTORY;
        $query = StudentData::scoped($table, $actor->school_id)->where("{$table}.asset_id", $asset)
            ->leftJoin('staff as previous', fn ($j) => $j->on('previous.school_id', '=', "{$table}.school_id")->on('previous.id', '=', "{$table}.from_staff_id"))
            ->leftJoin('staff as holder', fn ($j) => $j->on('holder.school_id', '=', "{$table}.school_id")->on('holder.id', '=', "{$table}.to_staff_id"))
            ->join('users as operator', fn ($j) => $j->on('operator.school_id', '=', "{$table}.school_id")
                ->on('operator.id', '=', "{$table}.actor_id"))
            ->orderByDesc("{$table}.id")->select("{$table}.*", 'previous.name as from_staff_name', 'holder.name as to_staff_name', 'operator.name as actor_name');

        StudentData::search($query, ["{$table}.action", "{$table}.reason", 'previous.name', 'holder.name', 'operator.name'], $filter['q'] ?? null);

        return StudentData::page($query, $filter, fn ($rows) => array_map(self::event(...), $rows));
    }

    public function transition(User $actor, int $asset, array $input): array
    {
        InventoryAccess::check($actor, true);
        $payload = StudentData::validate($input, [
            'action' => ['required', 'in:assign,release,maintenance,make_available,retire,damage'],
            'staff_id' => ['sometimes', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500'],
            'expected_version' => ['required', 'integer', 'min:1'], 'request_key' => InventoryAccess::uuid(),
        ]);
        $assign = $payload['action'] === 'assign';
        StudentData::require($assign === isset($payload['staff_id']), 'staff_id', 'Select a holder only when assigning an asset.');
        $staff = $payload['staff_id'] ?? null;
        $reason = trim($payload['reason']);
        StudentData::require($reason !== '', 'reason', 'Enter a reason for the asset status change.');
        $key = strtolower($payload['request_key']);
        $action = $payload['action'];
        $version = $payload['expected_version'];
        $hash = InventoryAccess::fingerprint([$asset, $action, $staff, $reason, $version]);

        return $this->writes->write($actor, function (School $school, User $current) use ($asset, $staff, $reason, $key, $action, $version, $hash): array {
            InventoryAccess::check($current, true);
            $row = StudentData::find(InventoryAccess::ASSETS, $school->id, $asset);
            $prior = StudentData::scoped(InventoryAccess::HISTORY, $school->id)->where('request_key', $key)->first();
            if ($prior !== null) {
                $this->matchReplay($prior, $current, $hash);

                return ['data' => self::event($prior), 'created' => false];
            }
            abort_unless((int) $row->version === $version, 409, 'The asset changed. Reload before recording a new action.');
            [$target, $allowed] = match ($action) {
                'assign' => ['assigned', ['available']],
                'release' => ['available', ['assigned']],
                'maintenance' => ['maintenance', ['available']],
                'make_available' => ['available', ['maintenance']],
                'retire' => ['retired', ['available', 'maintenance']],
                'damage' => [$row->status, ['available', 'assigned', 'maintenance']],
            };
            abort_unless(in_array($row->status, $allowed, true), 409, 'This action is not valid for the current asset status.');
            if ($staff !== null) {
                $holder = StudentData::find('staff', $school->id, $staff);
                StudentData::require((bool) $holder->is_active, 'staff_id', 'Choose an active holder.');
            }
            // Recording an observation must not silently release custody or move the asset.
            $holderId = $action === 'damage' ? $row->staff_id : $staff;
            $id = StudentData::insert(InventoryAccess::HISTORY, $school->id, ['asset_id' => $asset, 'action' => $action, 'from_status' => $row->status,
                'to_status' => $target, 'from_staff_id' => $row->staff_id, 'to_staff_id' => $holderId, 'reason' => $reason,
                'asset_version' => $version + 1, 'recorded_on' => StudentData::today($school), 'request_key' => $key,
                'fingerprint' => $hash, 'actor_id' => $current->id]);
            StudentData::update(InventoryAccess::ASSETS, $school->id, $asset, ['status' => $target, 'staff_id' => $holderId, 'version' => $version + 1]);
            Audit::record($school->id, $current->id, 'inventory.asset.'.$action, InventoryAccess::ASSETS, $asset,
                ['event_id' => $id, 'status' => $target]);

            return ['data' => self::event(StudentData::find(InventoryAccess::HISTORY, $school->id, $id)), 'created' => true];
        });
    }

    private function matchReplay(object $prior, User $actor, string $hash): void
    {
        abort_unless((int) $prior->actor_id === (int) $actor->id && hash_equals($prior->fingerprint, $hash),
            409, 'This operation key was already used with different details.');
    }

    private static function movement(object $row): array
    {
        return StudentData::fields($row, ['id', 'item_id', 'kind', 'reversal_of_id', 'reversed_by_id', 'vendor_id', 'vendor_name', 'reason', 'actor_id', 'actor_name', 'recorded_on'])
            + ['delta' => (int) $row->delta];
    }

    private static function event(object $row): array
    {
        return StudentData::fields($row, ['id', 'asset_id', 'action', 'from_status', 'to_status', 'reason', 'from_staff_id', 'to_staff_id',
            'actor_id', 'actor_name', 'from_staff_name', 'to_staff_name', 'recorded_on']) + ['asset_version' => (int) $row->asset_version];
    }
}
