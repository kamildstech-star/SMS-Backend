<?php

namespace App\Domain\Payroll;

use App\Domain\Portal\PortalAccess;
use App\Domain\Students\StudentData;
use App\Models\User;

final class PayrollAccess
{
    public const VIEW = 'payroll.view';

    public const CONFIGURE = 'payroll.configure';

    public const PREPARE = 'payroll.prepare';

    public const APPROVE = 'payroll.approve';

    public const RECORD_PAYMENT = 'payroll.record-payment';

    public const PAYSLIP_VIEW = 'payroll.payslip.view';

    public const MAX_PAISA = 10_000_000_000;

    public static function require(User $actor, string $permission): void
    {
        abort_unless($actor->is_active && ! PortalAccess::hasFamilyRole($actor) && $actor->allows($permission), 403, 'Payroll permission is required.');
    }

    public static function amount(mixed $amount, string $field, int $minimum = 0): void
    {
        StudentData::require(is_int($amount) && $amount >= $minimum && $amount <= self::MAX_PAISA, $field,
            'Enter an exact integer amount in paisa within the configured payroll limit.');
    }

    public static function paging(): array
    {
        return ['page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
    }

    public static function month(): array
    {
        return ['required', 'string', 'regex:/\\A(?:19[0-9]{2}|[2-9][0-9]{3})-(?:0[1-9]|1[0-2])\\z/D'];
    }

    public static function requireDifferentStaff(User $actor, object $staff): void
    {
        abort_if($staff->user_id !== null && (int) $staff->user_id === (int) $actor->id,
            403, 'A different authorized member must perform this action for your own payroll.');
    }
}
