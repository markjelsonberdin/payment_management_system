# Data Ownership Matrix: target rules (PROPOSED)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Branch | `arch/logical-system-architecture` (PR #24), base `rebuild/future-payment-system` (`38b91bd`) |
| Status | **PROPOSED**, except decisions D-1 to D-4 (section 8), which the owner **APPROVED on 2026-11-17**. Owners approved elsewhere are marked APPROVED. |
| Files | This document, and **[`DATA_OWNERSHIP_TARGET.csv`](DATA_OWNERSHIP_TARGET.csv)** (one row per table) |
| Changes made | Documentation only. No code, schema or production change. |

## 1. How this relates to the M0 matrix

| File | What it is | Status |
|---|---|---|
| `DATA_OWNERSHIP_MATRIX.csv` (M0, 2026-11-16) | **Evidence.** A read-only scan of who writes and reads each table today, with file and line references, triggers and foreign keys | Kept unchanged |
| `DATA_OWNERSHIP_TARGET.csv` (new) | **Target rules.** For each table: the target owner, the only allowed writer, how other services read it, what breaks the rule today, and the fix | PROPOSED |

The target CSV was generated from the M0 CSV; it adds no new scan. It has 77 rows: the 72 M0 tables plus 5 planned entities (section 7).

## 2. Ownership rules (PROPOSED unless marked)

| # | Rule |
|---|---|
| R1 | **Only the owning service writes its tables.** Another service changes them only by calling the owner's contract. |
| R2 | **Other services read through the owner's contract**: a read API, an event, or a snapshot copied into their own rows. Never a direct query once the service is extracted. |
| R3 | **No new foreign key across owners.** The existing ones are replaced with an id plus a contract check at the data split, through a migration with preflight and rollback (EXTRACTION_PLAN.md, rule 2). |
| R4 | **Financial records are append-only**: `payments`, `payment_allocations`, receipts, `one_time_fee_ledger`, billing adjustments and the Student Credit Ledger. A correction is a new record, never an edit or delete (ADR-001, rule 4). |
| R5 | **One database user per service**, with write grants only on its own tables. This answers the FS-T12 least-privilege finding (one user with `ALL PRIVILEGES` today). Grants are tightened when a service gets its own process, if Q-3b allows. |
| R6 | **Financial Core exception (APPROVED in ADR-001, rule 7).** While Billing and Assessment and Payment and Ledger are co-deployed, the Ledger may update the Billing balance in the same transaction (V-02). The exception is documented and ends only when the balance is an event-fed projection. |
| R7 | **One outbox per service** (S0-5). A service writes its own events in the same transaction as the change; Audit and Operations, Notification and Reporting consume them. |

## 3. Owners and their tables

| Service | Tables (count) | Main tables | Others read through |
|---|---|---|---|
| Fee Catalogue and Policy | 24 (23 + 1 planned) | `academic_*`, `fee_catalog_groups`, `fee_group_versions`, `fee_breakdown_lines`, `fees`, `fee_program_codes`, `school_sale_*`; Departmental Fees price list (planned) | `PublishedFeeScheduleReader`; school-sale catalogue read; processing fee policy read |
| Billing and Assessment | 15 (11 + `students` read model + 3 planned) | `billing`, `billing_items`, `managed_assessment_headers`, `billing_runs*`, `scholarships`, `students` (D-1); `one_time_fee_ledger`, billing adjustments (planned) | student billing read API (`/api/v1`); `TermActivityReader`; events |
| Payment and Ledger | 3 (2 + 1 planned) | `payments`, `payment_allocations`; Student Credit Ledger (planned) | payment history read API; posted payments read; `TermCloseBlockerReader`; `payment.posted` event |
| Collections and Cashier (+ Receipt) | 9 | `cashier_transactions`, `cash_sales`, `cash_sale_items`, `official_receipt_sequences`, `cashier_receipt_print_events` | read API or events for Reporting |
| Evidence and OCR | 9 | `payment_concerns`, `bank_statements`, `bank_statement_rows`, `ocr_*`, `payment_receipt_files` | concern read API; events |
| Payment Gateway | 3 | `paymongo_transactions`, `payment_gateway_settings`, `payment_settings_audit` | own use; settings split by owner (S0-6) |
| Notification | 1 | `payment_notifications` | notification read API |
| Audit and Operations | 1 (shared today) | `payment_audit_outbox` → one outbox per service | delivery worker only |
| Identity and Access | 10 (in the Core DB today) | `users`, `roles`, `role_permissions`, `user_authenticators`, `user_passkeys`, `security_otps`, `login_throttles`, `password_reset*`, `payment_rate_limits` | authN and authZ; service tokens |
| Core/MIS (external) | 2 | `activity_logs`, `system_settings` | Core-owned; Payment sends audit events, never writes directly |

