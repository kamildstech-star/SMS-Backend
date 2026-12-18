# Phase 10: Library, Transport, Inventory & Operations

Use the matching `phase-10-school-operations` branches. This phase builds on the
exact paired main commits that already contain the Phase 8 alert continuation and
Phase 9 payroll. It does not start public admissions, online payments, GPS tracking,
or any external delivery integration. The stack remains PHP 8.2 / Laravel 12 and Vue 3.

## Setup and access

Use a backed-up, disposable database and fictional data for verification. Keep the
existing `.env` and application key. Run `composer install` and `php artisan migrate`
on the backend and `npm ci` / `npm run dev` on the frontend. Do not run
`migrate:fresh` against an existing school database.

- In **Roles & permissions**, explicitly delegate the new capabilities to existing
  Librarian, Transport Manager, inventory and finance operators. A role name alone
  does not grant access. Module view and write capabilities are separate.
- Delegate Library policy separately from the checkout desk. An assessed library
  fine is not a school fee invoice, receipt, payment, or automatic deduction.
- Transport reconciliation is separate from route operations. Finance remains the
  owner of fee invoices, payments, adjustments and refunds; route staff do not get
  the full student ledger or collection powers.
- Ordinary operating expenses are distinct from the existing Phase 9 payroll
  obligation and cash reconciliation. Never enter a payroll disbursement again as
  a generic expense. Expense approval is separated from preparation.
- Confidential discipline permissions are **not** granted by default, even to the
  protected Administrator role. An approved school administrator must assign a
  separate restricted role to the people authorized to view or manage cases.
  Student or guardian linkage does not grant disciplinary access.

## API index

| Domain | Paths relative to `/api/v1` |
| --- | --- |
| Library | `/library/books`, `/library/copies`, `/library/loans`, `/library/loans/{id}/return`, `/library/borrowers`, `/library/policy` |
| Transport | `/transport/{vehicles,drivers,routes,stops,runs,allocations}`, `/transport/reconciliation`; see [Transport](phase-10-transport.md) |
| Inventory and assets | `/inventory/{vendors,items,assets}`, item movements and asset history/actions; see [Inventory](phase-10-inventory.md) |
| School Operations | `/operations/{events,expense-categories,expenses,expense-report,discipline}`, independently reviewed transitions; see [Operations](phase-10-operations.md) |

Library preserves historical policy versions on loans and compares due dates in the
school timezone. Loan checkout accepts a stable client UUID; exact retry does not
issue another copy. Overdue status is derived from an open loan and the school date.
A later policy change never rewrites a previous loan's term or assessed fine.

Transport reconciliation compares an issued fee period and the chosen fee head
with eligible transport allocations at that period's cutoff. It reports missing,
extra, duplicate or mismatched charges; it never changes a fee structure or issued
invoice by itself. A separate, authorized finance action can opt in per billing batch:
select the dedicated active transport fee head in Monthly billing, preview and confirm
the one-line replacement from effective allocations at cutoff. Students without a
billable allocation do not get that line; the selected head is removed from their plan
for this batch. Rates for multiple eligible directions are summed. Do not select this
option for a school using a bundled or prorated rule; the default billing path is
unchanged. Existing periods retain their original selection and financial records.

## Acceptance checks

1. Catalog a fictional title and two copies. Issue one and verify a second concurrent
   issue of that same physical copy cannot create another open loan. Compare the
   returned overdue/fine calculation with the explicitly configured policy.
2. Build a route with ordered stops, driver and vehicle. Assign an eligible enrolled
   learner, verify capacity and stopping rules, and compare the transport charge
   against finance without rewriting any issued invoices. Re-test after a dated
   enrollment change.
3. Receive inventory, issue stock, reverse a recorded movement, and verify the stock
   total equals its movement history. Assign and release a school asset and verify
   the retained history. Exercise the vendor directory with fictional organizations.
4. Prepare an expense; another permitted actor approves it. Check the month/category
   totals and a reviewed reversal. Schedule and cancel a fictional event. Verify a
   dedicated discipline actor can see a case while unrelated staff and roles cannot.
5. Re-run academic, fee, attendance, portal and payroll regressions. Use the exact
   candidate commits for an independent Phase 10 / Professional ERP gate audit.

All Phase 10 API entry points are under the authenticated `/api/v1` group, with
server-side permissions and private, no-store responses. The frontend adds the same
permission-aware Operations section to both desktop and mobile navigation.

Passing test suites and pushing a feature branch are not approval to merge or
deploy. School policy decisions, live TLS/scheduling and backups/restores, and
a populated MySQL upgrade rehearsal remain separate.
