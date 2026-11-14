# Payment Permission Catalog — Source-Derived Draft

**Status:** Draft only, extracted from current `includes/authentication.php` on 2026-10-27. Not an approved RBAC matrix. Runtime Core `role_permissions` grants and revocations were not exported.

## Current hard-coded role ceilings

| Role | Current permission bundle |
|---|---|
| MIS Admin | `payment.mis_overview`; `payment.permissions.manage`; `payment.security.view`; `payment_users.view/create/update/role.assign/activate/deactivate/unlock/password.reset`; `integration.paymongo.manage`; `integration.ocr.manage` |
| Accounting Admin | `fee.view/manage/activate`; `academic_term.manage` (FS-T5b); `billing.individual.review`; `billing.bulk.view/approve`; `payment.verify`; `ledger.view/export`; `ar.view/manage`; `payment.reconciliation.exception.approve`; `report.view/export`; `school_sales.catalog.view/manage/activate` |
| Accounting Officer | `billing.individual.process/review`; `billing.bulk.create/preview/process/retry/resume/view`; `ar.view`; `payment.discount`; `ledger.view/export`; `payment.concern.view/evidence.review/decision/verify`; `payment.reconciliation.view/process/import`; `report.view` |
| Cashier | `payment.collection`; `payment.walkin_history`; `payment.school_sales`; `payment.cashier_dashboard`; `billing.individual.review` |

## Effective authorization behavior observed

- A DB grant cannot exceed the role bundle; unknown or unimplemented capabilities fail closed.
- Effective grants are read from Core `role_permissions`. DB errors deny access.
- Explicit Core rows can revoke ordinary bundle permissions. The following currently require an explicit positive grant: reconciliation view/process/import/exception approval; concern evidence review/decision/verification; ledger export; fee activation; academic term management (`academic_term.manage`, FS-T5b, 2026-11-14: opening, closing, and archiving terms are permanent); report export.
- Permission aliases are canonicalized before lookup; conflicting alias grants are resolved conservatively by `ORDER BY granted ASC LIMIT 1`.
- `superadmin` is not a Payment role bundle and does not inherit Payment financial permissions. The regression suite includes a negative check. Any future technical-only access needs an explicit decision.

## Items requiring owner sign-off

- Exact action-level read/create/approve/post/reverse/administer definitions and row scopes.
- Accounting Admin dashboard currently requires `billing.bulk.approve` and `report.view`; decide whether a separate dashboard-read permission is required.
- Superadmin technical access, if any, and explicit separation from all financial actions.
- Maker/checker requirements and Cashier own-shift boundaries.
- Actual Core explicit grants/revocations, which require a controlled export from the authorized environment.
