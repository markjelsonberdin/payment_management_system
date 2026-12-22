# Regression Baseline Report — P0-G

**Date:** 2026-10-27. **Scope:** local test inventory and safe subset rerun. G0 NOT APPROVED.

Historical baseline in `03-tests/TEST_BASELINE.md` reported 231 RBAC role-matrix checks, 24 RBAC enforcement checks, 24 allocation assertions, and 5 webhook signature assertions. Those counts are historical until rerun. During this task, all four suites were rerun with the same results on local PHP CLI 8.2.12:

- `payment-accounting-role-matrix-regression.php`: PASS, 231 checks; isolated session cleanup passed.
- `payment-rbac-enforcement-remediation-regression.php`: PASS, 24 checks on clean rerun. Initial run warned because sandbox default `C:\xampp\tmp` was not writable. Rerun used a unique process-only temporary `session.save_path`; no application setting changed.
- `payment-allocation-integrity-regression.php`: PASS, 24 SQLite in-memory assertions.
- `payment-paymongo-webhook-signature-regression.php`: PASS, 5 assertions using SQLite fixture and process-local test secret.

No MariaDB/application DB, production data, external API, PayMongo, Registrar, or Google Vision was accessed. No staging or production test was performed.

The 53-row test inventory is `TEST_COVERAGE_MATRIX.csv`. It includes billing/assessment, payment, cashier/sales/receipts, accounting/reporting, webhook, OCR, REST/security, and DB suites. Unrun tests include MariaDB integration and preflight files that can write synthetic records, test database-backed reporting, concurrency, browser/DOM, OCR integration, and deployment/UAT checks. Each requires safety/guard review and an isolated environment before execution.

Remaining gaps: integrated four-role browser tests; session ID rotation/cross-app logout; full object-level access route matrix; MariaDB trigger and concurrency behavior; end-to-end refund/reversal; API timeout/retry/auth contracts; scheduler/outbox execution; HostForge runtime parity; complete no-unintended-financial-mutation evidence. This is not staging readiness or G0 approval.
