# D-1c: Safe Errors on the Remaining Pages (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Authorization | Owner, 2026-11-17: D-1c (one task, rebuild line only). Student Portal is frozen; security fixes allowed. |
| Branch / base | `fix/d1c-safe-errors` from `rebuild/future-payment-system` `18c2ce6`. That branch was fast-forwarded first from `69fd397` to `18c2ce6` (D-1b plus its answers); no force, nothing to `main`. |
| Not in this task | The normalized-reference index migration (separate, later) |

## Changes

All three pages use small response builders in `PaymentSafeError` (D-1b). The detail always goes to the server log as `[payment:<context>] correlation_id=… class=… driver=… message=… at file:line`. The user gets a short reference, which is the first 8 characters of that correlation id.

| Page | Before | After | Other behaviour |
|---|---|---|---|
| `modules/student-portal/api/cancel-payment.php` (frozen) | `catch (Exception)` → 500 `SERVER_ERROR` with **raw `$e->getMessage()`** | `catch (Throwable)` → `PaymentSafeError::studentJsonFailure()`: same 500 and `SERVER_ERROR`, message *"Something went wrong. Nothing was saved. Please try again. Reference: XXXXXXXX."*, plus a `reference` field | Unchanged. The early 404/403/400/409 responses are untouched. |
| `modules/student-portal/api/resume-payment.php` (frozen) | `die("Error processing resume payment: " . raw message)` | `catch (Throwable)` → `die(PaymentSafeError::studentTextFailure(…))`: *"Error processing resume payment: Something went wrong… Reference: XXXXXXXX."*, HTML-escaped | Unchanged. The other `die()` messages are fixed texts, not exception text, and are untouched. |
| `modules/payment/api/accounting/import-bank-statement.php` | `PDOException` → 500 fixed text (no reference); any other `Exception` → 400 **raw message** | `catch (Throwable)` → `PaymentSafeError::bankImportFailure()`: database error → **500** "The statement could not be saved. Please try again. Reference: …" (deadlock or 1020 → the busy message + reference); other failures → **400** | Same statuses as before. |

`catch (Throwable)` replaces `catch (Exception)` on all three pages, so a PHP `Error` (for example a `TypeError`) also gets the safe response instead of a PHP fatal.

**One judgement call (please confirm).** For the bank import, the task said "same for non-PDO exceptions" (generic text). I kept the import's own messages written for Accounting. They pass the same vetted rule the owner approved for the cashier pages in D-1b: plain `Exception`/`RuntimeException`/`InvalidArgumentException`/`DomainException`, at most 300 characters, with no SQL, driver, or file text.
- **The kept messages:** "This bank statement has already been uploaded.", "Unsupported AUB CSV columns…", "…invalid date, time, reference or amount…", "…incomplete transaction row…", "No new AUB transactions were found…".
- **Why:** they tell Accounting why the file was refused. A generic message would leave them guessing, with no way to fix the file.
- **Everything else is generic with a reference:** PHP errors, `ValueError`, runtime text containing SQL, and wrapped database errors.
- **If you want strict generic here too,** it is a one-argument change (`forUser(..., false)`).

The Student Portal pages are strictly generic, as asked. Even their own PayMongo `RuntimeException` texts are no longer shown, because they can carry gateway details.

## Tests

