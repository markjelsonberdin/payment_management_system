# Payment Permission Catalog — Source-Derived Draft

**Status:** Draft only, extracted from current `includes/authentication.php` on 2026-10-27. Not an approved RBAC matrix. Runtime Core `role_permissions` grants and revocations were not exported.

## Current hard-coded role ceilings

| Role | Current permission bundle |
|---|---|
| MIS Admin | `payment.mis_overview`; `payment.permissions.manage`; `payment.security.view`; `payment_users.view/create/update/role.assign/activate/deactivate/unlock/password.reset`; `integration.paymongo.manage`; `integration.ocr.manage` |
| Accounting Admin | `fee.view/manage/activate`; `academic_term.manage` (FS-T5b); `billing.individual.review`; `billing.bulk.view`; `ledger.view/export`; `ar.view`; `report.view`; `report.admin_dashboard.view` (RE-1); `report.export`; `school_sales.catalog.view/manage/activate` |
| Accounting Officer | `billing.individual.process/review`; `billing.bulk.create/preview/process/retry/resume/view`; `ar.view`; `ledger.view/export`; `payment.concern.view/evidence.review/decision/verify`; `payment.reconciliation.view/process/import`; `report.view` |
| Cashier | `payment.collection`; `payment.walkin_history`; `payment.school_sales`; `payment.cashier_dashboard`; `billing.individual.review` |

**RBAC-EV update (2026-11-30, SPEC-02 rev 5):**
- **R-4:** `billing.bulk.approve`, `payment.verify`, `ar.manage` and `payment.reconciliation.exception.approve` are retired from the Accounting Admin bundle and are in no bundle. They stay declared not implemented and on the explicit-grant list, so a stray Core grant row can never enable them. The alias `payment.managed_bulk_approve` still maps to `billing.bulk.approve` and therefore always denies.
- **RE-1:** new `report.admin_dashboard.view`, Accounting Admin bundle only, no explicit-grant row needed. It gates the Accounting Admin dashboard (page and JSON refresh) and its menu entry, together with `report.view`. The Officer, who has `report.view`, cannot open the Admin dashboard.
- **RE-2:** Core grant rows of the retired permissions are removed by the forward migration `database/migrations/payment-retired-permission-grants-*` (dev and test Core only; production under G0). The seed `pms_core_schema.sql` no longer creates them.
- Officer row corrected to the code: `payment.discount` is in no bundle (the earlier draft listed it).
- Tests: `tests/payment-rbac-matrix-spec02-regression.php` (every SPEC-02 §5 cell) and `tests/payment-rbac-api-spec02-mariadb-regression.php` (API level).

## Effective authorization behavior observed

- A DB grant cannot exceed the role bundle; unknown or unimplemented capabilities fail closed.
- Effective grants are read from Core `role_permissions`. DB errors deny access.
- Explicit Core rows can revoke ordinary bundle permissions. The following currently require an explicit positive grant: reconciliation view/process/import; concern evidence review/decision/verification; ledger export; fee activation; academic term management (`academic_term.manage`, FS-T5b, 2026-11-14: opening, closing, and archiving terms are permanent); report export; and the four retired permissions (RBAC-EV, defence in depth: they are also in no bundle and not implemented).
- Permission aliases are canonicalized before lookup; conflicting alias grants are resolved conservatively by `ORDER BY granted ASC LIMIT 1`.
- `superadmin` is not a Payment role bundle and does not inherit Payment financial permissions. The regression suite includes a negative check. Any future technical-only access needs an explicit decision.

## Items requiring owner sign-off

- Exact action-level read/create/approve/post/reverse/administer definitions and row scopes.
- ~~Accounting Admin dashboard currently requires `billing.bulk.approve` and `report.view`; decide whether a separate dashboard-read permission is required.~~ **Decided (RE-1 = A, 2026-11-29):** `report.admin_dashboard.view` + `report.view`; implemented in RBAC-EV.
- Superadmin technical access, if any, and explicit separation from all financial actions.
- Maker/checker requirements and Cashier own-shift boundaries.
- Actual Core explicit grants/revocations, which require a controlled export from the authorized environment.
