# Phase 2 academic configuration API

Start with the existing [local setup](../README.md). Run `php artisan migrate` on an existing local Phase 1 database and keep its current `.env` and encryption key. The academic permission migration adds four grants to existing protected School Admin roles. Fresh installations use `php artisan migrate --seed` as usual. No real data, credentials, school dates, enrollment or fee records are seeded.

Use the same first-party Sanctum web-session and CSRF flow as Phase 1. All routes below require the active session and server-side school scope. The baseline admin has four Phase 2 capabilities, not a new role. The other nine presets receive no new permissions automatically.

| Capability | Access |
|---|---|
| `academics.view` | Summary, index and detail reads in the user's school |
| `academics.manage` and `academics.view` | Academic catalog create/update and staff account lookup |
| `academics.years.activate` and `academics.view` | Activation; additionally requires the actual protected School Admin role |
| `academics.years.close` and `academics.view` | Close; additionally requires the actual protected School Admin role |
| `settings.view` / `settings.update` | Existing school-profile endpoint `/api/v1/settings` |

`/api/v1/me` now includes a boolean `data.is_school_admin`. This is a UI hint; the server rechecks authorization on each mutation in the same school transaction as the write.

## Endpoints

- `GET /api/v1/academics`: `{"data":{"current_year_id":null}}` or the current year ID.
- `GET /api/v1/academics/{resource}`: a list of records and metadata, `{"data":[],"meta":{"current_page":1,"last_page":1,"per_page":30,"total":0}}`. Parameters `page` and `per_page` are optional; sizes 1–100. `year_id` is supported on year-scoped resources. `q` searches supported names/codes and related labels (maximum 120 characters); `status` accepts `planned`, `open`, `closed` or `current` for years and `active` or `inactive` elsewhere. Filters are applied before pagination and never replace the authorized school/year scope. `open` is a lifecycle state; `current` selects the one school default.
- `POST /api/v1/academics/{resource}`: create; returns HTTP 201 and `{"data":{"id":1}}` plus record fields. Use `PATCH /api/v1/academics/{resource}/{id}` for editable fields, and `GET` on that same URL for detail.
- `POST /api/v1/academics/years/{id}/activate`: send the confirmed `expected_current_year_id`, including explicit null only for the initial setup. The target needs an active term and a section on an active annual class and catalog class. The server uses a per-school write lock and a single unique current pointer. If another confirmed target was already made current, a stale request gets 409 with no mutation. Selecting an already-current year is a no-op. Activating a target opens it if planned; it does not close the old year or change any old records.
- `POST /api/v1/academics/years/{id}/close`: close only an open, non-current year. Closed years remain readable. Normal changes to their year-scoped records fail. Repeating the same successful close is safe.
- `GET /api/v1/academics/staff-account-options`: paged `{id,name}` of active, available school accounts. Supply `staff_id` on edit to include the record's existing account, even if it was later disabled. No email or credentials are returned. A staff record may exist without an account. Linking does not grant permissions.

The technical handoff's `/api/v1/academic-years`, `/classes`, `/sections`, `/subjects`, `/teacher-assignments` and `/academic-calendar` are protected aliases of `years`, `classes`, `sections`, `subjects`, `teacher-assignments` and `holidays` respectively, including details and updates. `/api/v1/academic-years/{id}/activate` and `/close` alias the lifecycle operations.

## Resource fields

All rows return `id`. ISO local dates use half-open ranges: start inclusive, end exclusive. `is_active` is generally optional on create and defaults to true. Codes and employee numbers are normalized to uppercase, with letters, digits, hyphens and underscores. Use an explicit `year_id` on year-scoped objects. Scope is not derived from the current-year pointer.

| Resource | Write fields | Additional response fields / notes |
|---|---|---|
| `years` | code, name, starts_on, ends_on | status (planned/open/closed), is_current; no overlapping years |
| `terms` | year_id, code, name, starts_on, ends_on, is_active | Active terms in the same year cannot overlap |
| `classes`, `subjects` | code, name, is_active | Referenced catalog name/code cannot change; deactivation retains the identity |
| `year-classes` | year_id, class_id, grading_scale_id (nullable), is_active | A class offering identifies a catalog class in one year |
| `sections` | year_id, year_class_id, code, name, capacity (nullable), is_active | Explicit school/year/class scope |
| `class-subjects` | year_id, year_class_id, subject_id, is_elective, is_active | No duplicate subject mappings |
| `staff` | employee_no, name, user_id (nullable), is_teaching_eligible, is_active | Optional school account; no user or payroll row created |
| `teacher-assignments` | year_id, year_class_id, section_id, staff_id, class_subject_id (nullable), role (homeroom/subject), starts_on, ends_on (nullable), is_active | Subject role needs the corresponding class subject; homeroom must not include one. Null end means through the selected year. Duplicate/overlapping assignments for the same teacher and role context are rejected; this does not prevent allowed co-teaching. |
| `holidays` | year_id, name, kind (holiday/event), starts_on, ends_on, is_active | These are calendar entries; no changes to attendance follow automatically |
| `grading-scales` | code, name, is_active, bands (create); is_active only (patch) | version is server-assigned, newer versions reuse code. Each band has name, min_score, max_score. Ordered bands exactly cover 0–100, touching at boundaries; upper bounds exclusive except 100. Accept and return two-place decimal values (return strings). |

Reference identities on existing annual class, section, class-subject and teacher-assignment rows stay fixed. To correct the assignment identity or context before closing a year, deactivate the original and create the replacement with its valid dated scope. Do not delete academic history. Deactivation that would leave an active dependent in a non-closed year returns 409; replace or explicitly deactivate dependent records first. The current year cannot lose its final active term or eligible class section. Grading bands are exact versioned thresholds; exam passing policy and pass/fail outcomes are not part of Phase 2. Mutation audit records keep actor, subject, request and field names, not academic names, personal payload or credentials.

Validated input and duplicates return 422, signed-out requests return 401, missing grants return 403, absent or other-school records return 404, and lifecycle or protected-history conflicts return 409. Core tables use school-scoped unique/composite foreign keys even though joins are also validated by the API.

### Scope boundary

Phase 2 does not provide a generic closed-year correction or reopen operation, activation-based enrollment/finance workflows, teaching portal, student records, payroll, or hosted production configuration. The same year/class/staff identities are the starting point for later modules. Actual terms, holidays, grading policy and operating context belong to the school, not the fictional fixtures.
