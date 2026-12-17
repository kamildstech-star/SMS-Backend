# Phase 9 continuation: leave policy and payroll reconciliation

Validate both repositories on the matched phase-9-workflow-completion branch before rollout. This continuation does not activate providers, send money, or start Phase 10. Existing staff, leave and finalized payroll records are preserved. Use only synthetic records for tests.

## Configure leave explicitly

- Decide which codes are tracked and whether leave is paid or unpaid. Do not assume a yearly quota, working-week convention, unpaid day rate, statutory rule or proration formula. Legacy records remain readable and are not retroactively classified.
- Record the approved allocation for each employee, tracked leave type and year. Verify the balance when creating and independently approving leave. Follow the explicit counting basis. Do not silently allocate tracked leave across two years.
- For unpaid leave, choose the explicit base-salary day divisor. Frozen salary calculations include approved source IDs, policy inputs and applied paisa. Unpaid leave isn't inferred from ordinary absence.
- Refresh a draft after new leave approval. Return a stale submission for explicit refresh and independent resubmission. Finalized payroll is not silently recomputed; unpaid leave touching it cannot be approved retroactively. Review the case with finance; any pay correction requires its own proposal and separate decision.

## Reconcile payroll without double counting

1. Record external advance disbursements only after verifying they happened. Retain separate evidence and the available recovery balance. This is not a transfer.
2. From finalized payroll, request a recovery or correction with a reason. A separate authorized reviewer approves or rejects it. Adjustments never rewrite the original payroll snapshot or payment evidence.
3. Record only actual external settlement against the specific obligation. Advance recovery reduces new cash payable, not salary expense. Corrections change adjusted expense; salary disbursements do not create a second expense. Unpaid leave deductions were already applied before finalization.
4. Compare the payroll period's original and adjusted obligation, advance recovery and cash settlement in the reconciliation report. Cash timing can differ from the payroll period. This is a payroll expense projection, not a generic expense system or bank feed.

Example with no unpaid leave: PKR 53,000 original salary and PKR 5,000 recovered from an earlier verified advance. New cash due is PKR 48,000 and salary expense stays PKR 53,000. Two independently evidenced payments of PKR 30,000 and PKR 18,000 settle the balance once. The prior advance is not a second salary expense.

## Deployment and access boundaries

- Before using real records, verify school policies, delegated roles and payment/expense evidence. There is no statutory advice, automated bank transfer or provider call.
- New grants default to protected School Admin only. Delegate hr.leave.policy with the read capabilities needed for its screen. Grant payroll.ledger.view, payroll.advance.record, payroll.adjustment.request, payroll.adjustment.approve and payroll.record-payment only to the people who should perform those individual duties.
- First rehearse a non-destructive upgrade from a backed-up matched build. Preserve the application environment and key. The original payslip remains a private finalized snapshot; use its separate current settlement ledger, not just the original net amount, to decide how much cash is still due.
- Paid leave can track balance but does not reduce pay. The school must make a separate decision for statutory or exit-pay rules. A legitimate zero-cash calculation can be finalized without a payment record; deductions above gross pay are blocked.

## API entry points

All paths below are under the existing private /api/v1 prefix. Apply the same first-party session, CSRF and school scope as the rest of Phase 9. Rely on the JSON data envelope and existing validation/status handling. Money values sent for writes are integer paisa. UUIDs on ledger submissions must be retained to safely retry an uncertain response with the exact same input.

| Route | Purpose |
| --- | --- |
| GET /hr/leave-policies | List effective, versioned leave policies. |
| POST /hr/leave-policies | Explicit leave type, effective date, tracking choice, paid/unpaid choice and applicable base divisor. |
| GET /hr/leave-grants | Find current grants and estimated remaining days after approved usage and pending reservations. |
| POST /hr/leave-grants | Set a versioned grant for employee/type/year with an expected version. |
| GET /payroll/ledger | Reconcile a payroll month, optionally for one employee; also shows actual dated cash activity. |
| GET /payroll/runs/{id}/ledger | Original and adjusted figures, approved recoveries, historical and new external settlement evidence. |
| GET or POST /payroll/advances | List prior disbursement evidence, or record a verified prior advance with reference and idempotency key. |
| POST /payroll/runs/{id}/adjustments | Propose signed-by-kind increase/decrease or an advance recovery against a specific advance. |
| POST /payroll/adjustments/{id}/decision | Independent reviewer approves or rejects with a reason. |
| POST /payroll/runs/{id}/settlements | Record actual external salary disbursement; limited by the current verified outstanding amount. |

The original Phase 9 payroll screen is not a current settlement statement when extended-ledger entries exist. Its printable original snapshot and reports are retained for history. Limit export and collection of actual payroll data to people expressly authorized by the school.
