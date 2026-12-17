# Phase 8 institutional identity and scoped family reads

## Verification, not self-linking

A delegated staff user holding `portal.identity.manage` must verify a link on an
existing active account that holds exactly one protected Parent or Student role
and no permissions besides `portal.view`. The office confirms account ownership
and the school record outside this API, then records a short non-sensitive
decision reason. No registration, account creation, password reading, email
matching, self-linking, or outbound notice is implied. Do not put identity
documents, family circumstances, addresses or ID numbers in a reason.

A student account links to precisely one active student. A parent account links
to precisely one guardian record, and every request independently requires the
active student's Phase 3 relationship to be currently verified. A pickup flag,
primary flag or contact email never grants portal access. An unlinked student
record is not discoverable from a family endpoint. A school office performs
separate revocation for the identity association or a single guardian-child
relationship. Links are bound to the verified account email disposition; an
email change or application-key rotation requires re-verification. Account
deactivation, role changes, expired sessions, or identity/relationship
revocation do not leave residual access on a later request. Revoked identity
rows are retained; unpublished and withdrawn/inactive student records are not
shown. Database uniqueness and the existing serialized school writer prevent
two current account bindings for the same record. No direct reset or enrollment
state mutation occurs.

## API

- Staff list: `GET /api/v1/portal-identities?q=Name&status=active|revoked`;
  100 newest matching links. `GET /api/v1/portal-identities/options?q=Name` lists
  eligible unbound accounts, active students and verified guardians, capped at
  100 per category. Student search includes admission number.
- Staff verify: `POST /api/v1/portal-identities` with `user_id`, either
  `student_id` or `guardian_id`, and `reason`; duplicate active link gives 409.
  Revoke: `DELETE /api/v1/portal-identities/{id}` with `reason`.
- `GET /api/v1/portal/children` returns `data` with minimum identity fields and
  `viewer_kind`; an eligible but pending account gets an empty list. Details:
  `GET /api/v1/portal/children/{student}` returns posted daily attendance counts
  from the start of the current school-local month, a read-only total and up to
  24 invoice summaries in PKR, up to 24 latest published exam results, and the
  correctly dated current school-week timetable. Invoices contain no payment,
  bank, or internal accounting detail. Covered lessons show the acting teacher;
  holiday dates and places outside the date-effective placement are excluded.
- `GET /api/v1/portal/children/{student}/report-cards/{exam}?revision=1` for a
  published revision only; omit revision for latest. The fixed rendered PDF is
  private/no-store and never shows another pupil's marks or an in-progress
  publication. Other successful personal projections also use private/no-store.
- A failed scoped record lookup returns 404; an account missing the proper
  portal role and grant cannot use the family APIs (403).

This slice does not turn on real communications, content delivery, or a school
data rollout. Keep the existing school APP_KEY when migrating. The additive
identity migration deliberately refuses destructive rollback once verification
history exists.


### Verification follow-up
- An actual email change revokes the old identity with an audit event; the school must verify a new link.
- `GET /api/v1/portal/children/{student}/attendance?month=YYYY-MM` gives only official daily dates and statuses.
- `GET /api/v1/portal/children/{student}/invoices/{id}/pdf` and
  `GET /api/v1/portal/children/{student}/receipts/{id}/pdf` enforce both the child relationship and same-child document ownership.
- The dashboard includes the latest 24 invoices and receipts. The authoritative balance covers all billing months.
