# School Management System — Phase 1 scope

This is the foundation of the professional, single-school SMS. The frontend is a Vue 3/TypeScript SPA; the Laravel API uses MySQL for normal installs. The first-party browser and API are served on one origin, with an API proxy in development. English is the application language, and PKR is the default school currency.

## Module boundaries

- **Identity:** accounts, active/inactive status, session login/logout and password recovery. No self-registration. Sessions use Sanctum cookies and CSRF, not browser-stored bearer tokens.
- **Authorization:** roles, permissions, assignments and server-side policy enforcement. The protected administrator path must survive unsupported role or account changes.
- **School foundation:** one school, settings, private attachment metadata and audit events. These do not make the system a multi-tenant SaaS.
- **Phase boundary:** academic years and classes, students/admissions, payments, attendance and other operations are later phases. No fake data or links that imply those modules already work.

## Verification

Use only fictional records. Check login and logout, a restricted user’s direct API access denial, deactivation and expired sessions, password recovery in a local mail sink, and the administrator’s user, role and settings flows. Exercise the narrow layout and keyboard navigation. Never commit development secrets, mail output, or actual school records.
