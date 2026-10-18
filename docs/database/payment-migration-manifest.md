# Payment Database Migration Inventory and Dependency Evidence

**Status: INVENTORY ONLY — no approved global execution order**
**Snapshot:** repository branch `codex/payment-stabilization-production`, HEAD `5edd40ffb3b38a40c30825f97fa65fc4884f95bb`.
**Safety:** documentation only. Do not execute any file from this inventory based on this document.

Track approval of the release-specific migration set in the [database approval decision register](database-approval-decision-register.md). This inventory approves no migration order.

## Inventory method and limits

The directory `modules/payment/database/migrations/` contains 61 `.sql` files and 10 `.md` notes. The 61 SQL files classify by filename as 30 migration/seed/script files, 11 preflights, 8 validations, 11 rollbacks, and 1 completion script. These are file-type counts, not an execution plan. Some scripts target Core, some Payment, some test-only, and some name a Hostforge production target. Each exact file header and its target must be reviewed before any future use.

The repository does not provide one complete baseline-to-current migration manifest. “Unresolved” below means that this review has not established a safe order from repository evidence. It is not permission to infer or run one.

## Explicitly documented dependency edges

These are only the dependencies explicitly stated in file headers or design notes; they do not establish a complete chain from a fresh database.

| Work item | Documented prerequisite / sequence | Evidence | Status |
|---|---|---|---|
| MIS-5B OCR foundation | Existing compatible `payment_concerns` and `ocr_results`; preflight must pass; verified backup before additive migration; validate after migration. The parent concern table must be InnoDB with `concern_id INT(10) UNSIGNED` PK; existing `ocr_results` must have the expected InnoDB identity. | `mis5b-ocr-foundation-preflight.sql`, `mis5b-ocr-foundation-migration.sql`, `mis5b-ocr-foundation-validation.sql`, `mis5b-ocr-foundation-schema-impact.md` | Parent baseline and global order unresolved |
| MIS-5B partial-import completion | Only after a verified partial import; existing months/ledger are preserved. | `mis5b-ocr-foundation-completion.sql` | Exact applicability and approval unresolved |
| Cashier transaction upgrade | Preflight PASS, verified backup, separate execution approval; schema-impact note requires catalog foundation tables. | `cashier-transaction-preflight.sql`, `cashier-transaction-migration.sql`, `cashier-transaction-schema-impact.md` | Baseline and exact combined order unresolved |
| Cashier receipt print tracking | Apply after `add_cashier_school_sales.sql`. | `add_cashier_receipt_print_tracking.sql` | Local edge documented; broader prerequisites unresolved |
| Cashier idempotency | Preflight PASS and restorable Payment backup before migration. | `cashier-payment-idempotency-preflight.sql`, `cashier-payment-idempotency-migration.sql` | Broader prerequisites unresolved |
| Fee category campaigns | After `add_fee_billing_workflow.sql` and `allow_fee_billing_per_year_level.sql`. | `add_category_fee_billing_campaigns.sql` | Local edge documented; broader prerequisites unresolved |
| Managed billing Phase 5 | Phase 2 managed-billing schema must already exist; target preflight checks new columns are absent. | `managed-billing-phase5-migration.sql`, `managed-billing-phase5-preflight.sql` | Local edge documented; full path unresolved |
| Phase 4B catalog foundation | Test-only migration requires successful Core audit extension and passing preflight. | `phase4b-catalog-foundation-migration.sql`, `phase4b-catalog-foundation-preflight.sql` | Test-only scope; baseline/order unresolved |
| Phase 4B production catalog reconciliation | All corresponding preflight checks must PASS. | `phase4b-production-catalog-reconciliation-migration.sql` and paired preflight | Production-targeted; not a test initializer |
| Phase 5B School Sales | Production preflight must PASS; allowed item-type state must be `FRESH` or `EXACT_SEEDED`. Header names Hostforge MariaDB 11.8.8. | `phase5b-school-sales-foundation-preflight.sql`, `phase5b-school-sales-foundation-migration.sql`, paired schema-impact notes | Production-targeted; not a test initializer |
| Phase 5D-2H-A Book metadata | Fresh target and all preflight checks PASS; exact parent convention and controlled BOOK row required; MariaDB 11.8.8 is specified. | `phase5d-2ha-book-metadata-schema-impact.md` and paired SQL files | Production-targeted; not a test initializer |
| Allocation integrity | Preflight must show zero violations before constraints; server version/table layout affect DDL behavior. | `payment_allocation_integrity_preflight.sql`, `payment_allocation_integrity_notes.md` | Baseline/order unresolved |
| Unique fee-version term | Conflict preflight must return zero rows before adding the unique constraint. | `preflight_fee_version_term_conflicts.sql`, `add_unique_fee_version_term.sql` | Local edge documented; broader prerequisites unresolved |
| AUB matching review | Deployed schema must match the referenced `payment_db.sql`; backup required. | `add_aub_matching_review.sql` | Referenced baseline file absent; blocked |
| QR lifecycle | Header says apply once before matching PHP changes. | `complete_qr_payment_lifecycle.sql` | Existing schema/version prerequisites unresolved |
| Payment triggers | Trigger script exists, but this inventory does not establish whether it is already represented in a baseline or the correct order. | `payment_db_triggers.sql` | Unresolved |
| Core role grants/conversions | Several files explicitly target the Core authentication database, not `payment_db`. | `payment_accounting_admin_role.sql`, `payment_accounting_officer_grants.sql`, `payment_mis_admin_role_conversion.sql` | Separate Core plan/approval required |

