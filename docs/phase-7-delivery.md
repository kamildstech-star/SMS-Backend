# Phase 7: Timetable, Homework & Teacher Portal

Builds on the matched Phase 6 audit fix pair. This is staff-only. The student and parent portals, self-submission, inbound school communications, and outbound notices remain outside this delivery. No public media paths or school data are used.

## Capabilities

Only the protected School Admin gets the new capabilities by default. Delegate `timetable.view` for personal schedules; combine it with `timetable.manage` for school-wide period/room/schedule writes. Delegate `homework.view` plus `homework.manage` to make assignments and record offline receipts. These are additionally limited by current section/subject assignment. `homework.all` explicitly authorizes a school office role across sections; it does not supply view or manage by itself. `teacher_workspace.view` shows the signed-in employee's own assignment/check-in context; normal attendance and exam links still require the original phase capabilities. A teacher must have an active teaching-eligible staff profile linked to their account; no inherited teacher defaults or student self-linking are added.

## Scheduling

- Set up reusable school-wide room codes and periods with explicit start/end time. Breaks cannot overlap active periods or host lessons. A room or period in use cannot be materially changed or deactivated until affected lessons are moved. Draft weekly templates can be prepared for planned years; closed-year templates are read-only.
- An occurrence belongs to a school-local Monday–Sunday week. Academic years, dated teaching assignments, and holiday ranges use half-open bounds. Reads omit holidays and dates outside the chosen year. A teacher sees their own dated assigned or substitute lessons, not another employee's schedule. The school office can view/edit weekly templates.
- A weekly placement needs the same-school year, section, active class subject, teaching staff assigned to that subject/section, period and room. Save/edit checks intersections of teacher, room and section on overlapping recurring times. Adjacent periods are allowed. A dated substitute needs a reason and must be active and eligible; the server compares effective teachers on the exact occurrence. Room and section do not change for a substitute. Schedule and substitution writes recheck permissions and optimistic versions under the school lock. Existing dated substitution history blocks schedule template edits/removal; future substitutes can be removed explicitly but past records are not rewritten. A future effective-date schedule versioning workflow is not present.
- Print the weekly timetable from the Vue view with the browser print control. Cross-campus room management, automated timetable generation, and availability/leave imports are not included.

## Homework

Draft creation, versioned editing, attachments, publish, close, and offline receipt or feedback are restricted to assigned subject staff or explicitly delegated school office staff. Publish only within the open academic year and by the due date. The server freezes the eligible dated enrollment roster (up to 300) in the same transaction, and preserves that roster if a pupil later changes section. Closing stops new receipts; staff may still review an existing receipt in an open year with its recorded date unchanged. A receipt after the due date is flagged late but not scored automatically. Audit logs contain operation and record identifiers, not feedback, filenames or document contents.

Publish commits an internal assignment only; it does not contact pupils. An authorized staff member can enter the date physically received and optional feedback / score 0–100 for a frozen pupil record. This is not submission by the pupil or proof of pupil identity; student self-submission and student access require Phase 8 verified account linkage and are explicitly not exposed here.

The draft supports five plain PDFs or PNG/JPEG images of up to 5 MiB per file. Files use private local storage, random keys, checked lookup and forced download with no-store headers, not public URLs. The limited file-type/structure and PDF feature checks are not malware scanning; enable a reviewed file scanning process before any public upload in a later phase. Delete removes the active reference first; inaccessible private-file cleanup is best effort. Configure storage retention/backup before production use.

## Capacity and release

The admin weekly listing asks for a section or teacher filter if it exceeds 1,000 slots. Homework list shows up to 100 most recent matching records; filter by year, section, status or title. Teacher workspace shows at most 200 dated roster rows and the total; classroom scope and write rights remain server-side. The current delivery does not approve Gate 1, merge main, deploy, or start Phase 8.

On an existing installation keep APP_KEY and .env, back up the database and private files, then run `php artisan migrate` on the exact branch pair. Do not use `migrate:fresh` on school data or use destructive schema rollback as a data-safe undo. Test with `composer lint` and `composer test`, and re-run the Phase 6 preservation checks alongside the Phase 7 tests.
