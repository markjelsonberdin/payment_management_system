# P0-C — RBAC Permission Analysis

**Date:** 2026-10-27
**Scope:** Static source review of local checkout; no database queried.
**Approval state:** Draft for MIS and Accounting sign-off. This is not an approved role matrix. G0 remains **NOT APPROVED**.

## Executive findings

1. Payment permissions are implemented as a hard-coded role ceiling plus optional Core `role_permissions` rows. A grant cannot exceed the role bundle; an explicit false revokes a normal capability; missing rows fall back to the bundle except for a defined high-risk set that requires an explicit positive row. A Core DB lookup failure denies access.
2. All four application roles have distinct source-defined bundles. These are ceilings, not proof of effective production grants. No Core role-permission rows were inspected for this task.
3. `accounting_admin/dashboard.php` loads read-only report data from `AccountingReportingPageService`, but requires both `report.view` and `billing.bulk.approve`. No approval action is performed by this page; repository-wide search found `billing.bulk.approve` in the role bundle, this dashboard gate, aliases/tests/docs, and no distinct approval handler in the current Payment routes. This is unnecessary coupling for a read-only dashboard unless an owner identifies an unlocated approval action.
4. The role catalog includes declared but explicitly unavailable capabilities: `ar.view`, `ar.manage`, `payment.verify`, `billing.bulk.resume`, `payment.reconciliation.process`, and `payment.reconciliation.exception.approve`. These must not be treated as usable permission grants. The matrix service reports them unavailable/not editable; effective checks fail closed.
5. Multiple high-impact capabilities are in role ceilings but require explicit Core grants: reconciliation operations, concern evidence/decision/verification, `ledger.export`, `fee.activate`, and `report.export`. Any deployment with missing explicit rows will deny those operations even if the role bundle includes them.

## Verified authorization algorithm

Source: `includes/authentication.php` (`paymentRolePermissionBundles`, `paymentCapabilityImplemented`, `paymentEffectivePermission`, `paymentPermissionDecision`, `paymentRoleAllowsPermission`, `requirePaymentPermission`), `modules/payment/includes/PaymentPermissionMatrixService.php`, and `PaymentPermissionManagementService.php`.

- Normalize role and permission alias to canonical keys.
- Reject permissions not in the role's hard-coded ceiling.
- Reject capabilities marked unimplemented.
- Query Core `role_permissions` using canonical key and registered aliases. Among matching rows, the SQL orders `granted ASC LIMIT 1`, so any matching deny wins over an allow.
- If there is no explicit row, use the role ceiling except for permissions that require explicit positive grant; those fail closed.
- Any unavailable Core permission lookup returns deny.
- The matrix-management workflow limits grants to the source role ceiling and implemented capabilities. MIS Admin is required to mutate the matrix. Some MIS controls are protected from revocation in that workflow.
- Route guards still add independent controls: authentication, method allowlists, CSRF, active actor validation, object scope, feature availability and webhook signature as applicable.

The [verified permission matrix](00-baseline/VERIFIED_PERMISSION_MATRIX.csv) expands all 55 role-permission ceiling assignments with route/method hints, actions, scope, explicit-grant behavior, aliases, and evidence status. “Verified” means source-defined only; effective live grants are unknown.

## Current source-defined role boundaries

| Role | Current ceiling, grouped by domain | Notable source behavior |
|---|---|---|
| MIS Admin | Payment overview; permission administration; Payment security monitoring; Payment staff account lifecycle; PayMongo and OCR configuration | Technical/security authority. No source ceiling for billing processing, fee changes, payment collection, ledger, reports, or catalog management. Account-management routes repeat operation-specific permissions. |
| Accounting Admin | Fee view/manage/activate; individual billing review; bulk billing view/approve; payment verify; ledger view/export; AR view/manage; reconciliation exception approval; report view/export; sales-catalog view/manage/activate | Financial configuration and oversight. Several declared permissions are currently unavailable; fee activation and exports need explicit grant rows. Dashboard has extra `billing.bulk.approve` dependency. |
| Accounting Officer | Individual billing process/review; bulk create/preview/process/retry/resume/view; AR view; discount; ledger view/export; concerns view/evidence/decision/verify; reconciliation view/process/import; report view | Operational processing. `ledger.export`, concern decisions/evidence and reconciliation capabilities have explicit-grant gates. Several declared items are unavailable. Confirm whether this is intended delegated authority. |
| Cashier | Payment collection; walk-in history; school-sales checkout; cashier dashboard; individual billing review | Front-desk operations. Role-specific cashier scopes exist in payment history/export services, but own-shift restrictions are not universal or proven by the bundle itself. |