## Complete SQL file classification

### Migration / seed / script files (30)

`add_aub_matching_review.sql`, `add_cashier_receipt_print_tracking.sql`, `add_cashier_school_sales.sql`, `add_category_fee_billing_campaigns.sql`, `add_fee_billing_workflow.sql`, `add_fee_setup_database_foundation.sql`, `add_unique_constraint_bank_statement_rows.sql`, `add_unique_fee_version_term.sql`, `allow_fee_billing_per_year_level.sql`, `cashier-payment-idempotency-migration.sql`, `cashier-transaction-migration.sql`, `complete_qr_payment_lifecycle.sql`, `enable_paymongo_live_qrph.sql`, `managed-billing-migration.sql`, `managed-billing-phase5-migration.sql`, `managed-billing-run-approval-audit.sql`, `mis5b-ocr-foundation-migration.sql`, `payment_accounting_admin_role.sql`, `payment_accounting_officer_grants.sql`, `payment_allocation_integrity_migration.sql`, `payment_db_triggers.sql`, `payment_mis_admin_role_conversion.sql`, `phase4b-catalog-foundation-migration.sql`, `phase4b-core-audit-extension.sql`, `phase4b-production-catalog-reconciliation-migration.sql`, `phase5b-controlled-item-types.sql`, `phase5b-core-audit-idempotency-extension.sql`, `phase5b-school-sales-foundation-migration.sql`, `phase5d-2ha-book-metadata-migration.sql`, `update_ocr_bank_reconciliation.sql`.

### Preflights (11)

`cashier-payment-idempotency-preflight.sql`, `cashier-transaction-preflight.sql`, `managed-billing-phase5-preflight.sql`, `managed-billing-preflight.sql`, `mis5b-ocr-foundation-preflight.sql`, `payment_allocation_integrity_preflight.sql`, `phase4b-catalog-foundation-preflight.sql`, `phase4b-production-catalog-reconciliation-preflight.sql`, `phase5b-school-sales-foundation-preflight.sql`, `phase5d-2ha-book-metadata-preflight.sql`, `preflight_fee_version_term_conflicts.sql`.

### Validations (8)

`cashier-payment-idempotency-validation.sql`, `cashier-transaction-validation.sql`, `mis5b-ocr-foundation-validation.sql`, `payment_allocation_integrity_validation.sql`, `phase4b-catalog-foundation-validation.sql`, `phase4b-production-catalog-reconciliation-validation.sql`, `phase5b-school-sales-foundation-validation.sql`, `phase5d-2ha-book-metadata-validation.sql`.

### Rollbacks (11)

`cashier-transaction-rollback.sql`, `managed-billing-phase5-rollback.sql`, `managed-billing-rollback.sql`, `mis5b-ocr-foundation-rollback.sql`, `payment_allocation_integrity_rollback.sql`, `phase4b-catalog-foundation-rollback.sql`, `phase4b-production-catalog-reconciliation-rollback.sql`, `phase5b-school-sales-foundation-rollback.sql`, `phase5d-2ha-book-metadata-rollback.sql`, `rollback_fee_setup_database_foundation.sql`, `rollback_unique_fee_version_term.sql`.

### Completion (1)

`mis5b-ocr-foundation-completion.sql`.

## DBA review still required

