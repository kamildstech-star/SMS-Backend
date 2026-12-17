<?php

namespace App\Domain\HumanResources;

final class PhaseNinePermissions
{
    public const CAPABILITIES = [
        'hr.staff.view' => 'Read school staff employment records and HR directories',
        'hr.staff.manage' => 'Manage staff employment records and HR directories',
        'hr.attendance.view' => 'Read staff attendance registers',
        'hr.attendance.manage' => 'Record and correct staff attendance',
        'hr.leave.view' => 'Read restricted staff leave records',
        'hr.leave.manage' => 'Manage staff leave types and requests',
        'hr.leave.approve' => 'Approve or reject staff leave as an independent reviewer',
        'payroll.view' => 'Read restricted staff payroll and monthly totals',
        'payroll.configure' => 'Configure effective salary terms and pay components',
        'payroll.prepare' => 'Prepare and submit staff payroll',
        'payroll.approve' => 'Independently finalize staff payroll',
        'payroll.record-payment' => 'Record a verified external staff salary payment',
        'payroll.payslip.view' => 'Download private staff payslips',
    ];
}
