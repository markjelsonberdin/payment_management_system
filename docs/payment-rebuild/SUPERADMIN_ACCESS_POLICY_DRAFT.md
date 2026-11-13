# Payment Superadmin Access Policy — Draft

**Decision status:** Proposed for MIS, Accounting, and Security approval; not implemented.
**G0:** NOT APPROVED.

## Current source behavior (verified locally)

- `paymentRolePermissionBundles()` defines only `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`.
- Core role normalization recognizes `superadmin` (and `sms_admin` as an administrative role), but neither receives a Payment role bundle.
- `paymentRoleAllowsPermission()` returns false for permissions outside a role's bundle. `paymentEffectivePermission()` also fails closed if the Core permission lookup is unavailable and checks the role ceiling before considering a database grant.
- The local regression `payment-accounting-role-matrix-regression.php` contains negative assertions that Core `superadmin` does not receive Payment billing, bulk approval, fee management, Payment user management, or school-sales catalog access. This is test/source evidence, not a live environment check.
- Core superadmin privileges for Core modules remain governed by Core's separate module/admin controls. They must not be conflated with Payment financial permission.

## Proposed policy

1. No automatic or inherited Payment permissions for Core `superadmin`, `sms_admin`, generic `admin`, or legacy `finance` / `payment_admin` roles.
2. No Payment superadmin should post/collect payments, allocate/reverse, alter fee policy/setup, approve billing/reconciliation exceptions, or export financial/student data by virtue of being superadmin.
3. If operational support needs a break-glass Payment technical capability, define a separate explicit capability and named role only after owner approval. Limit it to non-financial diagnostics/configuration required for support; require MFA, reason/ticket, time-bounded elevation, immutable audit actor/source, and post-use review.
4. Keep MIS Admin and Payment superadmin distinct. MIS Admin's current technical/configuration ceiling is not a hidden financial override.
5. Authentication or permission-store outages must deny access to protected Payment routes. No emergency fallback based solely on Core role name or UI visibility.
6. Use two-person review for any future action that can create a financial posting, alter balances/allocations, change a fee policy, or approve exceptions. Do not use a break-glass identity to bypass those controls.

## Decisions needed

- Does Core superadmin need read-only access to Payment operational health? If yes, list exact non-financial fields/routes and redact student/financial identifiers.
- Does MIS need a separate break-glass technical role, or is existing MIS Admin sufficient?
- Who can grant/revoke emergency elevation, how long may it last, and who reviews the audit record?
- Are exports considered financial authority and therefore excluded from support roles?
- Which Core identities count as generic administrators (`superadmin`, `sms_admin`, aliases) and must be denied explicitly?

No grant changes, code changes, or production role assignments are authorized by this draft.
