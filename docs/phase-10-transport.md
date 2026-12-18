# Phase 10 transport

The protected Vue **Transport** workspace uses `/api/v1/transport`. Delegated staff need
`transport.view`; schedule/catalog changes also need `transport.manage`. The billing
comparison separately needs `transport.reconcile` and `fees.view`. Transport records are
school-scoped; a Parent or Student account cannot use these APIs. The workspace is
staff-facing, not a vehicle-tracking or parent messaging service.

## Configure and schedule

1. Register a vehicle with its passenger seat count and optional safety validity, and a
   driver with license validity and an optional link to the existing staff directory.
   The system intentionally does not store license numbers or copies.
2. Create an inbound or outbound route and at least two ordered stops. Once a run
   references the route, publish changed stops under a new route code so old allocations
   retain their original meaning.
3. Schedule a dated run with a same-day local start/end window. Both the calendar interval
   and the time window are start inclusive/end exclusive. A run applies to every date in
   its interval; this phase does not infer weekdays, service holidays or substitutions.
   Windows may touch but cannot overlap for the same vehicle or driver. Expiry checks
   cover the last service day. The run snapshots seat capacity. If a linked driver is later
   deactivated in HR, the run remains visible with an availability warning and new allocations
   are blocked until staff arrange replacement service. No ride or historical billing is rewritten.
4. Find an active enrollment on the first service day. Allocate a student to a run, pickup
   stop and later drop-off stop on the same route. The service must fit a continuous
   dated placement and the run range. Same-direction overlap is rejected across runs
   and year boundaries for a student. The peak number of overlapping dated bookings
   cannot exceed capacity. Names, money and custody evidence do not go into audit metadata.
5. End an allocation or run with its current version and a reason. End affected
   still-effective allocations first if shortening a run. A run cancelled before departure
   consumes no service days and does not prevent asset or staff retirement. Do not delete
   historical rides. Enrollment
   withdrawal or graduation removes the pupil from the effective roster at the enrollment
   end date; a class transfer within the same enrollment does not create a second transport
   allocation. Select the date in the allocations panel to see the effective roster.

## Compare transport against the existing fee ledger

A run's explicit monthly fare in integer paisa is frozen when a seat is allocated.
Setting it to zero means no expected fare. Select the already-issued billing period
and the **existing** fee head the school's finance team uses for transport. The comparison
uses that period's original cutoff and active placement on that date. It reports
expected service fare versus the posted invoice line, separately identifying unallocated
charges, missing invoices, missing lines, duplicate lines and amount differences.

This control is read-only. It never auto-adds invoice lines, collects a payment, fabricates
a source link, applies a refund or modifies a historical ledger. General concessions and
late adjustments remain in the fee ledger and do not count as transport line amounts.
Monthly billing separately offers a human-confirmed, opt-in replacement for an
explicitly selected active transport fee head. It requires fee generation and transport
reconciliation authority. The preview sums the frozen amounts for eligible directions
at cutoff into at most one transport line per invoice. Existing invoices are immutable.
Confirm the school's billable directions, rates and cutoff before selecting the option.
No automatic schedule, prorating, payment or transport-provider integration is enabled.

Synthetic API tests: `php vendor/bin/phpunit --filter PhaseTenTransportTest` in an isolated
test database. They cover scope/role gates, ordering, time and date conflicts, capacity,
historical end dates and unchanged fee invoices after a real reconciliation request.
