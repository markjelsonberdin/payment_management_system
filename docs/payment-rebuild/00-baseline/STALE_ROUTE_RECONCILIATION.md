# September Route Inventory Reconciliation — Static Path Comparison

**Compared:** supplied `route_inventory.csv` (September 2026 snapshot) against the current local checkout on 2026-10-27. This compares file paths only; a same-function replacement is not presumed without caller and behavior tests.

| September snapshot path absent in current checkout | Current candidate(s) | Assessment |
|---|---|---|
| `modules/payment/pages/accounting/payment-collection-portal.php` | `modules/payment/pages/cashier/payment-collection-portal.php` | Likely role-folder move; compare form actions, permissions, and cashier posting behavior. |
| `modules/payment/pages/accounting/walk-in-transaction-history.php` | `modules/payment/pages/cashier/walk-in-transaction-history.php` | Likely role-folder move; verify aliases and exports. |
| `modules/payment/pages/admin/collection-analytics.php` | `modules/payment/pages/accounting/collection-reporting-analytics.php`; `collection-reporting-integrated.php` | Candidate report routes, but not proven one-to-one. Verify current caller/navigation and permission. |
| `modules/payment/pages/admin/fee-setup-configuration.php` | `modules/payment/pages/accounting/fee-setup-configuration.php` | Likely role-folder move; validate Accounting Admin/Officer permission behavior separately. |
| `modules/payment/pages/admin/online-payment-integration.php` | `modules/payment/pages/mis_admin/online-payment-integration.php` | Likely role-folder move; confirm exact route and technical MIS authorization. |
| `modules/payment/pages/admin/payment-users.php` | `modules/payment/pages/mis_admin/payment-user-management.php` | Likely renamed/moved staff lifecycle UI; verify all actions and compatibility callers. |
| `modules/payment/pages/admin/transaction-history.php` | `modules/payment/pages/accounting/payment-history-ledger-system.php`; cashier history page | No single target established; history is now role-scoped. Trace old callers and data scope. |
| `modules/payment/api/dashboard-data.php` | `modules/payment/api/payment-admin-dashboard-data.php`; `modules/payment/api/mis_admin/overview.php` | No one-to-one target established; compatibility route is technical MIS data only. Confirm old clients are retired. |

Other September inventory entries may still exist by path but have changed behavior or guards; path presence alone does not validate them. The September inventory must remain historical evidence, not a current route specification.

## Still needed

- Search current links, JS `fetch` calls, rewrite rules, deployment logs, and HostForge registrations for each old path.
- Determine whether old aliases are externally called and classify as active, compatibility, or retired.
- Run route-specific authorization and UI behavior tests before removal or redirect.