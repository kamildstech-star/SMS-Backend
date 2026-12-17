# Phase 9 API contract

Endpoints are under `/api/v1`, require an active first-party Sanctum session, and derive school scope from that session. Requests that change state require CSRF. Private JSON and PDFs are not cacheable. Existing Phase 1–8 routes are unchanged.

Create and transition responses wrap the resource as `{"data": ...}`. Paginated reads return `data` and `meta`; the catalog arrays and report summary use the ordinary data envelope. Validation returns 422. Missing or out-of-school records return 404, missing permission 403, stale versions and conflicting state 409.

| Method and path | Request/filters and behavior |
| --- | --- |
| GET /hr/departments, /hr/designations, /hr/leave-types | Read the corresponding catalog with its domain read grant. |
| POST /hr/{catalog}; PATCH /hr/{catalog}/{id} | Set `name`, `code`, and optional `is_active`; catalog codes are unique within the school. |
| GET /hr/staff | Search using `q`, `page`, and `per_page`. No salary amounts. |
| POST /hr/staff; PATCH /hr/staff/{id} | Set staff `name`, `employee_no`, `is_teaching_eligible`, `is_active`, optional `department_id`, `designation_id`, `hired_on`. Existing staff identity and account links are preserved. |
| GET /hr/attendance | Filter by `on` (school-local date); optional staff filter and pagination. |
| POST /hr/attendance | Record `staff_id`, `on` and `status` (present, absent, late, leave). Leave requires an applicable approved request. |
| PATCH /hr/attendance/{id} | Change `status` using `expected_version` and a `reason`. Previous values are retained. |
| GET /hr/leave-requests | Optional `staff_id`, `status`, pagination. |
| POST /hr/leave-requests | Request `staff_id`, `leave_type_id`, inclusive `starts_on`/ `ends_on`, and `reason`. |
| POST /hr/leave-requests/{id}/review | Separate reviewer supplies `expected_version`, `status` (approved/rejected), and `reason`. |
| GET /payroll/options | Bounded staff identity picker, optional `q`; includes school-local date/PKR. |
| GET /payroll/components | Optional `active` and pagination. |
| POST /payroll/components; PATCH /payroll/components/{id} | Create `code`, `name`, `kind` (allowance/deduction); edit `name`/ `is_active`. Old snapshot labels are retained. |
| GET /payroll/structures | Optional `staff_id` and pagination. |
| POST /payroll/structures | `staff_id`, first-day `starts_on`, exact integer `base_paisa`, and `items` of `component_id` and `amount_paisa`. Same-date edits append a revision with `expected_structure_id`. |
| GET /payroll/runs | Required `month` (YYYY-MM); optional `staff_id`, `status` and pagination. |
| POST /payroll/runs | `staff_id`, `month`; create the month's draft or return the existing same-month run. |
| GET /payroll/runs/{id} | Read the exact amount revision and payment status. |
| POST /payroll/runs/{id}/refresh, /submit, /finalize | `expected_version`; refresh applies only to drafts, and only a separate reviewer can finalize. |
| POST /payroll/runs/{id}/return | Independent reviewer supplies `expected_version` and `reason`; preserves the audit trail. |
| POST /payroll/runs/{id}/record-payment | `expected_version`, `paid_on`, `reference`; immutable evidence of external full payment, not a funds transfer. |
| GET /payroll/runs/{id}/payslip | Private PDF for finalized payroll only; separate payslip grant. |
| GET /payroll/report | Required `month`, optional `staff_id`; finalized count and totals for base, allowance, deduction, net, paid and outstanding, in integer paisa. |

The payroll period cannot end before a recorded hire date. Review a partial first month using approved, explicit salary terms: there is no automatic proration, unpaid-leave formula or advance recovery. Approval of leave does not itself create attendance or reduce salary. There is no post-finalization replacement, advance subledger or expense posting route in this phase. See [Phase 9 delivery](phase-9-delivery.md) for delegation and rollout boundaries.
