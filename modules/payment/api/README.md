# Payment Module Web Portal AJAX APIs (`modules/payment/api/`)

This directory strictly serves **authenticated Staff Web Portal UI calls** (PHP Session + CSRF token + Server-Side RBAC via `requirePaymentPermission` / `paymentEffectivePermission`).

> **Separation Rule:** External cross-group REST integrations (Student Portal, Registrar, Enrollment, SMS2 Core) MUST NOT call files in this folder. They enter strictly through `/api/v1/*` (`api/v1/controllers/*`) using HMAC-SHA256 `S0-7` service authentication. Inter-service microservice contracts enter strictly through `/internal/v1/*` (`internal/v1/controllers/*`).

## Folder Separation

| Directory / Group | Security Boundary | Endpoints |
|---|---|---|
| `accounting/` | Accounting Admin, Manager, Officer (`CSRF` + granular RBAC) | `academic-terms`, `fee-catalog`, `fee-schedule`, `fee-setup` (read-only), `published-schedule-billing`, `ready-to-bill` (OR-05), `billing-corrections` (OR-03), `financial-position-asof`, `payment-concern-workspace`, `ocr-scan-concern`, `bank-reconciliation`, `import-bank-statement`, `school-sales-catalog`, `school-sales-categories`, `school-sales-inventory`, `school-sales-reports`, `officer-dashboard`, `view-receipt` |
| `cashier/` | Cashier + Manager Oversight (`CSRF` + granular RBAC) | `school-sale-voids` (OR-04), `school-sales-daily-closing` (SS-BR-11) |
| `mis_admin/` | MIS Admin Technical Portal (`CSRF` + `mis_admin` RBAC) | `overview`, `payment-users`, `role-permissions`, `role-permission-update`, `security-monitoring`, `paymongo-credential`, `ocr-status`, `ocr-test-connection` |
| `paymongo/` | PayMongo Gateway & Signed Webhooks | `create-qr-payment`, `create-checkout`, `channels`, `available-channels`, `status`, `test-connection`, `webhook` (HMAC-SHA256 PayMongo signature verified) |
| Root portal helpers | Legacy/Shared Portal Read & Export Endpoints | `cashier-dashboard-data`, `cashier-school-sales-catalog`, `cashier-student-search`, `fetch_cash_sale_student`, `fetch_collection_billing`, `payment-admin-dashboard-data`, `search-student`, `export-history`, `export-accounting-collections`, `export-cashier-history`, `payment-webhook` |
