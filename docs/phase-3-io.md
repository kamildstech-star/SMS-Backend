# Phase 3 · Student import and private records

Use these routes only in the first-party signed-in staff workspace. Keep the Phase 1 same-origin session, CSRF and school scoping. This release does not create guardian or student portal permissions. Use fictional records for development and verification.

## CSV import

`POST /api/v1/students/import`, multipart form. Requires both `students.view` and `students.import`. Upload a comma-delimited UTF-8 `.csv` (optional BOM, at most 512 KiB, 200 student rows and 4,000 physical lines). Standard doubled quotes, quoted commas and line breaks are accepted. The fields can appear in any order. The required headers and values are:

```csv
name,date_of_birth,year_id,year_class_id,section_id,starts_on
Fixture Learner,2015-04-15,1,1,1,2027-08-15
```

The example identifiers are fictional placeholders. Use the selected year's numeric identifiers for the year, annual class offering and section from the same school. Use `YYYY-MM-DD`. Dates must fall in the selected year and after birth; the section and its class must be active, the year must not be closed, and configured seating capacity still applies. Optional columns: `email`, `contact_phone`, `address`. Do not duplicate headers or add unsupported columns. A duplicate name and birth date requires staff reconciliation; the import does not automatically link or merge people.

1. Preview: send `mode=preview` and `file`. HTTP 200 returns `{ data: { total_rows, valid_rows, invalid_rows, errors, preview_token? } }`. Row errors contain the physical starting row (`row`) and field message arrays (`errors`), not row values. Only a clean preview returns a short-lived opaque token. Preview checks capacity against existing placements and preceding valid rows without creating students.
2. Confirm: send `mode=commit`, the unchanged `file`, its `preview_token`, and a new UUID `request_key`. The token lasts 10 minutes and binds the exact bytes, school, account and session epoch. Import revalidates with the school write lock. Either every student and initial enrollment is created, or nothing is committed. A row failure gives HTTP 422; see `data.errors` and top-level validation keys such as `rows.3.section_id`.
3. On HTTP 201, `data` adds `batch_id`, `created_rows` and `replayed=false`. For an uncertain response, retain the same file, preview token and request key: an exact successful commit replay for the same account and school returns HTTP 200, the original batch and `replayed=true`, even if the token has expired. Reusing the key with different file bytes is HTTP 409. Do not generate a new key to retry the same uncertain request.

The app retains a committed batch digest, row number-to-student references and audit count; it does not store the source CSV or log row values or preview tokens. This is a create-and-enroll flow, not a roster overwrite tool.

## Private admission/student documents

| Action | HTTP route |
|---|---|
| List | `GET /api/v1/students/{id}/documents` or `GET /api/v1/admissions/{id}/documents` |
| Upload | `POST` to the same path; multipart `kind` and `file` |
| Download | `GET` to the same path plus `/{docId}/download` |

List/detail and download require `documents.view` plus the corresponding `students.view` or `admissions.view`. Upload also requires `documents.manage` plus `students.update` or `admissions.manage`. Application files are read-only after approval, rejection or closing the application's academic year. Kinds: `identity`, `address`, `prior_school`, `consent`, `other`. File types: PDF, JPEG and PNG only, at most 5 MiB. If the PHP installation caps uploads lower, review `upload_max_filesize` and `post_max_size` for that local instance.

File metadata includes `id`, `kind`, `filename`, `mime_type`, `size_bytes` and `created_at`. Lists add pagination metadata (`current_page`, `last_page`, `per_page`, `total`). File bytes are stored under opaque keys on the non-webroot `local` disk. Preserve its `storage/app/private` boundary. There is no public URL, browser inline preview, or hard-delete action. Downloads check the school and exact owning record, send attachment-only responses with no-store and no-sniff headers, and record an audit event without filenames or contents. File checks are local framing, size and MIME validation, not malware scanning or verification of a document's authenticity. Confirm school retention policy, authorized custody visibility, scanning, backup and storage hardening before handling actual school records.
