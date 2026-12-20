> **2026-12-20 Remediation Progress (Phases 1–6 COMPLETE):** `V-00` (baseline reconciliation), **`V-01`** (100% closed & statically locked by `payment-s02e-v01-closed-regression.php`), **`V-03`** (Ledger contract enforced), **`V-04` write risk** (frozen Student Portal writes closed + `/api/v1/me/*` ready for external portal), **`V-06` service auth** (`S0-7` HMAC middleware wired on `/api/v1` & `/internal/v1`), **`V-07`** (Core notifications moved behind `/api/v1/notifications`), **`V-08` & `V-12`** (durable `service_event_outbox` + worker), **`V-09`** (settings split into 3 service-owned tables), and **`V-10`** (100% closed & statically locked by `payment-s03-v10-billing-closed-regression.php`) are **REMEDIATED & VERIFIED** on `full-fcking-rebuild-deadline-before-january`. Per ADR-001, `V-02` (Billing + Ledger co-deployment as Financial Core), `V-05` (cross-owner FKs during shared-DB phase), `V-11` (live Registrar sync), and `V-13` (Reporting extraction) remain intentionally co-deployed until post-integration extraction waves. See [`docs/roadmap/SMS2_PRE_JANUARY_ROADMAP.md`](../../roadmap/SMS2_PRE_JANUARY_ROADMAP.md).

# M0: Boundary Violations

This document lists every place where one context reads or writes another context's tables, every PHP class shared across contexts, the shared-session auth, and every outbound call, ranked by financial risk.

- **Source:** read-only scan of this branch (`87ba39a`) and `information_schema` on local dev. Every finding is **ACTUAL** unless marked otherwise.
- **Owners** come from the PROPOSED mapping in SERVICE_INVENTORY.md.
- **Full evidence:** every file:line is in `DATA_OWNERSHIP_MATRIX.csv`.

## Totals (ACTUAL)

| Measure | Count |
|---|---|
| SQL table references found (PHP outside `vendor/`, `tests/`, `docs/`) | 951 |
| References from a context that does not own the table | 391 (49 writes, 342 reads) |
| Foreign keys between tables of different owners | 27 |
| Payment classes loaded by another context | 27 |
| Files that use the Core session (`requireAuth()`, `$_SESSION[...]`) in `modules/` | 76 |

**Scan limits.**
- SQL is matched line by line. A table name built at run time would be missed; the one table with no references, `payment_receipt_files`, was checked by hand.
- Comments that look like SQL can add false reads.
- Treat the counts as close, not exact.

## V-00: Baseline (process risk, CRITICAL)

The rebuild branch is not the production code.

- `origin/main` (`80dcc2b1`) has 36 commits that are not in `87ba39a`. They touch 75 files under `modules/payment`.
- Among them: "Store receipts in the Payment database" (`6d054609`), "Make the Payment system independent of Super Admin" (`c2a1386e`), and the login and password hardening commits.

Any boundary work done only on this branch can be lost or fight production at merge time. The owner must decide which branch is the extraction baseline. This is question Q-1 in DEPLOYMENT_CONSTRAINTS.md.

## Ranked violations

