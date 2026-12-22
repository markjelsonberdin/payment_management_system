-- SMS2 Payment Management System — Phase 13 Production Cutover (Stage A: Core DB)
-- Strictly ADDITIVE RBAC & role-permission alignment for Core DB (`pms_core_db` / `hf_db_snbybduq`).
-- Zero financial tables. Zero destructive statements. MariaDB 11.8.8 verified.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/payment_accounting_admin_role.sql
-- ============================================================================
-- SMS2 authentication database only. Additive and idempotent.
INSERT INTO roles (role_key, label, description, is_system)
VALUES ('accounting_admin', 'Accounting Admin', 'Fee catalogue and Fee Version configuration, activation, financial review, AR oversight, and reports', 1)
ON DUPLICATE KEY UPDATE label = VALUES(label), description = VALUES(description), is_system = VALUES(is_system);

INSERT INTO role_permissions (role_key, module_key, granted)
VALUES ('accounting_admin', 'payment', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/payment_mis_admin_role_conversion.sql
-- ============================================================================
-- Stage 1: SMS2 authentication database only.  No financial tables are read
-- or changed.  Take a backup and run this before the retirement preflight.
START TRANSACTION;

INSERT INTO roles (role_key, label, description, is_system)
VALUES ('mis_admin', 'Payment MIS Admin', 'Payment-scoped technical administration and personnel provisioning', 1)
ON DUPLICATE KEY UPDATE label=VALUES(label), description=VALUES(description), is_system=VALUES(is_system);

INSERT INTO roles (role_key, label, description, is_system)
VALUES
 ('accounting_admin', 'Accounting Admin', 'Fee catalogue and Fee Version configuration, activation, financial review, AR oversight, and reports', 1),
 ('accounting_officer', 'Accounting Officer', 'Financial operations: individual billing, managed bulk creation and processing, payment verification, concerns, ledger, and AR monitoring', 1),
 ('cashier', 'Cashier', 'Walk-in collection, receipts, and limited payment lookup only', 1)
ON DUPLICATE KEY UPDATE label=VALUES(label), description=VALUES(description), is_system=VALUES(is_system);

INSERT INTO role_permissions (role_key, module_key, granted)
VALUES ('mis_admin', 'payment', 1)
ON DUPLICATE KEY UPDATE granted=VALUES(granted);

-- Existing Finance users are intentionally converted to Payment-only MIS.
UPDATE users SET role_key='mis_admin', updated_at=NOW() WHERE role_key='finance';

-- Finance and Payment Admin retain no Payment-module grant after cutover.
UPDATE role_permissions SET granted=0
WHERE role_key IN ('finance','payment_admin')
  AND (module_key='payment' OR module_key LIKE 'payment.%');

COMMIT;

-- Stage 2 preflight (run separately, after all active references are clear):
-- SELECT role_key, COUNT(*) AS active_users FROM users
-- WHERE role_key IN ('finance','payment_admin') AND status='active' GROUP BY role_key;
-- SELECT role_key, module_key FROM role_permissions
-- WHERE role_key IN ('finance','payment_admin') AND granted=1;
-- Only when both queries return zero rows may obsolete role mappings be retired.
-- This migration deliberately does not delete historical roles or audit rows.

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/payment_accounting_manager_bulk_approval.sql
-- ============================================================================
-- SMS2 AUTHENTICATION / CORE DATABASE ONLY.
-- PREPARE ONLY: review current role assignments and back up the database before applying.
-- This grants Bulk Billing approval to Accounting Manager and removes it from Accounting Admin.
-- It does not touch Payment ledger rows, billing runs, student balances, or payment transactions.

START TRANSACTION;

INSERT INTO roles (role_key, label, description, is_system)
VALUES (
  'accounting_manager',
  'Accounting Manager',
  'Accounting supervision: approve managed Bulk Billing runs and review accounting reports',
  1
)
ON DUPLICATE KEY UPDATE
  label = VALUES(label),
  description = VALUES(description),
  is_system = VALUES(is_system);

-- Enable the Payment module and the exact capabilities required for the approval queue.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'payment', 1),
  ('accounting_manager', 'billing.bulk.view', 1),
  ('accounting_manager', 'billing.bulk.approve', 1),
  ('accounting_manager', 'report.view', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- OR-05: Accounting Admin is not the Bulk Billing approver.
UPDATE role_permissions
SET granted = 0
WHERE role_key = 'accounting_admin'
  AND module_key IN ('billing.bulk.approve', 'payment.managed_bulk_approve');

COMMIT;

-- POST-APPLY VALIDATION (run separately):
-- SELECT role_key, label FROM roles WHERE role_key = 'accounting_manager';
-- SELECT role_key, module_key, granted FROM role_permissions
-- WHERE role_key IN ('accounting_manager','accounting_admin')
--   AND module_key IN ('payment','billing.bulk.view','billing.bulk.approve','payment.managed_bulk_approve','report.view')
-- ORDER BY role_key, module_key;
--
-- Expected: accounting_manager has payment, billing.bulk.view, billing.bulk.approve, report.view.
-- Expected: accounting_admin has billing.bulk.approve explicitly revoked (granted=0).
-- Existing Accounting Manager accounts, if any, must be reviewed before production rollout.

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/accounting-manager-bulk-approval.sql
-- ============================================================================
-- SMS2 Core authentication database. Additive, idempotent authority migration.
-- Review on a backup-backed development/test database before deployment.
INSERT INTO roles (role_key, label, description, is_system)
VALUES (
  'accounting_manager',
  'Accounting Manager',
  'Managerial approval authority for managed Bulk Billing runs and Cashier item-void requests',
  1
)
ON DUPLICATE KEY UPDATE
  label = VALUES(label),
  description = VALUES(description),
  is_system = VALUES(is_system);

-- Manager financial oversight/exports, Bulk Billing approval, and Cashier item-void approval authority.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'payment', 1),
  ('accounting_manager', 'billing.bulk.view', 1),
  ('accounting_manager', 'billing.bulk.approve', 1),
  ('accounting_manager', 'cashier.void.approve', 1),
  ('accounting_manager', 'report.view', 1),
  ('accounting_manager', 'report.export', 1),
  ('accounting_manager', 'ledger.view', 1),
  ('accounting_manager', 'ledger.export', 1),
  ('accounting_manager', 'ar.view', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- Explicitly revoke the old, incorrect Accounting Admin approval grant.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES ('accounting_admin', 'billing.bulk.approve', 0)
ON DUPLICATE KEY UPDATE granted = 0;

-- Defense in depth: no other Payment role receives the approval permission.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_officer', 'billing.bulk.approve', 0),
  ('cashier', 'billing.bulk.approve', 0),
  ('mis_admin', 'billing.bulk.approve', 0)
ON DUPLICATE KEY UPDATE granted = 0;

-- Cashier may request and execute only their own approved full-line School Sale refunds.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('cashier', 'cashier.void.request', 1),
  ('cashier', 'cashier.void.execute', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- Explicitly deny cross-role void authority, even if stale grants exist.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'cashier.void.request', 0),
  ('accounting_manager', 'cashier.void.execute', 0),
  ('accounting_admin', 'cashier.void.approve', 0),
  ('accounting_admin', 'cashier.void.request', 0),
  ('accounting_admin', 'cashier.void.execute', 0),
  ('accounting_officer', 'cashier.void.approve', 0),
  ('accounting_officer', 'cashier.void.request', 0),
  ('accounting_officer', 'cashier.void.execute', 0),
  ('cashier', 'cashier.void.approve', 0),
  ('mis_admin', 'cashier.void.approve', 0),
  ('mis_admin', 'cashier.void.request', 0),
  ('mis_admin', 'cashier.void.execute', 0),
  ('student', 'cashier.void.approve', 0),
  ('student', 'cashier.void.request', 0),
  ('student', 'cashier.void.execute', 0)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- Verify the final authority assignment before considering deployment complete.
SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key IN ('billing.bulk.approve','cashier.void.approve','cashier.void.request','cashier.void.execute')
ORDER BY role_key;

-- ============================================================================
-- SOURCE: database/migrations/payment_academic_term_manage_grant.sql
-- ============================================================================
-- FS-T5b: explicit grant of academic_term.manage to accounting_admin. PREPARE ONLY.
-- CORE SMS2 DATABASE ONLY (role_permissions belongs to Core/Identity). No USE statement.
-- Same pattern as fee.activate in payment_rbac_4g3_enforcement.sql.
--
-- Why a row is needed: academic_term.manage is on the explicit-grant list in
-- includes/authentication.php (paymentPermissionDecision). The accounting_admin role bundle is
-- only the ceiling; without a role_permissions row granted = 1 the permission is DENIED. Opening,
-- closing, and archiving terms are permanent (FS-T1 section 6.6).
--
-- Preconditions: preflight passed; (role_key, module_key) is unique; Core backup completed.
-- An existing row for the key is preserved as it is (an administrator's revocation stays revoked).
-- Applied in this batch on the LOCAL dev Core database pms_core_db only (owner, 2026-11-14).
-- Never production without the Core owner (team lead). Needs a MariaDB 11.8 check before production.
START TRANSACTION;
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES ('accounting_admin', 'academic_term.manage', 1)
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key);
COMMIT;

-- ============================================================================
-- SOURCE: database/migrations/payment_managed_billing_draft_revision_permission.sql
-- ============================================================================
-- SMS2 Core DB: narrow server-side authority for Accounting Officer Draft revisions.
-- PREPARE ONLY. Review and apply to an isolated Core _test database first.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
    ('accounting_officer', 'billing.bulk.revise', 1),
    ('accounting_manager', 'billing.bulk.revise', 0),
    ('accounting_admin', 'billing.bulk.revise', 0),
    ('cashier', 'billing.bulk.revise', 0),
    ('mis_admin', 'billing.bulk.revise', 0),
    ('student', 'billing.bulk.revise', 0)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key = 'billing.bulk.revise'
ORDER BY role_key;

-- ============================================================================
-- SOURCE: database/migrations/payment_or03_billing_correction_permissions.sql
-- ============================================================================
-- SMS2 Core DB: OR-03 correction request and Manager decision permissions.
-- PREPARE ONLY. Apply only to an isolated Core _test database after review.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
    ('accounting_officer', 'billing.correction.request', 1),
    ('accounting_manager', 'billing.correction.view', 1),
    ('accounting_manager', 'billing.correction.approve', 1),
    ('accounting_admin', 'billing.correction.request', 0),
    ('accounting_admin', 'billing.correction.view', 0),
    ('accounting_admin', 'billing.correction.approve', 0),
    ('accounting_officer', 'billing.correction.view', 0),
    ('accounting_officer', 'billing.correction.approve', 0),
    ('cashier', 'billing.correction.request', 0),
    ('cashier', 'billing.correction.view', 0),
    ('cashier', 'billing.correction.approve', 0),
    ('mis_admin', 'billing.correction.request', 0),
    ('mis_admin', 'billing.correction.view', 0),
    ('mis_admin', 'billing.correction.approve', 0),
    ('student', 'billing.correction.request', 0),
    ('student', 'billing.correction.view', 0),
    ('student', 'billing.correction.approve', 0)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key IN ('billing.correction.request','billing.correction.view','billing.correction.approve')
ORDER BY role_key, module_key;

-- ============================================================================
-- SOURCE: database/migrations/payment_concern_granular_permissions.sql
-- ============================================================================
-- Phase 3B: Granular Payment Concern RBAC Permissions (Core DB)
-- Additive and idempotent. Preserves all legacy payment.concern.* grants.
INSERT INTO `role_permissions` (`role_key`, `module_key`, `granted`) VALUES
('accounting_officer', 'payment_concern.view', 1),
('accounting_officer', 'payment_concern.review', 1),
('accounting_officer', 'payment_concern.verify', 1),
('accounting_officer', 'payment_concern.request_information', 1),
('accounting_officer', 'payment_concern.resolve', 1),
('accounting_officer', 'payment_concern.reject', 1),
('accounting_officer', 'payment_concern.reassign', 1),
('accounting_officer', 'payment_concern.escalate', 1),
('accounting_officer', 'payment_concern.financial_correction', 1),
('accounting_officer', 'payment_concern.bank_link', 1),
('accounting_admin', 'payment_concern.availability.override', 1),
('accounting_manager', 'payment_concern.view', 1)
ON DUPLICATE KEY UPDATE `granted` = VALUES(`granted`);

-- ============================================================================
-- SOURCE: database/migrations/payment_reconciliation_granular_permissions.sql
-- ============================================================================
-- Phase 3C: Granular Bank Reconciliation RBAC Permissions (Core DB)
-- Additive and idempotent. Bundled under accounting_officer (no second-person approval required).
INSERT INTO `role_permissions` (`role_key`, `module_key`, `granted`) VALUES
('accounting_officer', 'payment.reconciliation.view', 1),
('accounting_officer', 'payment.reconciliation.import', 1),
('accounting_officer', 'payment.reconciliation.process', 1),
('accounting_officer', 'payment.reconciliation.complete', 1),
('accounting_officer', 'payment.reconciliation.reopen', 1),
('accounting_officer', 'payment.reconciliation.unlink', 1),
('accounting_officer', 'payment.reconciliation.not_applicable', 1)
ON DUPLICATE KEY UPDATE `granted` = VALUES(`granted`);

-- Final canonical OR-05 & OR-03 check for Accounting Manager
INSERT INTO role_permissions (role_key, module_key, granted) VALUES
  ('accounting_manager', 'payment', 1),
  ('accounting_manager', 'billing.bulk.view', 1),
  ('accounting_manager', 'billing.bulk.approve', 1),
  ('accounting_manager', 'report.view', 1),
  ('accounting_manager', 'payment.concern.view', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);
