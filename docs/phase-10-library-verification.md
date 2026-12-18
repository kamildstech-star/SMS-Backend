# Phase 10 library verification and follow-up

## Finding and resolution

The Phase 10 baseline protected the same physical copy from duplicate open loans and preserved original due dates and late fee policy versions. It did not limit the number of open loans a borrower could have, nor identify a lost or damaged return. These gaps are covered by the additive library migration and related API/UI changes.

- A new policy version explicitly defines the maximum simultaneous open student and staff loans and flat lost/damaged assessments in PKR. Zero is an explicit no-charge choice for an incident. The school determines the limits and amounts; the application does not claim a default. Existing policies are retained, but an older policy needs a new version with limits before further checkouts. Existing loans can still be returned.
- The current policy limit applies at checkout, counting only open loans for the same borrower type in the same school. The school write lock serializes counting and insertion; the existing database key still independently stops two concurrent open loans on a copy. A return or incident releases one place.
- A normal return, reported loss, or damaged return closes the loan exactly once. A loss is not a physical return: the API reports `closed_on` and keeps `returned_on` null. Internally the historic `library_loans.returned_on` column maintains the open-copy key for all closed outcomes, so reports should use the scoped loan API rather than treating the raw column as physical receipt. A damaged return does have a physical return date.
- An incident quarantines a copy from checkout, tracks the reason and actor, and follows the incident assessment on the original checkout policy, separately from the existing late fine. A legacy policy with no incident assessment keeps that assessment null. Recording verified physical repair or recovery makes an otherwise active copy available again without changing the original loan, assessment or history.
- Assessed amounts are not payments, invoices, cash receipts, refunds, or expenses. No provider, fee ledger, or payment workflow is contacted or modified. The baseline and new mutation permissions remain separate: `library.view`, `library.manage`, and delegated `library.policy.manage`. Staff without `library.manage` do not receive incident or restoration notes.

## Evidence and compatibility

The focused PHP suite verifies school-local checkout/return dates, stable old fine policies, duplicate request replay, stale versions, permission and same-school boundaries, student and staff caps, missing and damaged outcomes, no fee transactions, no premature issue of quarantined copies, and durable incident/restoration records. MySQL-only fixtures cover simultaneous checkouts of the same copy and competing checkouts of different copies against one borrower limit. Run those on the guarded disposable MySQL test connection. Frontend policy inputs, incident actions, and repair actions use the existing scoped API and the existing English UI.

Admin policy configuration and synthetic fixture verification are required before use. Rehearse the database migration with a verified backup. Once an incident exists, the migration refuses rollback to prevent converting reported losses into ordinary returns or deleting custody history. Do not run rollback or force-delete records in a live school.