| ID | Risk | Violation | Evidence (file:line) | Why it matters for money | Fix direction (PROPOSED) |
|---|---|---|---|---|---|
| V-01 | **CRITICAL** | `payments` (Ledger) is written by four other contexts, and the Ledger itself never inserts payments. There is no single posting path. | Gateway: `api/paymongo/create-qr-payment.php:169,230,288,324`; `api/paymongo/webhook.php:135,148,165,243,298`; `includes/InternalPendingPaymentService.php:34,75`. Cashier: `pages/cashier/payment-collection-portal.php:227`. Evidence: `includes/PaymentConcernService.php:173,185`. Student Portal: `modules/student-portal/api/cancel-payment.php:128`, `check-payment-status.php:82`, `resume-payment.php:72,204` | Five write paths each keep their own idempotency and status rules. Any change to posting must be repeated five times, and a missed one can double-post or misstate status. | One Ledger posting contract (`postPayment`, `changePendingStatus`) with an idempotency key. The other contexts call it. It stays in-process until the Ledger is extracted. |
| V-02 | **CRITICAL** | Ledger writes Billing inside the same transaction. | Trigger `after_payment_allocations_insert` (on `payment_allocations`) updates `billing_items.paid_amount`. `includes/PaymentAllocationService.php:276` updates `billing.remaining_balance` and `billing_status`. | Balances are only right because both writes commit together. Two databases would need a distributed transaction, which is not allowed (ADR-001 M0 findings). | Keep Billing and Ledger co-deployed. Later, move the balance to an event-driven projection owned by Billing, with reconciliation, before any split. |
| V-03 | **CRITICAL** | The allocation class runs inside the callers' transactions. | `PaymentAllocationService.php` is loaded by Gateway (webhook), Evidence (concern approval), and Cashier (collection page). Cashier also reserves the OR number in the same transaction (`payment-collection-portal.php:222`). | The posting transaction spans Cashier, Receipt, Ledger, and Billing tables. | Same as V-01. Receipt merges into Cashier (SERVICE_INVENTORY #8). The Cashier-to-Ledger call becomes idempotent, with a compensating OR void if posting fails. |
| V-04 | **HIGH** | An external system (Student Portal) writes and reads Payment tables and loads Payment classes in-process. | Writes: see V-01. Reads `billing`, `billing_items`, `payments`, `cash_sales`, `fees` (`pages/account-balance.php:72,87,88`; `payment-history.php:50–58`; `statement-of-account.php:47,60`; `payment-success.php:43`). Loads `PayMongoService`, `PaymentValidationService`, `PaymentChannelService`, `ConvenienceFeeService`, `PaymentConcernService`, `PrivateReceiptStorageService`. | It contradicts ADR-001 ("REST only"). Any Payment schema change can break the student pages. The status writes bypass Payment's own rules. **Scope APPROVED 2026-11-16:** Student Portal is an external consumer, and `modules/student-portal` is FROZEN (no new features).<br>1. Its 4 writes to `payments` move behind the Payment service layer in this repository: the Ledger contract `changePendingStatus` (S0-2).<br>2. Its reads keep working, unchanged, until the other department's portal uses Payment `/api/v1` (E-1: `GET /v1/students/{studentRef}/billing`, `/payments`, `/payments/{paymentRef}`, plus cancel and resume commands).<br>3. Then the module is removed from this repository and its deployment. |
| V-05 | **HIGH** | 27 foreign keys cross the proposed owners. | Examples: `payments → billing`, `payments → billing_items`, `payment_allocations → billing_items`, `billing_items → fees`, `billing_items → fee_versions`, `paymongo_transactions → payments`, `cashier_transaction_fee_payments → payments`, `bank_statement_rows → payments`, `payment_concerns → payments`, `cash_sale_items → school_sale_variant_prices`, and 10 tables `→ students`. Full list in `DATA_OWNERSHIP_MATRIX.csv`, column `foreign_keys_to_other_owners`. | Foreign keys protect financial integrity today. They cannot cross databases. | Keep them while co-deployed. Before a split, replace each with an id plus a contract check and a reconciliation job. Never drop one without a replacement control and a migration with preflight and rollback. |
| V-06 | **HIGH** | Authentication is Core's shared session, and Payment staff data is stored in Core. | Every Payment page and API uses Core `requireAuth()` and `$_SESSION` (76 files in `modules/`). Payment IAM writes Core tables: `PaymentPermissionManagementService.php:165,166`, `PaymentPersonnelService.php:49,134,166,187,208,235` (`users`, `role_permissions`), and `payment_rate_limits` (a Payment table stored in `pms_core_db`). | A Payment service cannot run on its own while it needs Core's PHP session. RBAC changes write another system's database. | Identity and Access gets service tokens and delegated student identity first (master plan phases 2 and 3). `payment_rate_limits` moves to Payment ownership. |
| V-07 | **MEDIUM** | Core opens a second connection to the Payment database. | `includes/notifications.php:923` (connect), `:944` (read), `:980` (write `payment_notifications`). `api/mis_admin/overview.php:52` also reads Payment DB metadata. | Core depends on Payment's schema and credentials. | Core reads Payment notifications through a Notification API or event. |
| V-08 | **MEDIUM** | One audit outbox and one write-infrastructure class are shared by every new write path. | `SchoolSalesCatalogMutationInfrastructure.php:87,111,125,137,171` writes `payment_audit_outbox`. The class is loaded by Fee Catalogue, Gateway, and Evidence. | It is the right pattern (audit in the same transaction), but it is shared. | Each service keeps its own outbox table and copy of the infrastructure. Audit and Operations consumes events. |
| V-09 | **MEDIUM** | One settings table holds the configuration of three contexts. | `payment_gateway_settings` is written by Gateway, by Evidence (`OcrConfigurationService.php:72,103,143,144`), and by Fee Policy (`PaymentFeePolicyService.php:43,44`). | Settings of one context can be changed through another's code path. | Split by owner: each service owns its settings and the audit of them. |
| V-10 | **MEDIUM** | Billing reads Fee tables directly. | 20 reads of `fees`, `fee_versions`, `fee_types`, `fee_groups`, `fee_applicability`, `fee_categories` (`ManagedStandardAssessmentService.php`, `BillingService.php`, and others). FKs `billing_items → fees` and `billing_items → fee_versions`. | Billing can read an unpublished or wrong price version. FS-T1 L4 and L5 are on this path. | **FS-T11** `PublishedFeeScheduleReader` (owned by Fee Catalogue and Policy). FS-T13 switches Billing to it. |
| V-11 | **MEDIUM** | The `students` table (Registrar data) is read by almost every context and is the target of 10 FKs. | Writer: `RegistrarStudentClient.php:143` (upsert). Readers: Billing 13, Cashier 6, Gateway 3, Evidence 3, Ledger 4, Notification 3, Reporting 9, Student Portal 12. | Registrar owns student facts (CLAUDE.md §9). A stale copy can bill the wrong program or year. | A read model fed by the Registrar contract (DEF-11), owned by Integration. Each service keeps only the ids it needs. |
| V-12 | **LOW** | Notification updates Billing's outbox and reads Billing tables. | `ManagedBillingNotificationDispatcher.php:33,36,50,51,56,57`. `FeeBillingWorkflow.php:185` writes `payment_notifications`. | No money moves. Delivery state lives in Billing's table. | Billing publishes events. Notification keeps its own delivery state. |
| V-13 | **LOW** | Reporting reads other services' tables directly. | 116 reads: Ledger 41, Billing 29, Fee 14, Cashier 13, Registrar copy 9, Evidence 7, Receipt 2, Gateway 1. | Read-only, but it blocks every extraction. | Read APIs or event-fed read models. Reporting is extracted late. |
| V-14 | **LOW** | Smaller shared classes. | `AcademicTermContracts.php` (Fee, Billing, Ledger); `PaymentNotificationService.php` (Gateway, Evidence, Cashier); `PaymentSecurityService.php` (Evidence, Receipt, Cashier); `PaymentRateLimiter.php` (Gateway); `RegistrarStudentClient.php` (Cashier, Billing); `RegistrarCohortClient.php` (Billing, Fee); `PaymentReportingScope.php` (Reporting, Ledger, Cashier); `payment-ui-assets.php`. | Contracts are fine in-process. The rest is code reuse. | Contracts stay. Utilities are copied into each service at extraction. |

