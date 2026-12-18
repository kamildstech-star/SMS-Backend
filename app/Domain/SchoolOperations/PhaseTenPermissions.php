<?php

namespace App\Domain\SchoolOperations;

final class PhaseTenPermissions
{
    public const CAPABILITIES = [
        'library.view' => 'View library catalog, loans and assessed fines',
        'library.manage' => 'Manage library catalog and issue or return copies',
        'library.policy.manage' => 'Configure prospective library loan and fine rules',
        'transport.view' => 'View transport schedules and student allocations',
        'transport.manage' => 'Manage vehicles, drivers, routes, stops and allocations',
        'transport.reconcile' => 'Reconcile transport charges with fee invoice lines',
        'inventory.view' => 'View inventory, vendors, assets and stock history',
        'inventory.manage' => 'Post stock movements and manage vendors and assets',
        'operations.view' => 'View school operations and events',
        'operations.manage' => 'Manage school events',
        'operations.expenses.view' => 'View expenses and expense totals',
        'operations.expenses.record' => 'Prepare operational expenses and reversals',
        'operations.expenses.approve' => 'Independently approve or reject operational expenses and reversals',
        'operations.discipline.view' => 'View confidential discipline cases',
        'operations.discipline.manage' => 'Manage confidential discipline cases',
    ];

    public const EXPLICIT_ONLY = ['operations.discipline.view', 'operations.discipline.manage'];
}
