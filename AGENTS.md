# SMS Backend Agent Guide

- This is `SMS-Backend`, the Laravel 12 / PHP 8.2-compatible REST API in the two-repository School Management System. Do not move the Vue app here.
- Phases 1–4 only: access foundation, academics, internal admissions/student registry, scoped documents, and internal PKR fee billing and collections. No Phase 5 attendance, public intake, portals, gateway, or placeholders. See docs/phase-4-delivery.md, docs/openapi-phase-4.json and docs/openapi.json. Use fictional records only.
- Keep cookie-only first-party Sanctum auth, CSRF, server-side permission checks and explicit school scoping. Never create default staff credentials, expose reset links or store API tokens in browser storage.
- Lock school access changes before reads that authorize writes; preserve the fixed School Admin role and session invalidation. Phase 2 academic writes use the same school lock, explicit same-school/year scope, and an atomic current-year pointer. Preserve academic history; no generic rewrite of closed years. Record only minimal, non-secret audit information.
- Admission conversion, transfers, CSV commits and guardian verification require separate authorization, school-scoped locking and immutable history. Never put student data, custody evidence, file contents, credentials or upload paths into routine logs or browser persistence.
- Fee issuance uses explicit year and dated cutoff, an immutable price snapshot, and a unique period/enrollment key. All finance writes share the school lock. Never mutate or delete posted ledger facts or use a receipt to move money. Reconcile cash separately from verified bank records.
- Verify `composer lint` and `composer test`; tests use SQLite memory or an explicitly isolated `sms_test` MySQL instance. Update `docs/openapi.json` and coordinate breaking API changes with SMS-Frontend.
- Keep environment files, secrets, private records, installed dependencies and generated caches out of Git.
