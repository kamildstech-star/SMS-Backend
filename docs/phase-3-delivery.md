# Phase 3 | Admissions, students and guardians

This is an internal school-office feature. It has no public admission form, parent or student login linkage, external contact delivery, real-data import, or deployment. Fee billing, attendance, exams, and automatic promotion belong to later phases.

## Update a Phase 2 installation

Use the matching Phase 3 branches in both repositories. Preserve the existing .env, APP_KEY and database. Run `composer install`, then `php artisan migrate` in the backend. Existing School Admin users keep their credentials and get the Phase 3 permissions. Other presets still require explicit grants. Do not run `migrate:fresh` on an existing school database. For a new disposable setup only, use `migrate --seed` and `sms:make-admin`.

Run Laravel with `php artisan serve --host=127.0.0.1 --port=8000`. Start Vite from the matching frontend with `npm ci` and `npm run dev`. Open `http://127.0.0.1:5173/login`. The Vite development proxy still serves a single browser origin. Windows PowerShell can use `npm.cmd`.

## Office workflow

1. Set up a year with the relevant class offerings and active sections in Academics. In Admissions, use Enquiries to record contact and follow-up. An application belongs to an explicitly selected year and section. A draft is not a student.
2. Submit the application, take it into review, then approve or reject with an authorized staff account. Rejection records a reason. Approval creates one student, a stable admission number, annual enrollment, and a first dated placement in one transaction. A repeat approval returns the existing conversion. An exact normalized student name and birth-date match is held for review, not automatically merged; the existing-student enrollment path does not alter the original admission.
3. Open the student profile to manage identity details, guardian relationships, enrollment history and authorized private documents. A verified relationship is a staff-recorded decision, not a new portal account, a legal custody determination, or blanket access.
4. One enrollment belongs to a student and an academic year. Transfer adds a dated placement; it does not replace the annual enrollment or rewrite the old placement's class. An explicit withdrawal or graduation records an effective event on or before today; it cannot be scheduled as a future status change. Closed-year ordinary mutations remain blocked.
5. Use the CSV preview to check every row before committing. Keep code, local test fixtures, and any real student files separate. The website does not send emails, SMS, or messages from this milestone.

## Before using actual school records

Confirm school policy for admission numbering/import duplicates, who may approve admission or a guardian verification, custody restrictions, mandatory fields, file inspection, retention and backup/restore. Do not store CNIC scans, medical files, or private household documents simply because an upload field exists. Prepare a private file store outside the web root, authorized inspection/scanning, and documented deletion/archive procedures first. Files are downloaded as attachments through staff permissions; an original client filename or storage key is never a bearer credential. See the IO and API documentation for supported limits.

## Verification

Use `composer lint` and `composer test` with a disposable database. Do not connect automated tests to an actual school installation. The SQLite and MySQL CI jobs exercise the same application code.