The exact permission keys and route paths are in the CSV. A role ceiling of “allowed” does not by itself show an explicit Core row or prove the route has correct object scope.

## Route/action mapping summary

| Domain | Current route/action examples | Source guards and scope notes |
|---|---|---|
| MIS overview/security | `pages/mis_admin/dashboard.php`, `pages/mis_admin/overview.php`, `api/mis_admin/overview.php`, `pages/mis_admin/security-monitoring.php`, `api/mis_admin/security-monitoring.php` | `payment.mis_overview` / `payment.security.view`; API rechecks auth/permission; security data is scoped to managed Payment roles. MIS actor checks apply to selected integration/account operations. |
| MIS staff/integrations | `api/mis_admin/payment-users.php`; PayMongo and OCR settings/test APIs | `payment_users.view` plus create/update/assign/activate/deactivate/unlock/reset action permissions; integrations use `integration.paymongo.manage` or `integration.ocr.manage`, POST and CSRF where mutating; PayMongo actor is re-read as active MIS Admin. |
| Fee policy/setup | `pages/accounting_admin/payment-fee-policy.php`, `pages/accounting/fee-setup-configuration.php`, `api/accounting/fee-setup.php` | `fee.manage` for fee-policy write; `fee.view` for setup read; action-specific `fee.manage` or `fee.activate`, with CSRF/method checks. Activation requires explicit grant. |
| Billing / managed runs | `pages/accounting/student-billing-invoicing.php`, `api/accounting/managed-assessment.php`, `api/accounting/managed-billing-runs.php` | Individual process; managed actions split across bulk preview/create/process/retry/view permissions. Mutations are POST/CSRF. No current approval action route was located for `billing.bulk.approve`. |
| Cashier collection/history | cashier collection page and cashier APIs; walk-in history and export | Collection/dashboard/history permissions; authenticated student lookup; cashier history service applies cashier-specific actor scope in relevant paths. Confirm own-shift policy across all exports/read routes. |
| Ledger/reports | accounting ledger/history, integrated reporting, report export | `ledger.view` / `report.view`; exports require `ledger.export` or `report.export`. Review row-level scope and student PII disclosure on export. |
| Concerns/evidence | `pages/accounting/payment-concern-portal.php`, `api/accounting/ocr-scan-concern.php`, `api/accounting/view-receipt.php` | View permission separated from decision/verify/evidence review; evidence endpoints use `PaymentSecurityService::ensurePaymentAccess` scoped to concern; OCR/receipt access also require explicit evidence grant. |
| Reconciliation | `pages/accounting/bank-reconciliation.php`, `api/accounting/import-bank-statement.php` | View/import separated; import is POST+CSRF and object/context checked. Several ceiling capabilities are unavailable pending implementation. |
| School sales catalog | Accounting catalog page/API and cashier catalog/checkout | Separate catalog view/manage/activate from cashier `payment.school_sales`; feature flags and action permissions apply. Catalog controller/service receives and checks permissions. |
| PayMongo | Student channel list/create QR APIs and external webhook | Student APIs use Core student auth/module access and linked-student resolution; create is POST+CSRF. Webhook uses signed raw payload, environment-specific HMAC and idempotency; not staff RBAC. |

This summary is not a substitute for the full route matrix. Runtime and database-backed grants were not inspected.