1. Supply and approve the complete data-free Payment baseline. `modules/payment/database/payment.sql` is referenced by notes but absent; `payment_db-05.sql` is not an approved initialization artifact.
2. For every script, verify target DB, application release, prerequisite objects, collation/engine, repeatability, and whether it contains data changes or destructive DDL.
3. Build and approve a single ordered manifest only after baselines are known. Distinguish Core migrations from Payment migrations, test-only scripts from production-targeted scripts, and one-time actions from validations.
4. For every DDL step, document backup/restore verification and recovery when implicit commits prevent transactional rollback.
5. Do not use production-targeted preflights or migrations as a substitute for isolated test-database validation.

## Per-file static inventory

The full filename classification above accounts for each of the 61 `.sql` files exactly once. This supplemental register records concise object/operation evidence for each file. “Observed” is a lexical static scan of SQL statement forms and identifiers, not a parser, execution, or approval. Stored procedures, dynamic SQL, conditional branches, and helper routines can affect interpretation. Review the named source file before planning any execution. “Order unresolved” means no complete baseline-to-current order was proven; documented local edges remain listed above.

| File | Class | Declared scope | Observed statement/object indicators | Order / risk |
|---|---|---|---|---|
| `add_aub_matching_review.sql` | Migration | Payment | ALTER: `payment_concerns`, `bank_statement_rows` | References absent `payment.sql`; order unresolved |
| `add_cashier_receipt_print_tracking.sql` | Migration | Payment | CREATE: `cashier_receipt_print_events` | Header requires `add_cashier_school_sales.sql`; broader order unresolved |
| `add_cashier_school_sales.sql` | Migration / seeds | Payment | CREATE and seed writes: School Sales categories/items, cashier sales, receipt sequence | Data-changing seed; prerequisites/order unresolved |
| `add_category_fee_billing_campaigns.sql` | Migration | Payment | CREATE/ALTER: fee billing campaigns/items | Header names two prerequisites; global order unresolved |
| `add_fee_billing_workflow.sql` | Migration | Payment | CREATE: fee campaign, assignment, notification tables | Baseline dependencies/order unresolved |
| `add_fee_setup_database_foundation.sql` | Migration / seeds | Payment | CREATE/ALTER and seed writes: fee groups/types, fees, versions, applicability | Data-changing taxonomy seed; preconditions/rollback need approval |
| `add_unique_constraint_bank_statement_rows.sql` | Migration | Not declared | ALTER: `bank_statement_rows` unique index | Existing duplicates must be assessed; order unresolved |
| `add_unique_fee_version_term.sql` | Migration | Not declared | ALTER: unique fee-version term key | Paired conflict preflight required |
| `allow_fee_billing_per_year_level.sql` | Migration | Payment | ALTER/DROP index on `fee_billing_campaigns` | Replaces uniqueness rule; exact state and recovery unresolved |
| `cashier-payment-idempotency-migration.sql` | Migration | Payment | CREATE: `cashier_payment_idempotency` | Paired preflight and verified backup required |
| `cashier-payment-idempotency-preflight.sql` | Preflight | Payment | Inspection/check script; may define/drop helper routine | Not an ordinary forward migration; review helper side effects |
| `cashier-payment-idempotency-validation.sql` | Validation | Not declared | Post-migration validation script | Not a forward migration; paired migration must be verified |
| `cashier-transaction-migration.sql` | Migration | Not explicit in header | CREATE/ALTER and guarded cleanup indicators: cashier transaction/sales/reversal tables | Preflight + backup + separate approval; MariaDB 10.4 compatibility stated |
| `cashier-transaction-preflight.sql` | Preflight | Not explicit | Baseline, object and dependency checks | Not an ordinary forward migration |
| `cashier-transaction-rollback.sql` | Rollback | Not explicit | Guarded ALTER/DROP indicators for C4 objects | Destructive/guarded; rollback can refuse after dependent data exists |
| `cashier-transaction-schema-impact.md` | Documentation (not SQL) | — | Points to missing `modules/payment/database/payment.sql` target reference | Not executable; no baseline substitute |
| `cashier-transaction-validation.sql` | Validation | Not explicit | Post-migration validation | Not a forward migration |
| `complete_qr_payment_lifecycle.sql` | Migration | Payment | ALTER: `payments` lifecycle columns | Header says before matching PHP; schema/version preconditions unresolved |
| `enable_paymongo_live_qrph.sql` | Configuration/data script | Payment | INSERT/configuration write to `payment_gateway_settings` | Can change gateway state; excluded from test initialization absent separate approval |
| `managed-billing-migration.sql` | Migration | Not explicit | CREATE/ALTER: managed billing/run/outbox/assessment tables | Ordered DDL; no blind rerun; baseline/order unresolved |
| `managed-billing-phase5-migration.sql` | Migration | Not explicit | ALTER: `billing_run_assignments` | Requires Phase 2 schema and passing preflight |
| `managed-billing-phase5-preflight.sql` | Preflight | Not explicit | Inspection/checks; conditional-helper behavior requires source review | Not an ordinary forward migration |
| `managed-billing-phase5-rollback.sql` | Rollback | Not explicit | Guarded rollback checks | Destructive/guarded; applicability depends on persisted managed records |
| `managed-billing-preflight.sql` | Preflight | Not explicit | Inspection/checks; helper routine behavior requires source review | Not an ordinary forward migration |
| `managed-billing-rollback.sql` | Rollback | Not explicit | Guarded schema rollback | Requires data-preservation decision; not initialization |
| `managed-billing-run-approval-audit.sql` | Migration | Payment | ALTER: `billing_runs` approval/audit fields | Phase dependency and order need DBA approval |
| `managed-billing-schema-impact.md` | Documentation (not SQL) | — | Design/impact notes | Not executable; does not establish full baseline |
| `mis5b-ocr-foundation-completion.sql` | Completion | Not explicit | Conditional CREATE/repair indicators: cache/attempt objects | Only after verified partial import; not a fresh baseline |
| `mis5b-ocr-foundation-migration.sql` | Migration | Payment | CREATE four OCR tables: months, ledger, attempts, cache; InnoDB/FKs/unique/check constraints | Existing parent tables and PASS preflight + verified backup required |
| `mis5b-ocr-foundation-preflight.sql` | Preflight | Payment | Requires MariaDB >=10.2, utf8mb4, InnoDB parents, expected concern/OCR identities; helper procedure used | Preflight can create/drop a helper procedure; not guaranteed zero DDL |
| `mis5b-ocr-foundation-rollback.sql` | Rollback | Not explicit | DROP OCR additions after guards | Destructive; implicit DDL commits and data-dependent refusal apply |
| `mis5b-ocr-foundation-schema-impact.md` | Documentation (not SQL) | — | OCR table, quota, FK, cache/idempotency and risk design | DDL implicitly commits; not a baseline |
| `mis5b-ocr-foundation-validation.sql` | Validation | Not explicit | Structural post-migration checks; helper behavior requires source review | Not a forward migration |
| `payment_accounting_admin_role.sql` | Core role/grant migration | Core | Role/permission seed writes: `roles`, `role_permissions` | Core-only; baseline and compatibility mapping require approval |
| `payment_accounting_officer_grants.sql` | Core grant migration | Core | Permission seed writes: `role_permissions` | Core-only; existing role assumed by header; approval/order required |
| `payment_allocation_integrity_migration.sql` | Migration | Payment | ALTER constraints: `payments`, `payment_allocations`, `billing_items` | Paired preflight; DDL lock/rebuild risk; order unresolved |
| `payment_allocation_integrity_notes.md` | Documentation (not SQL) | — | Describes prerequisites and rollback limits | Not executable |
| `payment_allocation_integrity_preflight.sql` | Preflight | Not explicit | Read-only violation/dependency checks | Must pass before migration; not forward migration |
| `payment_allocation_integrity_rollback.sql` | Rollback | Not explicit | ALTER/drop constraint indicators | Removes integrity guards; not data restoration |
| `payment_allocation_integrity_validation.sql` | Validation | Not explicit | Post-migration checks | Not a forward migration |
| `payment_db_triggers.sql` | Trigger script | Payment | Creates billing and allocation triggers; trigger bodies may mutate rows | Baseline inclusion/order/idempotency unresolved |
| `payment_mis_admin_role_conversion.sql` | Core role conversion | Core | Role/user/permission data updates: `roles`, `users`, `role_permissions` | Potentially identity-affecting; separate approval and recovery required |
| `phase4b-catalog-foundation-migration.sql` | Test migration | Payment test scope per header | CREATE School Sales catalog tables | Requires Core audit extension and passing preflight; test-only |
| `phase4b-catalog-foundation-preflight.sql` | Preflight | Payment test scope | Checks catalog and Core audit extension | May include helper DDL; not ordinary forward migration |
| `phase4b-catalog-foundation-rollback.sql` | Rollback | Payment test scope | Guarded ALTER/DROP for catalog/audit extension | Destructive; only if data/audit preconditions allow |
| `phase4b-catalog-foundation-validation.sql` | Validation | Payment test scope | Post-migration checks | Not a forward migration |
| `phase4b-core-audit-extension.sql` | Core migration | Core | ALTER: `activity_logs` | MariaDB 10.4 named by source; order before Phase 4B test migration |
| `phase4b-production-catalog-reconciliation-migration.sql` | Production-targeted migration | Payment production | Catalog CREATE/ALTER and conditional data reconciliation | Requires paired production preflight; not test baseline |
| `phase4b-production-catalog-reconciliation-preflight.sql` | Preflight | Payment production | Production target/schema/data checks | Do not repurpose as test baseline validation |
| `phase4b-production-catalog-reconciliation-rollback.sql` | Rollback | Payment production | Guarded catalog ALTER/DROP | Production-targeted destructive recovery path |
| `phase4b-production-catalog-reconciliation-validation.sql` | Validation | Payment production | Production-target validation | Not a forward migration |
| `phase5b-controlled-item-types.sql` | Seed/script | Payment | Controlled item-type seed writes and guards | Data-changing; exact expected seed state required |
| `phase5b-core-audit-idempotency-extension.sql` | Core migration/helper | Core | Audit extension/idempotency DDL indicators | Paired with Phase 5B path; exact dependency/order requires review |
| `phase5b-school-sales-foundation-migration.sql` | Production-targeted migration | Payment production | Creates school-sale variants, prices, applicability, audit outbox | Paired preflight; Hostforge MariaDB 11.8.8 specified; not test initializer |
| `phase5b-school-sales-foundation-preflight.sql` | Preflight | Payment production | Requires target/version and fresh/exact-seeded catalog state | May use helper routine; production-targeted |
| `phase5b-school-sales-foundation-rollback.sql` | Rollback | Payment production | Guarded DROP and data deletion indicators | Destructive; refuses when catalog/outbox history exists |
| `phase5b-school-sales-foundation-validation.sql` | Validation | Payment production | Post-migration production schema/data checks | Not a forward migration |
| `phase5b-activation-guard-test-matrix.md` | Documentation (not SQL) | — | Test matrix | Not executable |
| `phase5b-cashier-fail-closed-contract.md` | Documentation (not SQL) | — | Cashier contract | Not executable |
| `phase5b-catalog-audit-event-matrix.md` | Documentation (not SQL) | — | Audit event matrix | Not executable |
| `phase5b-catalog-audit-outbox-contract.md` | Documentation (not SQL) | — | Outbox contract/retention notes | Not executable |
| `phase5b-catalog-service-contract.md` | Documentation (not SQL) | — | Service contract | Not executable |
| `phase5d-2ha-book-metadata-migration.sql` | Production-targeted migration | Payment production | CREATE `school_sale_book_details` with FK to School Sales parent | MariaDB 11.8.8, exact parent/schema and BOOK row, fresh preflight required |
| `phase5d-2ha-book-metadata-preflight.sql` | Preflight | Payment production | Checks target/version, parent and controlled BOOK row | Not forward migration; production-targeted |
| `phase5d-2ha-book-metadata-rollback.sql` | Rollback | Payment production | Guarded DROP of Book metadata table | Refuses when metadata exists; not a data-recovery guarantee |
| `phase5d-2ha-book-metadata-schema-impact.md` | Documentation (not SQL) | — | Specifies InnoDB/utf8mb4/UCA1400, FK/indexes, MariaDB 11.8.8 | Not executable; collation compatibility must be approved |
| `phase5d-2ha-book-metadata-validation.sql` | Validation | Payment production | Post-migration target/schema validation | Not a forward migration |
| `preflight_fee_version_term_conflicts.sql` | Preflight | Not explicit | Checks fee-version conflicts | Must return zero rows before paired unique constraint migration |
| `rollback_fee_setup_database_foundation.sql` | Rollback | Not explicit | Drops fee foundation tables | Destructive; only before code/data depends on them |
| `rollback_unique_fee_version_term.sql` | Rollback | Not explicit | Drops unique fee-version guard | Weakens race-condition protection; not initialization |
| `update_ocr_bank_reconciliation.sql` | Migration | Not explicit | Alters OCR/bank statement schema; creates bank reconciliation objects | OCR/bank baseline dependencies and order unresolved |

The supplemental register contains one row for each of the 61 SQL files and also lists the 10 neighboring Markdown review notes. The five Phase 5B contracts/matrices are documentation, not executable SQL. Classification totals above are based on filename suffixes and must not be mistaken for an execution plan.

