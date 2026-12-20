# OR-03 Phase 3 — Read-Only Database Verification

**Audit date:** 2026-12-14  
**Status:** Local recovered-snapshot review completed; production database not accessed  
**Scope:** Local XAMPP Payment and SMS2 databases only  
**Migrations executed:** None  
**Student-level or monetary values published:** None

## 1. Connection and recovery

The local XAMPP server uses MariaDB 10.4.32. Its configured Payment target is localhost on port 3307. The original data directory failed startup during InnoDB crash recovery with assertion failures in ibuf0ibuf.cc; the log showed failing assertions len == 4 and len == 1. A port conflict was not the cause.

A cold copy of the stopped data directory was verified against the source files with SHA-256. Recovery level 1 still crashed on a separate scratch copy. Recovery level 2 started a separate copy on port 3308 with read_only=1. All audit SQL against that recovery copy used SELECT statements only.

A local logical dump of payment_db and sms2_db was imported into a fresh XAMPP backup-template data directory. All 26 application tables had matching exact row counts between the recovery copy and restored copy, and all four Payment triggers were present after restore. The rebuilt data directory then started normally on the configured XAMPP port 3307 with innodb_force_recovery=0. After activating it, the schema, triggers, foreign keys, and aggregate reconciliation checks were repeated against the active local instance with SELECT statements only. The server's global read_only setting is 0 in normal operation, so this was query-only by execution, not enforced by a read-only database account; no INSERT, UPDATE, DELETE, DDL, or migration statement was issued.

The original data directory remains preserved beside the active rebuilt directory. A separate cold copy and logical dump remain local and were not committed to the repository. MariaDB documents that innodb_force_recovery is an emergency access mode and does not repair underlying corruption; recovery was used only on copies. See [MariaDB InnoDB Recovery Modes](https://mariadb.com/docs/server/server-usage/storage-engines/innodb/innodb-troubleshooting/innodb-recovery-modes).

## 2. Verified Payment schema

The recovered local Payment database contains the operational billing, payment, and allocation tables:

- billing stores billing_type, academic year, semester, total_amount, discount_amount, remaining_balance, and billing_status.
- billing_items stores the fee/name snapshot, amount, paid_amount, remaining_amount, status, and billing_id. Monetary columns are DECIMAL(10,2).
- payments stores the transaction and payment source, amount, payment_status, billing references, and receipt/reference fields. payment_status is nullable.
- payment_allocations stores allocated_amount and links payment_id to billing_item_id. A unique index prevents a duplicate payment/item pair.

The legacy billing schema has no universal posted indicator. Unpaid must not be interpreted as unposted. The actual local schema also has no OR-03 adjustment journal, student-credit ledger, managed billing-run tables, or correction-request tables.

## 3. Installed triggers and referential actions

The local Payment database has four triggers:

- before_billing_insert initializes header remaining balance from total less discount and sets the header status.
- before_billing_items_insert and before_billing_items_update derive item remaining balance/status and reject paid_amount greater than amount.
- after_payment_allocations_insert increments the corresponding billing_items.paid_amount.

No trigger exists for payment_allocations UPDATE or DELETE. Application/database paths that alter allocations must therefore use a controlled compensating workflow and recalculate or reconcile the item balance; direct allocation mutation can leave the paid_amount projection stale. The four installed trigger names and behaviors matched the checked-in payment_db_triggers.sql source.

Foreign-key metadata shows:

- billing_items to billing uses ON DELETE CASCADE.
- payment_allocations to payments and billing_items uses ON DELETE RESTRICT and ON UPDATE CASCADE.
- billing and payments refer to students with delete restriction.

The billing-to-items cascade is a risk for posted-history preservation if an unallocated billing header is deleted. Future schema work must use restrictive deletion and append-only financial history; do not rely on UI rules alone.

## 4. Read-only reconciliation results

Aggregate checks on the recovered local snapshot found:

- billing header totals matched their billing-item amount totals;
- billing header remaining balances matched the item remaining totals;
- each item satisfied amount minus paid_amount equals remaining_amount, with status consistent with those amounts;
- each item paid_amount matched the sum of its payment allocations;
- verified payment amounts matched their allocation totals;
- no duplicate payment/item allocation pairs, nonpositive allocations, orphan allocation references, cross-billing/student allocations, or item overpayments were found.

The inspected dataset is small and does not establish production-wide correctness. It contained no billing headers with a discount, so discounted-header/item behavior could not be validated. Some payments have NULL payment_status and no allocations; one Pending payment also has no allocation. Treat NULL as unknown and exclude it from official collections until the source/status is classified. No row identifiers or financial amounts are included here.

## 5. Migration and role state

No application migration-tracking table was found in the local Payment or SMS2 Core schema. Applied-file history therefore cannot be reconstructed from a database migration ledger.

The local Payment schema does not include OR-03 correction/adjustment/credit tables or the branch's managed billing-run schema. No OR-03 or Managed Billing migrations were applied during this recovery. The local sms2_db roles table uses a legacy role model and does not contain accounting_manager or accounting_officer. Reconcile this local identity schema with the branch's Core RBAC target before applying any permission migration.

## 6. Local recovery outcome and boundaries

- XAMPP MariaDB now answers on localhost:3307 using the rebuilt local data directory, in normal mode with innodb_force_recovery=0.
- The original data directory and cold copy are retained for rollback/recovery; do not delete them until the restored local application is verified and a separate backup is secured.
- The recovery dump contains local application data and remains outside the repository.
- No production host was contacted. No migration or production change was made. The only restore was into a fresh local XAMPP data directory as part of this requested local startup repair.

## 7. Phase 4 inputs and remaining limits

1. Confirm the local application connects to the rebuilt Payment and SMS2 databases.
2. Resolve the discount basis before implementing canonical amount calculations; this snapshot contains no discounted headers.
3. Design adjustments and credits against the verified DECIMAL(10,2) and trigger behavior, while eliminating direct mutation of posted records.
4. Reconcile the local Core role model with accounting_manager/accounting_officer and the approved permission catalogue.
5. Keep production schema and migration status explicitly unverified until a separately authorized, read-only production inventory is available.

This Phase 3 report describes a recovered local snapshot, not deployed production state.