| Test | Result |
|---|---|
| **New `tests/payment-safe-error-pages-regression.php`** (no database) | **PASS 41** (32 + 9 added after the owner check below) |
| Part 1, wiring | Each page loads `PaymentSafeError` and uses its builder; no `$e->getMessage()` anywhere in the three pages; the final catch is `catch (Throwable $e)` |
| Part 2, cancel-payment | SQL error, deadlock, PayMongo error with an `sk_test_` string, `TypeError` with a file path: all give 500 `SERVER_ERROR`, a generic message, a reference, and no raw text |
| Part 2, resume-payment | Same four cases plus `<script>` text: generic, escaped, with a reference |
| Part 2, bank import | SQL error → 500 generic + reference. Deadlock → 500 busy + reference. The three Accounting messages are kept (400). `TypeError`, `ValueError`, runtime text with `SQLSTATE`, and a wrapped database error → generic + reference, no raw text. |
| Part 2, server log | The full detail ("Unknown column 'payment_intent'…") is in the log under `correlation_id=…`, and the reference shown to the user is the start of that id |
| **Mutation check** | With `studentJsonFailure()` changed to return `$e->getMessage()`, the test **fails** ("cancel-payment (SQL error): generic message with a reference, no raw text"). The file was restored byte-for-byte (`cmp`). |
| **Full suite** on MariaDB 11.8.8, `innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00` | **SUITE PASS 10/10**: service 165, lock order 8/8, concurrency, API 60, catalogue 47, schedule 50 (races 10/10), copy 22, published 45 (4,856/4,856), D-1 16 (API race 10/10), D-1b 18 (walk-in 20/20, sale 20/20, 40 OR numbers gapless) |
| Fee Setup backend ×3 | PASS 55 ×3 |
| **All other non-database tests** | **60 PASS, 0 FAIL.** 4 BLOCKED: the payment-history export tests need a `payment_history_test` DSN that is not set up here. This was already the case and is unrelated to this task. |

**Not tested end to end over HTTP.** The pages need a signed-in session and, for the student pages, a real pending PayMongo payment. The tests instead cover the exact response builders the pages call, plus the source wiring, so what the user receives is checked directly.

## Owner check (2026-11-17): CSV column names in bank-import messages

**Confirmed: no CSV column name or other file content is echoed, so nothing from the file can be injected as HTML.**
- **Server side.** Every message `BankReconciliationService` throws is a fixed literal (lines 18, 27, 40, 50, 81, 103, 107). The "Unsupported AUB CSV columns" message lists the *expected* names (Date, Time, Reference, Description, Amount) as fixed text. It never includes the columns found in the uploaded file, any cell value, or the file name.
- **Transport.** The body is built with `json_encode` and sent as `Content-Type: application/json`. The browser does not render it as a page.
- **Client side.** `bank-reconciliation.php` shows the message with `showAlert()`. That function inserts it with `document.createTextNode(message)` (line 239), so any text, even `<script>`, is displayed as text and never parsed as HTML. No `innerHTML` assignment uses the message.
- **Locked by test.** `tests/payment-safe-error-pages-regression.php` now checks two things:
  - every service throw is a fixed string literal, with no variable or concatenation;
  - the page uses `createTextNode`, not `innerHTML`, for the message.

  A future change that echoes file content, or switches to `innerHTML`, fails the test.

Note: the page shows this message in a Bootstrap alert, which is the legacy pattern. Moving it to a pop-up is a UI task that was not done here (CLAUDE.md §14).

## Remaining raw-text locations after D-1c (from the D-1b scan)

Only LOW items remain. They are messages of our own validation or domain exceptions, with database errors already mapped to fixed text:
- `managed-assessment.php:24`
- `managed-billing-runs.php:35–36`
- `officer-dashboard.php:6`
- `mis_admin/payment-users.php:117`
- `mis_admin/security-monitoring.php:56`
- `collection-reporting-integrated.php:67`
- `accounting_admin/dashboard.php:36`

No change was made to these.

## Files

| File | Change |
|---|---|
| `modules/payment/includes/PaymentSafeError.php` | `forUser(…, $allowValidationMessage)`; new `studentJsonFailure()`, `studentTextFailure()`, `bankImportFailure()` |
| `modules/student-portal/api/cancel-payment.php` | Safe 500 response (security fix in the frozen module) |
| `modules/student-portal/api/resume-payment.php` | Safe text on failure (security fix in the frozen module) |
| `modules/payment/api/accounting/import-bank-statement.php` | Safe responses; same statuses |
| `tests/payment-safe-error-pages-regression.php` | New |

No schema change, no migration, no data change. Production is untouched; this reaches production only through a later approved deploy.
