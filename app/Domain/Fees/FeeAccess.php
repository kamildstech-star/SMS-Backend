<?php

namespace App\Domain\Fees;

use App\Models\User;

final class FeeAccess
{
    public const MAX_PAISA = 9_000_000_000;

    public const CAPABILITIES = [
        'fees.view' => 'View fees, invoices, and school finance reports',
        'fees.configure' => 'Configure fee plans, assignments, and concessions',
        'fees.generate' => 'Issue monthly invoices and late charges',
        'fees.collect' => 'Record payments and operate an own cashier shift',
        'fees.bank.record' => 'Record externally verified bank payments',
        'fees.adjust' => 'Post signed invoice adjustments',
        'fees.reverse' => 'Correct a posted payment by reversal',
        'fees.refunds.request' => 'Request refunds',
        'fees.refunds.approve' => 'Approve or reject refund requests',
        'fees.refunds.settle' => 'Record independently confirmed refund settlement',
        'fees.reconcile' => 'Reconcile another cashier shift and view all shifts',
    ];

    public static function require(User $actor, string ...$grants): void
    {
        abort_unless($actor->allows('fees.view'), 403, 'You do not have access to school finance records.');
        foreach ($grants as $grant) {
            abort_unless($actor->allows($grant), 403, 'You do not have permission for this finance action.');
        }
    }
}
