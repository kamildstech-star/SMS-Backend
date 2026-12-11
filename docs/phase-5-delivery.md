# Phase 5 | Student attendance

Internal daily attendance register for staff, using the verified Phase 4 source in both repositories. No attendance device, public/parent portal, grades, promotions, external messaging, or Phase 6 workflow is enabled.

## Upgrade and run

Use matching `phase-5-student-attendance` branches in SMS-Backend and SMS-Frontend. Keep PHP 8.2, the existing .env, application key and database. Back up first and run `composer install` and `php artisan migrate` on the backend. **Do not run migrate:fresh on existing data.** Run PHP's Laravel dev server on 127.0.0.1:8000 and Vite on 127.0.0.1:5173, using `npm.cmd ci` and `npm.cmd run dev` on Windows. Log in at the Vite address as before.

Only the protected School Admin gets all new grants automatically. Delegate just the attendance operations staff need. A grant alone does not show unassigned sections: without the separately delegated school-wide scope, staff must be linked to their account and have an active and effective homeroom assignment for the section and register date. Account-disabled or deactivated assignments do not grant access. Authorize independent reviewers for leave and corrections.

## Daily use and history

1. Pick the academic year, section and school-local date. The register uses dated placements from that day, including the previous section for dates before a transfer. Drafts carry no official attendance. Persist explicit Present, Absent, Late, or Leave marks before you submit. A holiday requires an override grant and a reason; no assumed weekday schedule is applied.
2. Save/refresh a draft with its displayed version. If enrollment changed, staff must reconcile the roster before finalizing; do not overwrite a stale register. Submit once every current pupil in the chosen roster has a mark, then lock it for review. Matching retries do not create second sessions, pupil marks, or absence events.
3. A finalized register is read-only to regular marking. Propose corrections with a reason and the record version; an independently authorized reviewer approves or rejects. Approved amendments retain the original submitted status and append old/new evidence. Scheduled academic transfers and ordinary date changes cannot cut off official attendance.
4. Staff can record a leave request for an enrollment's valid dated range. A different authorized user reviews it. Approved leave can be suggested in a draft on a matching date; it does not automatically rewrite submitted attendance. A manual leave mark without a matching approved request requires a note. Do not add detailed medical or household information to general attendance notes.
5. Reports count submitted and locked statuses only. Attendance percent = (Present + Late) / (Present + Late + Absent), with Leave shown separately, rounded to two places. Zero eligible days yields no rate. This is a rate **among recorded days**, not a claim about coverage of every instructional day. Without an approved instructional calendar and filing policy, missing or draft registers are not counted as absences, and a coverage percentage is not inferred. Date windows and class/student filters retain the original attendance placement.
6. Explicit official absences create an internal pending outbox event containing record identifiers only. An approved correction into or out of absence gets a distinct event. There is no email, SMS, or WhatsApp delivery or phase-eight integration in this milestone.

## School decisions before operational use

Confirm working days/holidays and exceptions, homeroom responsibility for each dated section, who can submit/lock/review/correct, how to manage late register submission, which leave evidence is acceptable, and the school's reporting formula and privacy/retention policy (D-04). Use synthetic local records when testing. The workbench does not add a student/guardian portal or silently publish records.

Use `composer lint` and `composer test` for Laravel, including isolated MySQL concurrency in CI, plus Vue tests/typecheck/build. The [Phase 5 contract](openapi-phase-5.json) supplements existing API documents.
