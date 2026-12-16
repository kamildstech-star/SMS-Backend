# School Management System API

Laravel 12 + Sanctum backend for a single-school staff workspace with Phase 1 access control, Phase 2 academic configuration, and Phase 3 admissions and student records. Pair with [SMS-Frontend](https://github.com/kamildstech-star/SMS-Frontend). Phase 4 adds fees and collections; Phase 5 adds staff attendance, leave, corrections and reports. Phase 6 adds staff exam scheduling, results and year-end transitions. Portals and external notification delivery are not included. See the [Phase 5 setup and policy guide](docs/phase-5-delivery.md).

## Local development (PHP 8.2 / Windows or Unix)

Requirements: PHP **8.2.12 or newer within the supported 8.x range** with required Composer extensions and PDO MySQL, Composer 2, and a writable, empty MySQL development database. PHP 8.2 is supported by the lock for local compatibility; choose a PHP release with current upstream security support for any hosted deployment. Check the CLI version with `php -v` (it can differ from the PHP used by Apache).

1. In MySQL, create a new `sms` database and a database user with access to that database. Never use real student/staff data in development.
2. Run `composer install`.
3. On a **fresh** clone, copy `.env.example` to `.env` (PowerShell: `Copy-Item .env.example .env`; Unix: `cp .env.example .env`). Set `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` for the empty local database. If a working `.env` already exists, keep it.
4. On first setup **only**, run `php artisan key:generate`. Preserve this key when pulling updates; use an independent key for each environment.
5. Run `php artisan migrate --seed` and then `php artisan sms:make-admin`. The seeder creates a school, settings, role presets and permission catalog; it does not create a user. The command uses hidden interactive password prompts and does not replace an existing active administrator.
6. Run `php artisan serve --host=127.0.0.1 --port=8000`. In the frontend repository run `npm ci` and `npm run dev`; keep both terminals open. Open **http://127.0.0.1:5173**. The Vue server proxies backend routes so no cross-origin frontend credentials are needed. Use the same hostname consistently for login and recovery; if using `localhost:5173` instead, set `FRONTEND_URL=http://localhost:5173` as well.

The backend repository has no Node build. Configure a real SMTP mailer only in an authorized environment. `MAIL_MAILER=array` is intentionally non-delivering out of the box; it does not send reset email. For a temporary local-only demo with fictional accounts, use Laravel's local mail log or a local mail catcher. Treat reset links as secrets, do not paste them into chats or logs, and never use the log mailer in a shared or hosted instance.

## Phase 2 · Academic setup

On an existing Phase 1 installation, keep your .env and APP_KEY, run `composer install`, then run `php artisan migrate` to add academics and the School Admin capabilities. Do not recreate the database or first-admin account. For a fresh installation use the setup steps above.

Sign in to the matching frontend and open **Academic setup**. Set up an academic year, an active term, a class offering and a section before activating a year. Future setup does not change the current-year default. Rollover and closure are separate; closed history is kept. A teaching assignment can use eligible staff without a login. For resource details and scheduling boundaries, see the [Phase 2 API guide](docs/phase-2-api.md) and [Phase 2 implementation notes](docs/phase-2-delivery.md).

## Phase 3 · Admissions and students

See the [Phase 3 setup and office workflow](docs/phase-3-delivery.md). On an existing Phase 2 checkout keep the same .env and APP_KEY and run `php artisan migrate`. Check out the matching frontend branch. Do not reseed or reset an existing database. Phase 3 covers internal enquiries and applications, student profiles, guardians, enrollment and transfer history, staff-only documents and row-validated import. It does not enable a public application site or parent portal.

## API and security

The [OpenAPI document](docs/openapi.json) describes the Phase 1–3 paths, request fields and statuses. Approved staff may upload/download Phase 3 records through authenticated endpoints; there is no public document route or serving of private paths. `storage/app/private` is not the web root.

- Auth uses Sanctum web session cookies on a same-origin reverse proxy. There are no API personal-access tokens, self-registration, or default credentials. The frontend fetches `GET /sanctum/csrf-cookie` and sends the decoded CSRF header for writes. Sessions expire after 60 idle minutes by default; no remember-me bypass is used. Production cookies are always Secure. A login-time password rehash is serialized with account credential changes.
- Role capabilities are checked by server policies. User and role queries are scoped to the actor's school. The fixed School Admin role cannot be renamed or changed; all system preset names are fixed. Custom roles can be assigned or edited only within the actor's permissions. Deactivation, email/password changes and role reassignment invalidate existing database sessions and reset tokens. An older session cannot revive after re-activation. On a fresh seed, the School Admin gets foundation, academic configuration and Phase 3 office permissions; all nine other presets are profile-only until explicitly delegated permissions or a later approved module.
- Recovering credentials uses rate-limited, expiring, single-use Laravel broker tokens and generic request responses. A successful reset revokes active sessions. Keep approved mail and do not expose reset traces.
- Audits record successful significant account, role, settings and auth changes with actor, subject and generated request ID. They do not store passwords, tokens, or a copy of request payloads. Policy guards prevent changes across school boundaries; The application still targets one school and is not a tenant subscription platform.
- During deployment use HTTPS, `APP_DEBUG=false`, `APP_ENV=production`, secure HTTP-only same-site cookies and a trusted first-party origin. Proxy only the documented API/auth prefixes and serve Laravel from `public`. Use separate secrets and least-privilege database access. Configure and test session, queue, reset and mail settings in staging before production.

## Verification

```
composer validate --strict --no-check-publish
composer check-platform-reqs
composer lint
composer test
```

Default feature tests run in isolated in-memory SQLite. A separate MySQL CI job uses PHP 8.2 and its own empty `sms_test` service. Tests **will reset** that nominated database: to run against MySQL locally, use an empty loopback `sms_test` (or `sms_test_<suffix>`) database and explicitly export `SMS_ALLOW_MYSQL_TESTS=true` with its DB variables. The suite refuses other database names, non-loopback hosts, database URL overrides and non-testing application environments.

## Phase 4: Fees and collections

See the [safe migration and fee workflow](docs/phase-4-delivery.md) and [Phase 4 API](docs/openapi-phase-4.json). Use matching frontend/backend feature branches. No live payment gateway is configured.

## Phase 5: Student attendance

Use the matching attendance branches of both repositories. See [the attendance workflow and upgrade instructions](docs/phase-5-delivery.md) and the [Phase 5 API contract](docs/openapi-phase-5.json). No outgoing absence notification channel is enabled.

## Phase 6: Exams, results and promotions

Use matching Phase 6 branches. See the [workflows and upgrade guide](docs/phase-6-delivery.md) and [Phase 6 OpenAPI contract](docs/openapi-phase-6.json). Published results remain staff-only.
