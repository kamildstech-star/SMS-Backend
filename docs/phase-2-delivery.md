# Phase 2 | Academic configuration

This milestone implements school setup for a single school. It does not implement students, enrollment, promotions, attendance, fees, payroll, portals, or production deployment.

## Upgrade or start locally

Use PHP 8.2, the locked Composer dependencies, and a dedicated local database. On an existing installation, keep the existing `.env`, credentials, and APP_KEY. Check out matching frontend and backend revisions. Run `composer install` and `php artisan migrate`. On a fresh database, run `php artisan migrate --seed` and provision the first School Admin interactively with `php artisan sms:make-admin`. Do not use `migrate:fresh` on any existing school database. No fixture accounts or academic records are created by this upgrade.

Run Laravel with `php artisan serve --host=127.0.0.1 --port=8000`. Run the Vue development server separately and open `http://127.0.0.1:5173`. The same-origin dev proxy is unchanged.

## Accepted rules

- The current year is a default, not a substitute for an explicit year on a form or an academic record. Plan next year's terms, annual classes, sections, subjects, staff assignments and calendar without changing the current year. A single current pointer is set after the school's initial year setup.
- Activation and close are separate school-scoped School Admin actions with dedicated permissions. Confirm the previous and new current year. The activation checks the prior pointer under a lock; stale competing intent cannot reset it. The active year cannot be closed; activate an eligible replacement first. Close is not deletion and does not move enrollments, change grades, or carry any balances.
- Ordinary writes to closed-year configuration are blocked; authorized historical reads still work. Future attendance/results/finance corrections belong to those modules and must use their own audited transitions. Phase 2 has no bulk override or generic reopen.
- Teacher assignments use an eligible staff record. A sign-in account is optional and does not convey any permission by itself. Later modules extend the same staff record.
- Dates use local Gregorian YYYY-MM-DD and half-open ranges. Example: start 2027-08-01, end 2028-08-01 includes 2028-07-31. Choose actual dates, names and grading settings before operational use. No school terms, staff details, or grade thresholds are seeded.

## Repository checks

Run `composer lint` and `composer test`. Test against in-memory SQLite or the explicitly allowed disposable MySQL loopback environment; do not point tests at an existing school database. GitHub Actions exercises both engines. See `openapi.json` for canonical API paths and the Academics documentation for compatibility routes and details. Never push private school addresses, personal contact details, credentials, student records, or real test data.
