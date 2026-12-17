# Phase 9: HR, staff attendance and payroll

Use the matched **phase-9-hr-attendance-payroll** branches in SMS-Backend and SMS-Frontend. PHP 8.2/Laravel 12 and Vue 3/TypeScript are unchanged. This release does not include Phase 10 or activate production providers. It does not resolve the separate Phase 8 notification gate.

## Configure in order

1. In HR, create departments and designations and assign them to existing staff or add new teaching and non-teaching staff. Keep one staff record per school/employee number. HR is not a sign-in account provisioning flow, and existing teaching assignments retain their staff IDs.
2. In Staff Attendance, record daily statuses and make reasoned corrections. Set up leave types, capture a staff leave request and send it to another permitted reviewer. The school should document who may enter and approve leave before using the workflow.
3. In Payroll, configure fixed allowance/deduction components and an effective-dated salary structure for each eligible employee. All amounts use integer paisa. Review whether employment dates, grace periods, leave, deductions and tax rules match school policy before entering real data.
4. Select a school payroll month, prepare a draft, check its totals and submit it. A permitted person other than the preparer independently finalizes it. Changes to a salary structure never rewrite finalized pay or its payslip.
5. Record payment only after it has occurred outside SMS. This is an audit entry, not a bank transfer, and is separate from approval. Download the private payslip and reconcile the month in the payroll report.

## Permissions and boundaries

New grants are installed for the protected School Admin role only. Existing roles are not silently expanded. The school can explicitly delegate narrow duties under **Roles & Permissions**:

| Duty | Grants to consider |
| --- | --- |
| HR records | `hr.staff.view`, `hr.staff.manage` |
| Staff attendance | `hr.attendance.view`, `hr.attendance.manage` |
| Leave intake | `hr.leave.view`, `hr.leave.manage` |
| Independent leave reviewer | `hr.leave.view`, `hr.leave.approve` |
| Payroll configuration | `payroll.view`, `payroll.configure` |
| Payroll preparation | `payroll.view`, `payroll.prepare` |
| Independent payroll reviewer | `payroll.view`, `payroll.approve` |
| Salary payment recording | `payroll.view`, `payroll.record-payment` |
| Payslip printing | `payroll.view`, `payroll.payslip.view` |

Do not delegate payroll view or payslip access to staff who do not need school-wide salary information. No staff self-service portal, salary bank transfer, external delivery, automatic statutory tax tables, or automatic attendance/leave-to-pay deduction is included. Only use verified, school-approved settings and approved external evidence. Reports here are operational payroll summaries, not bank settlement, statutory reporting or accounting exports. Finalized payroll is retained; do not delete it or countermand it by editing a prior template.

## Development and verification

Use the existing Sanctum first-party cookie setup. Run `composer install` and `php artisan migrate` on a disposable copy first; never run destructive migrations on school data. Preserve `.env` and `APP_KEY`. Start Vue using `npm run dev`. Verify `composer lint`, `composer test`, `npm test`, `npm run typecheck` and `npm run build`. Only fictional employee and salary records may enter automated or browser tests. Do not put private salary values, payroll file bytes or references into routine logs.

## API and audit boundaries

See the [Phase 9 API contract](phase-9-api.md). Before using real employee data, obtain the school's leave entitlement, proration, advance, payroll correction, deduction and retention policies and verify each as a separate acceptance item. Existing features do not infer those policies.

The [Phase 9 workflow continuation](phase-9-workflow-completion.md) adds leave balances and a separate payroll adjustment, recovery and settlement ledger. This page describes the initial Phase 9 build. Use the continuation's reconciliation report for current figures when adjustments or supplemental settlement evidence exist.
