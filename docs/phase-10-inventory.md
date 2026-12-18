# Phase 10 · Inventory and assets

Inventory is staff-only. Delegate `inventory.view` to employees who should see the school inventory and `inventory.manage`
in addition to employees who should record changes. The API independently checks both permissions after obtaining the
school write lock. Parent and student portal identities are not inventory operators.

## Workflow

- Add vendors with a unique school code, display name and optional contact details. Do not put bank or payment
  credentials into these fields. Deactivation keeps all history, but prevents selecting a vendor for a new record.
- Add an item with a stable school code and a named whole-unit basis (for example, one box or one piece). A low-stock
  hint compares current stock to the explicit reorder level. The quantity is always the sum of inventory movements;
  there is no editable stock balance. After recording a movement, changing the unit is blocked. Set up a different
  item to track a different unit.
- Record a receipt or issue with an exact positive whole number and a reason or an already-verified document reference.
  An issue that would make stock negative is refused and leaves no movement. A receipt may name an active vendor,
  but it does not create an expense or send payment. Correct an entry using a linked, equal and opposite movement;
  two reversals of an original are not allowed, and the receipt/issue remains visible. A reversal that would make the
  available quantity negative is also refused, so the operator must first reconcile the underlying transactions.
- Register assets as individually tagged equipment. An available asset may be assigned to one active staff member,
  sent to maintenance, or retired with a reason. An assigned asset must be released before maintenance or retirement.
  Every lifecycle transition records the previous and resulting holder and state. A retired asset is final and is not
  deleted. An employee becoming inactive does not retroactively change who holds the asset; record the release explicitly.
- The server derives the movement date in the school timezone. Reports name the actors and linked vendors/staff using
  their current display names; historical identity is retained by stable IDs. Do not treat inventory quantities as
  accounting balances or use this module to transfer money.

## API

All endpoints use the current first-party session under `/api/v1/inventory`. Read endpoints are paginated and return
`data` with pagination metadata. Catalog search uses code/name; staff options use employee number/name.

| Method and path | What it does |
| --- | --- |
| GET, POST `/{vendors,items,assets}` | List or create a scoped record. |
| PATCH `/{vendors,items,assets}/{id}` | Change metadata using the last seen `expected_version`. |
| GET `/staff-options` | Select active staff without granting HR access. |
| GET, POST `/items/{id}/movements` | View the current stock and its movement ledger, or post a receipt, issue or linked reversal. |
| GET `/assets/{id}/history` | View asset status and assignment history. |
| POST `/assets/{id}/actions` | Assign, release, send to maintenance, return to service or retire; checks the last seen asset version. |

Movement and asset action POSTs require a UUID `request_key`. The same operator and identical request get back the
original record on replay; a different payload or operator using that key is rejected. Keep the original payload
and key if the response is uncertain. Do not automatically replay with a new key. The stock ledger serializes
writes under a school lock and does not permit deletes or direct balance edits. Keep a backup before applying the
inventory migration: its down migration will not remove a populated ledger.
