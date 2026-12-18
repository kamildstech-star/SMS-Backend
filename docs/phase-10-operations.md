# Phase 10: School operations

## Permissions and data boundaries

All endpoints are authenticated, school-scoped and private/no-store. Reads require the area view capability. Write authorization is rechecked under the school lock.

| Area | Read | Write |
| --- | --- | --- |
| School events | `operations.view` | `operations.manage` |
| Non-payroll expenses and reconciliation | `operations.expenses.view` | `operations.expenses.record` to prepare; `operations.expenses.approve` for independent decisions |
| Confidential discipline | `operations.discipline.view` | `operations.discipline.manage` |

Discipline grants are explicitly delegated, not part of any default role. Grant them only to authorized safeguarding/discipline staff. The pupil search for confidential case entry returns name and admission number only. No discipline content enters financial, school event, family portal or notification flows. Audit entries contain only scoped record IDs, actions and version metadata, never case reasons or narratives.

## Operating expenses

- The expense register is for non-payroll operating evidence. It does **not** send funds, calculate tax, create payroll or replace accounting policy. Do not record salary, advances, related recoveries, or payroll settlements here. Use the authoritative payroll report for those records. Operating expense totals never add the payroll projection.
- Category codes are unique per school and immutable; authorized staff may deactivate inactive/outdated categories without losing prior history.
- Record proof references from actual supporting evidence. A reference is case-insensitive and reserved for a pending or posted entry. Rejected entries retain history and release their reference for corrected input. Both legacy and extended payroll voucher writes reject a reference already reserved by operations, and vice versa. Do not use alternate references for the same payment.
- Amounts are exact JSON integer paisa, from 1 to 9,000,000,000. Dates are local actual dates, no later than today. Keep the original UUID and exact payload until the response is confirmed. Conflicting reuse of a UUID or proof reference is rejected rather than creating a second entry.
- Only a different authorized user can approve/reject an entry. A correction of a posted expense is a separate **full reversal** linked to the original; only one pending or posted reversal can exist per original. A reversal needs independent review too. If a replacement is needed after reversal, prepare it separately using its verified reference. Reversal recording itself does not cause a real refund.
- Reports use the posted entries' own effective dates. A posted reversal in May does not edit April's historical expense total. Draft/pending/rejected entries do not count. The net total can be negative in a month with prior-period reversals.

## Events and cases

Events are staff-only school operations calendar records, not Phase 2 attendance holidays. Schedule dates are inclusive and must be in order. Scheduled events can be edited using the expected current version and cancelled with a reason. Cancelled events remain visible in historical queries rather than being deleted. No invitation or announcement is sent.

A discipline case is a private student-linked incident with dated facts and append-only status reasons. The list excludes the confidential narrative; opening one scoped case fetches its narrative and paginated history. Resolve or reopen via the current version and give a decision reason. Family accounts are explicitly excluded.

## API surface

All paths are under `/api/v1/operations`.

- `GET /expense-categories`, `POST /expense-categories` with code/name; `PATCH /expense-categories/{id}` with expected_version and is_active.
- `GET /expenses` with optional month, status and category_id. `POST /expenses` with category_id, amount_paisa, effective_on, description, reference and client_key.
- `POST /expenses/{id}/decision` with decision (approve/reject) and reason. `POST /expenses/{id}/reverse` takes effective_on, description, reference and client_key; amount and category come from the original.
- `GET /expense-report?month=YYYY-MM` returns posted expense, reversal and net paisa totals and category reconciliation.
- `GET /events` accepts status, from, to and q; `POST /events` and `PATCH /events/{id}` take title, optional description/location and starts_on/ends_on; edits also require expected_version. Cancel through `POST /events/{id}/cancel` with expected_version and reason.
- `GET /discipline` accepts student_id and status; `GET /discipline/pupils?q=...` searches minimal student options. `POST /discipline` takes student_id, occurred_on, category and summary. `GET /discipline/{id}` reads confidential detail and history. `POST /discipline/{id}/status` takes expected_version, action (resolve/reopen) and reason.
- List endpoints and case history support page/per_page. There are no delete endpoints.

Before production use, confirm expense authority, school reference conventions, and confidentiality/retention rules with the school. Use synthetic data for verification; do not run destructive rollbacks on populated records.
