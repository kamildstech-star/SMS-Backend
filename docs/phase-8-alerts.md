# Phase 8 in-app alerts

This continuation adds the four missing automated alert families to the existing private
family inbox. It does not enable email, SMS, WhatsApp, payment services or Phase 10.

- **Absence:** uses the existing revision-keyed official attendance events. Draft marks
  are ignored. A corrected absence is removed; the worker publishes a correction only
  when the immediately preceding absence reached the inbox. If corrected before
  publication, the stale absence is suppressed.
- **Homework:** one event per frozen student receipt at publication; drafts and pupils
  outside the publication roster are excluded. Closing an assignment does not erase
  a published notice or reopen submissions.
- **Results:** one event per student in a published result revision. Draft and
  unpublished corrections do not notify. Publishing a replacement revision supersedes
  its old notice but does not change historical report records.
- **Fees:** one reminder per invoice with a positive balance, starting on the school’s
  local due date and available for seven calendar days including that date. This window
  allows recovery after scheduler downtime. A paid invoice immediately disappears
  from the feed. No charge, payment, or invoice is created by the worker.

Run the existing Laravel scheduler every minute on the intended host. For a disposable
smoke test, execute `php artisan portal:publish-in-app`. Discovery reads committed
source data and writes only the existing notification queue; it never modifies the
academic or financial source. Deduplication uses the existing school, type, source
uniqueness. Queue attempts are logged without financial or family details, with bounded
retries. The rollout migration records a cutoff: attendance and academic events are
eligible only when newer than that timestamp; fees due before the school-local rollout day
are not backfilled.

Recipient eligibility and the source are checked again at inbox read and mark-read.
A verified parent sees each linked active child's eligible notices; a linked student
sees only their own. Revocation takes effect without relying on the event being removed.
Disabling in-app alerts hides inbox entries, not announcements. Student-specific
text is built only after access verification, with no contact destinations or sensitive
marks, money or case notes stored in the queue.

The existing Vue inbox consumes the unchanged response format. External provider setup,
contact consent and delivery checks, and a live staging scheduler smoke test remain
separate release requirements. Use fictional data and a disposable database for tests.