## Effect of the owner's 2026-11-16 answers

- **V-04 (Student Portal) changes from a design question to a fixed plan** (scope APPROVED). The money risk is closed by S0-2: the frozen module no longer writes `payments` directly. The read coupling stays only until the module is removed.
- **V-06 (authentication).** Staff login is now in the Payment repository's scope (APPROVED). Moving staff identity data out of the Core identity database is Payment work, not a dependency on another team.
- **V-07 (Core opens the Payment database).** Production runs three separate MariaDB instances (owner-verified, DEPLOYMENT_CONSTRAINTS.md). A direct cross-database query cannot join across instances. Any code that relies on reaching two databases at once must use two connections or an API. This scan found no schema-qualified cross-database query in PHP.
- **Q-13 (NEW, OPEN).** What happens to code outside the approved scope:
  - the research and thesis features in `includes/notifications.php`, `includes/navbar.php`, `includes/sidebar.php`, and the research pages of `modules/student-portal`;
  - `modules/user-management`.

  Until the owner decides, they are left as they are and are not refactored.

## Synchronous outbound calls (ACTUAL)

No outbound network call without a timeout was found in Payment code. The scan covered PayMongo, Google Vision, Registrar, SMTP, and Turnstile.

| Call | Where | Timeout |
|---|---|---|
| PayMongo API | `includes/paymongo/PayMongoService.php:48–59` | connect 10 s, total 30 s |
| Google Vision | `includes/ocr/GoogleVisionOcrService.php:60` | connect 5 s, total 15 s |
| Registrar student lookup | `includes/RegistrarStudentClient.php:85–91` | 5 s |
| Registrar cohort | `includes/RegistrarCohortClient.php:101` | `TIMEOUT_SECONDS` constant |
| SMTP (Core) | `includes/mail.php:75–87` | connect 20 s, stream 20 s |
| Turnstile (Core) | `includes/captcha.php:151–174` | 12 s |

All of these run inside a browser request. There is no worker, because no scheduler or worker is verified (DEPLOYMENT_CONSTRAINTS.md).

`create-qr-payment.php` commits its DB transaction (`:105–192`) before it calls PayMongo (`:203`, `:270`), so no lock is held during the network call.

No retry or circuit-breaker policy exists for any of these calls (TARGET: CLAUDE.md §3, "failure handling").