## Findings: coupling, conflicts, and gaps

### Accounting Admin dashboard coupling

`pages/accounting_admin/dashboard.php` calls only the reporting service to render its dashboard or JSON refresh. Its route separately requires `billing.bulk.approve` and `report.view`. `report.view` matches the read/report function. `billing.bulk.approve` does not: it is a high-risk operational permission and is not used by a distinct approval handler in the current source search. Recommend removing this requirement from the dashboard in a separately authorized implementation change, or defining and documenting an actual approval workflow that justifies it. Do not change code as part of P0-C.

### Declared but unavailable permissions

`paymentCapabilityImplemented()` explicitly disables the six permissions listed above. Some appear in role bundles and the permission catalog, and may appear as protected/unavailable rows in the admin matrix. Treat them as capability gaps, not operational authority. Confirm product intent and implementation ownership before exposing any of them.

### Alias/duplicate behavior

Legacy aliases map to canonical keys, including old billing, fee setup, ledger, concern, managed bulk, analytics, integration and user-management keys. `payment_users.reset_password` maps to `payment_users.password.reset`. The matrix service canonicalizes rows and reports duplicate role/canonical-permission combinations; if duplicate alias/canonical rows conflict, any deny wins. The actual Core rows and any collisions are unknown because no DB query was made.

### Ambiguous or missing source definitions

- `payment.verify` is included in Accounting Admin but capability is marked unimplemented; identify whether this key is obsolete or intended for a future verification route.
- `billing.bulk.resume` is in Accounting Officer ceiling but marked unavailable; no evidence establishes an active resume path.
- `ar.view` and `ar.manage` have no complete enforcement path according to implementation catalog.
- `payment.reconciliation.process` and `payment.reconciliation.exception.approve` are declared but unavailable; Accounting Officer/Admin inclusion may mislead administrators.
- `billing.bulk.approve` currently gates the dashboard despite no current approval action route.
- Accounting Admin has report/ledger exports in its ceiling, while explicit grant rows are required; policy should confirm both data scope and dual-control expectation.
- Cashier bundle permits individual billing review and school-sales checkout; caller/service boundaries need confirmation for student scope and cashier-shift scope.
- Core `superadmin`/`sms_admin` module administration is a separate Core concept. It is not a Payment role bundle and does not grant Payment financial permission via the effective guard.

## Least-privilege recommendations for approval

1. MIS Admin: technical configuration, Payment personnel lifecycle and security monitoring only; no student financial processing, fee policy, posting, approval, reconciliation or report export by role ceiling.
2. Accounting Admin: policy/fee configuration, accounting review, authorized reports and catalog governance. Keep it out of routine collection/posting. Remove dashboard bulk-approval coupling unless a real route requires it. Confirm report/ledger export scope and explicit grants.
3. Accounting Officer: operational billing and authorized reconciliation/concern actions only. Keep fee activation, fee policy, user administration and final exception approval outside its boundary. For every sensitive action, require explicit grant and dual-control where policy requires it.
4. Cashier: collection, cashier dashboard, walk-in history and allowed school-sales checkout. Restrict records and exports to assigned cashier/shift where supported; no fee setup, assessment generation, approval, reconciliation, role management or student-wide reporting.
5. Payment superadmin: no implicit finance authority. Any break-glass technical role should be separately named, explicit, MFA-protected, time-limited, audited, and unable to post/allocate/approve/alter fees by default.

These are recommendations only; obtain MIS and Accounting approval before any code or grants change.

## Evidence limitations and G0 blockers

- No Core `role_permissions` rows were read; effective permissions per deployed role are unknown.
- No deployed source SHA, web route reachability, or HostForge runtime permission test was available.
- Exact object-level/row-level scopes, cashier shift assignments, export fields, and some delegated service checks remain to be validated.
- No owner-approved permission catalog, maker/checker policy, Payment superadmin policy, or dashboard access decision exists.
- Do not mark G0 passed. No code/database/configuration changes were made.
