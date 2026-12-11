# SMS Backend Agent Guide

- This is `SMS-Backend`, the Laravel 12 / PHP 8.2-compatible REST API in the two-repository School Management System. Do not move the Vue app here.
- Phase 1 only: account and access foundation, school settings, private document metadata, audit, migrations, tests and contracts. Do not mock a working later-phase screen or use actual school records.
- Keep cookie-only first-party Sanctum auth, CSRF, server-side permission checks and explicit school scoping. Never create default staff credentials, expose reset links or store API tokens in browser storage.
- Lock school access changes before reads that authorize writes; preserve the fixed School Admin role and session invalidation. Record only minimal, non-secret audit information.
- Verify `composer lint` and `composer test`; tests use SQLite memory or an explicitly isolated `sms_test` MySQL instance. Update `docs/openapi.json` and coordinate breaking API changes with SMS-Frontend.
- Keep environment files, secrets, private records, installed dependencies and generated caches out of Git.
