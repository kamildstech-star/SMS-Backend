# Phase 8: Parent and student portals and school communication

Use the matched `phase-8-portals-communication` branches in SMS-Backend and
SMS-Frontend. The branch pair includes the Phase 7 audit fixes, but does not
approve a previous release gate, merge main, deploy, or start Phase 9.

## Where to start

1. **Management:** A school administrator creates an active account with
   exactly the built-in Parent or Student role, without a staff role. An
   authorized office user opens **Portal identities**, confirms ownership
   outside this app and records a link. For a guardian, verify each relevant
   guardian–pupil relationship separately in the student registry. Revoke
   either identity or relationship when access is no longer appropriate.
   Changing an account email revokes its portal identity and requires a new
   school verification. No self-link, public sign-up, contact/address matching, or lookup by an
   unverified family member. Do not use identity documents in reason fields.
2. **Family:** The signed-in parent sees only the currently linked children;
   the student sees only their own record. The portal provides recorded
   monthly official attendance history, read-only PKR balances, private invoice
   and receipt PDFs, timetable and published report cards,
   plus homework, requests, announcements and the notification inbox.
   Guardian and student access is enforced again on each private file request.
3. **Homework:** A verified student on the frozen roster and currently placed
   in the relevant class can submit a PDF/JPEG/PNG. Teachers see their own
   authorized submissions, download privately and record scores/feedback.
   Late work is labeled, not penalized automatically. Online and offline
   paths share one receipt and cannot overwrite each other implicitly.
4. **Office:** **Family communications** handles requester-only messages,
   leave date requests and guardian meeting proposals. A response does not
   change an attendance register or schedule an external meeting. Publish a
   notice for an explicit staff/family audience and optional current class
   section. Delegated staff can read **School notices** only with a live
   staff identity and the assigned section for scoped content.
5. **Notifications:** Notes publish directly to the authorized announcement
   list. The internal queue makes a separate inbox event available after
   `php artisan portal:publish-in-app` or the scheduler. Preferences control
   that inbox, not the announcements list. Mark-read, template snapshots,
   idempotent event IDs, bounded retries and attempt status are recorded.
   Event lists show metadata, not addresses, student files or message bodies.
   **Email, SMS and messaging providers are intentionally disabled.** There is
   no real channel setup, import of contact destinations, or outbound send.
   The [in-app alerts continuation](phase-8-alerts.md) adds fee reminders, official
   absence alerts, homework and published result alerts without outbound providers.

## Permissions and setup

- Built-in Parent and Student receive only `portal.view`. This alone never
  grants a pupil's data. The protected administrator gets staff portal
  permissions, not a student or guardian identity. Delegate
  `portal.identity.manage`, `portal.communicate.manage`, and
  `portal.announcements.view` only for appropriate tasks. Existing homework
  grants and dated teaching assignments still control staff review.
- Keep the existing `.env` and `APP_KEY` during upgrades. Run `composer install`
  and `php artisan migrate` on a backed-up, matched build. Never use
  `migrate:fresh` on school data. An APP_KEY change invalidates verified
  portal links and can affect other encrypted/session state: re-verify
  identities after a separately planned key rotation. Restore and forward
  recovery must be rehearsed on the actual baseline; do not assume a schema
  down-migration will preserve files or historical verification records.
- Frontend: `npm ci`, then `npm run dev`. Use the first-party Sanctum session
  and existing Vite proxy. No API tokens, records, uploads or form data are
  stored in browser persistence. Use synthetic records for every test.
- Run `composer lint`, `composer test`, `npm test`, `npm run typecheck` and
  `npm run build`. External consent, provider credentials and delivery
  verification, real storage scanning/retention, and staging HTTPS/restore
  are not implied by implementation CI.

See [identity and data projections](phase-8-identity.md),
[engagement workflows](phase-8-engagement.md) and [the Phase 8 API](openapi-phase-8.json).
