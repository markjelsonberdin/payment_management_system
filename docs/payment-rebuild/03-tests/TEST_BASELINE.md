# Regression Baseline — Initial Safe Local Run

**Date:** 2026-10-27  
**Checkout:** `codex/hostforge-image-optimization` at `4447a59a28499a51e01409dd404366d8e5df18ae`  
**Runtime:** PHP CLI 8.2.12.  
**Environment:** local CLI; selected tests use SQLite in-memory or isolated session storage. No application or production database connection was requested or used by these tests.

## Executed

| Test | Result | Notes |
|---|---|---|
| `payment-accounting-role-matrix-regression.php` | PASS, 231 checks | Session cleanup passed. |
| `payment-rbac-enforcement-remediation-regression.php` | PASS, 24 checks | Initial default-path run warned because sandbox PHP could not write `C:\xampp\tmp`; a second run with a unique process-only writable temp session path passed 24 checks without warnings. See [warning investigation](../TEST_WARNING_INVESTIGATION.md). No application session security setting was changed. Normal XAMPP/HostForge runtime still needs separate verification. |
| `payment-allocation-integrity-regression.php` | PASS, 24 assertions | Uses SQLite in-memory fixtures. |
| `payment-paymongo-webhook-signature-regression.php` | PASS, 5 assertions | Uses SQLite in-memory fixture and process-local test secrets. |

## Not run / pending

- Full regression suite and database-backed accounting reports, cashier concurrency, migration, restore, and trigger tests.
- No safe dedicated MariaDB `_test` DSN/client was configured; no live or local application DB was queried or modified.
- No browser visual/DOM baseline or four-role UAT was performed.
- This is an initial subset, not the complete P0-F baseline or G0 approval.

## P0-G rerun — 2026-10-27
The four tests in the initial baseline were rerun during P0-G: role matrix PASS 231, RBAC enforcement PASS 24, allocation integrity PASS 24, webhook signature PASS 5. RBAC enforcement first emitted a PHP session path permission warning on the default sandbox path; it passed cleanly when rerun with a unique temporary session.save_path scoped to the PHP process. No application session settings were changed. See ../REGRESSION_BASELINE_REPORT.md and ../TEST_COVERAGE_MATRIX.csv. These are local CLI results only; no staging or production tests were run.