**Changes from the M0 owners (PROPOSED):**
- `official_receipt_sequences` and `cashier_receipt_print_events` move from "Receipt" to **Collections and Cashier**. This applies the Receipt merge that M0 already proposed.
- `students` gets an owner: **Billing and Assessment**, as the read model of Registrar data (decision D-1).
- The 10 identity tables are assigned to **Identity and Access**, following the 2026-11-16 scope decision that staff login belongs to the Payment repository. They stay in Core until the identity move.

## 4. What breaks the rules today (15 tables)

Evidence and file and line references are in the M0 CSV.

| Table | Today (ACTUAL) | Fix (PROPOSED) | Ref |
|---|---|---|---|
| `payments` | Cashier, Evidence, Student Portal and Gateway write it directly | Every writer calls the Ledger `postPayment` / `changePendingStatus` with an idempotency key | V-01, V-04, S0-2 |
| `billing` | The Ledger updates `remaining_balance` and `billing_status` | Allowed exception (R6) until the balance is an event-fed projection | V-02 |
| `billing_items` | A trigger on `payment_allocations` updates `paid_amount` | Allowed exception (R6); replaced before any Financial Core split | V-02 |
| `payment_gateway_settings` | Evidence (OCR settings) and Fee Policy write it | Split settings by owner | V-09, S0-6 |
| `payment_audit_outbox` | One outbox for every write path | One outbox per service | V-08, S0-5 |
| `payment_notifications` | Billing and Core write it | Only Notification writes; Billing publishes `billing.notification_requested` | V-07, V-12 |
| `billing_notification_outbox` | Notification updates Billing's outbox | Notification keeps its own inbox and de-duplicates on event id | V-12 |
| `billing_run_assignments` | Notification updates it | Notification reports delivery by event; Billing updates its rows | V-12 |
| `students` | Upserted by the Registrar client; read by every service; 10 FKs point to it | Read model owned by Billing, fed by the Registrar contract | V-11, D-1 |
| `users`, `role_permissions` | Written by both Payment IAM and Core | Move to Identity and Access with the identity move | V-06 |
| `payment_rate_limits` | A Payment table stored in the Core DB | Move to Identity and Access storage | V-06 |
| `cash_sale_line_reversals`, `cashier_sale_voids` | Tables exist, but no code writes them | Collections and Cashier gets the void and reversal writers | BPA (To-Be) |
| `payment_receipt_files` | Used only by `main` commit `6d054609` | Brought in by the approved merge of `main` (`80dcc2b`) into the rebuild line | V-00, Q-1 (decided: Option A) |

## 5. Foreign keys across owners (27 in M0)

Classified against the **target** owners above:

