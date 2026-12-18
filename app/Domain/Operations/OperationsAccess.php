<?php

namespace App\Domain\Operations;

use App\Domain\Portal\PortalAccess;
use App\Models\User;

final class OperationsAccess
{
    public const VIEW = 'operations.view';

    public const MANAGE = 'operations.manage';

    public const EXPENSES = 'operations.expenses.view';

    public const RECORD = 'operations.expenses.record';

    public const APPROVE = 'operations.expenses.approve';

    public const DISCIPLINE = 'operations.discipline.view';

    public const CASES = 'operations.discipline.manage';

    public static function require(User $actor, string $view, ?string $write = null): void
    {
        abort_unless(! PortalAccess::hasFamilyRole($actor) && $actor->allows($view) && ($write === null || $actor->allows($write)),
            403, 'You do not have permission to access this area of school operations.');
    }

    public static function filters(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1', 'max:10000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    public static function version(): array
    {
        return ['required', 'integer', 'min:1', 'max:2147483647'];
    }
}
