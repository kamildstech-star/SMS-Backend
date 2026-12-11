# SMS Backend Agent Guide

- This is `SMS-Backend`, the Laravel 12 / PHP 8.2-compatible REST API in the two-repository School Management System. Do not move the Vue app here.
- Phases 1–3 only: access foundation, school/academic setup, internal admissions, student/guardian records, enrollment and scoped private documents. No Phase 4 billing, parent portal, public intake, or placeholder modules. See docs/phase-3-delivery.md and docs/openapi.json. Use fictional records only.
- Keep cookie-only first-party Sanctum auth, CSRF, server-side permission checks and explicit school scoping. Never create default staff credentials, expose reset links or store API tokens in browser storage.
- Lock school access changes before reads that authorize writes; preserve the fixed School Admin role and session invalidation. Phase 2 academic writes use the same school lock, explicit same-school/year scope, and an atomic current-year pointer. Preserve academic history; no generic rewrite of closed years. Record only minimal, non-secret audit information.
- Admission conversion, transfers, CSV commits and guardian verification require separate authorization, school-scoped locking and immutable history. Never put student data, custody evidence, file contents, credentials or upload paths into routine logs or browser persistence.
- Verify `composer lint` and `composer test`; tests use SQLite memory or an explicitly isolated `sms_test` MySQL instance. Update `docs/openapi.json` and coordinate breaking API changes with SMS-Frontend.
- Keep environment files, secrets, private records, installed dependencies and generated caches out of Git.