| Result | Count | Foreign keys |
|---|---|---|
| **Internal** once the target owners apply (no change) | 8 | The 6 `billing*` / `scholarships` / `managed_assessment_headers` / `fee_billing_assignments` keys to `students` (D-1), and the 2 `cashier_receipt_print_events` keys (Receipt merge) |
| **Keep while the Financial Core is co-deployed** | 4 | `payments` → `billing_items`, `billing`, `students`; `payment_allocations` → `billing_items` |
| **Replace with id plus contract check at the data split** | 15 | To Fee Catalogue: `billing_items` → `fees`, `fee_versions`; `billing_run_fee_versions` → `fee_versions`; `fee_billing_campaign_items`, `fee_billing_campaigns` → `fees`, `fee_categories`; `cash_sale_items` → `school_sale_variant_prices`, `school_sale_item_variants`. To Billing (`students`): `cash_sales`, `cashier_transactions`, `payment_concerns`. To the Ledger (`payments`): `cashier_transaction_fee_payments`, `bank_statement_rows`, `payment_concerns`, `paymongo_transactions` |

Each replacement is a separate migration with preflight and rollback, done only when that service is split out (EXTRACTION_PLAN.md, rule 2).

## 6. Database users per service (R5; PROPOSED pattern)

This is a pattern, not executable SQL. Real database and user names are never recorded (placeholder rule).

| Service user | Write grants | Read grants (while the database is shared) |
|---|---|---|
| Fee Catalogue and Policy | its 23 tables | none outside its tables (Billing and Ledger answer through contracts) |
| Billing and Assessment | its tables, including `students` | Fee tables only until `PublishedFeeScheduleReader` runs over HTTP |
| Payment and Ledger | `payments`, `payment_allocations`; `billing` and `billing_items` balance columns (R6) | `billing`, `billing_items` |
| Collections and Cashier | its 9 tables | none outside its tables after the read contracts exist |
| Evidence and OCR | its 9 tables | none outside its tables after the posted-payments read exists |
| Payment Gateway | its 3 tables | none |
| Notification | `payment_notifications` | none |
| Deploy / migration user | DDL and `TRIGGER` on the Payment database | — |

- Today one user has `ALL PRIVILEGES` (FS-T12 evidence, 2026-11-17).
- The first step is to split the deploy user from the runtime user. The per-service users follow each extraction.

## 7. Planned entities (not in the M0 scan)

| Entity | Owner | Status |
|---|---|---|
| `one_time_fee_ledger` | Billing and Assessment | PLANNED: FS-T12, local dev only (branch `fee-setup/fs-t12-migration-c`, PR #23). Append-only, with four triggers. |
| `billing_items` snapshot columns | Billing and Assessment | PLANNED: FS-T12. Immutable. `billing_items` → `billing` changes from CASCADE to RESTRICT. |
| Departmental Fees price list | Fee Catalogue and Policy | Owner **APPROVED** (G-2, 2026-11-17). Table not designed; the process waits for DEP-2 to DEP-4. |
| Billing adjustments | Billing and Assessment | Owner **APPROVED** (G-3). Table not designed. Append-only; never edits the original billing. |
| Student Credit Ledger | Payment and Ledger | Owner **APPROVED** (G-3). Table not designed. Append-only. |

Table names for the last three are not invented here; they are decided in their own design tasks.

## 8. Decisions for the owner

**D-1 to D-4 were APPROVED by the owner on 2026-11-17, as recommended below.** D-4 is also recorded in the roadmap checklist (branch `fee-setup/fs-t12-migration-c`, PR #23).

| ID | Decision | Options | Approved |
|---|---|---|---|
| D-1 | Who owns the `students` read model (Registrar data used by every service)? | (a) Billing and Assessment owns it; other services keep the student id plus snapshot fields, or call a student lookup contract. (b) Every service keeps its own small copy, fed by Registrar events. (c) A separate student directory service. | **(a).** Billing already owns the Registrar and Enrollment adapters (G-4) and is the main reader. (b) duplicates the Registrar contract in every service. (c) adds a service the project rules do not list. |
| D-2 | Approve the Receipt merge into Collections and Cashier (M0) | approve / keep Receipt separate | **Approve.** The receipt number is taken in the same transaction as the collection. |
| D-3 | Approve the Financial Core exception R6 as written | approve / change | **Approve.** It restates ADR-001, rule 7. |
| D-4 | When to split the deploy user from the runtime user | before the next migration / later | **Before the next production migration.** It is the cheapest least-privilege step. |
