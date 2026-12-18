<?php

namespace App\Domain\Inventory;

use App\Domain\Portal\PortalAccess;
use App\Domain\Students\StudentData;
use App\Models\User;

final class InventoryAccess
{
    public const VIEW = 'inventory.view';

    public const MANAGE = 'inventory.manage';

    public const VENDORS = 'inventory_vendors';

    public const CATEGORIES = 'inventory_categories';

    public const ITEMS = 'inventory_items';

    public const STOCK = 'inventory_stock_movements';

    public const ASSETS = 'inventory_assets';

    public const HISTORY = 'inventory_asset_history';

    public static function check(User $actor, bool $write = false): void
    {
        abort_unless(! PortalAccess::hasFamilyRole($actor) && $actor->allows(self::VIEW)
            && (! $write || $actor->allows(self::MANAGE)), 403, 'You do not have access to this inventory operation.');
    }

    public static function paging(): array
    {
        return ['q' => ['sometimes', 'nullable', 'string', 'max:160'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    public static function vendor(int $school, ?int $vendor, bool $requireActive = true): void
    {
        if ($vendor !== null) {
            $candidate = StudentData::find(self::VENDORS, $school, $vendor);
            StudentData::require(! $requireActive || (bool) $candidate->is_active, 'vendor_id', 'Select an active vendor.');
        }
    }

    public static function balance(int $school, int $item): int
    {
        return (int) StudentData::scoped(self::STOCK, $school)->where('item_id', $item)->sum('delta');
    }

    public static function fingerprint(array $input): string
    {
        return hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    }

    public static function uuid(): array
    {
        return ['required', 'uuid'];
    }
}
