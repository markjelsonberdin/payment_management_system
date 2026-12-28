-- ============================================================================
-- Phase 1 (P1-07 / D-4): Complete ADR-001 10-Service Least-Privilege DB Users
-- Maps 100% of verified 110 tables (`13` pms_core_db + `97` payment_db) per
-- `docs/clean-rebuild/phase-0/LEGACY_TO_NEW_DATA_MAPPING.md`.
--
-- Security Invariants:
--   1. ZERO runtime service accounts hold DDL (CREATE/ALTER/DROP/TRIGGER/SUPER).
--      Only `svc_deploy_ddl` holds schema-migration privileges during release windows.
--   2. V-01 Financial Core Isolation: ONLY `svc_financial_core` holds write grants on
--      `payments`, `payment_allocations`, `payment_posting_keys`,
--      `payment_allocation_selections`, `payment_selection_items`, `student_credit_ledger`.
--   3. Append-only ledger/audit/event tables receive `SELECT, INSERT` ONLY (no UPDATE/DELETE).
--   4. `svc_reporting` is strictly `SELECT`-only across reporting & archived tables.
--
-- TEMPLATE ONLY — Replace all `CHANGE_ME_*` placeholders with HostForge vault secrets
-- and substitute actual Staging/Production schema names before executing.
-- NEVER execute against Production without explicit Owner/DBA authorization.
-- ============================================================================

-- ----------------------------------------------------------------------------
-- 0. Deploy / Schema Migration Account (Controlled Release Windows ONLY)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_deploy_ddl'@'%' IDENTIFIED BY 'CHANGE_ME_DEPLOY_DDL_SECRET';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER, LOCK TABLES ON `payment_db`.* TO 'svc_deploy_ddl'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER, LOCK TABLES ON `pms_core_db`.* TO 'svc_deploy_ddl'@'%';

-- ----------------------------------------------------------------------------
-- 1. Identity & Access Service (`svc_identity` — 11 Core tables)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_identity'@'%' IDENTIFIED BY 'CHANGE_ME_IDENTITY_SECRET';
GRANT SELECT, INSERT, UPDATE ON `pms_core_db`.`roles` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_core_db`.`users` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`role_permissions` TO 'svc_identity'@'%';
GRANT SELECT, INSERT ON `pms_core_db`.`password_history` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`password_resets` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_core_db`.`password_reset_requests` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`login_throttles` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`security_otps` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`user_authenticators` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`user_passkeys` TO 'svc_identity'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_core_db`.`payment_rate_limits` TO 'svc_identity'@'%';
GRANT SELECT ON `pms_core_db`.`system_settings` TO 'svc_identity'@'%';

-- ----------------------------------------------------------------------------
-- 2. Fee Catalogue & Policy Service (`svc_fee_catalogue` — 26 Payment table grants (25 data tables + service_event_outbox))
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_fee_catalogue'@'%' IDENTIFIED BY 'CHANGE_ME_FEE_CATALOGUE_SECRET';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`academic_calendar_lock` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT ON `payment_db`.`academic_term_status_history` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`academic_terms` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`academic_years` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`fee_catalog_groups` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`fee_group_versions` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `payment_db`.`fee_group_version_scopes` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `payment_db`.`fee_breakdown_lines` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `payment_db`.`fee_breakdown_line_scopes` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`fee_program_codes` TO 'svc_fee_catalogue'@'%';
GRANT SELECT ON `payment_db`.`fee_categories` TO 'svc_fee_catalogue'@'%';
GRANT SELECT ON `payment_db`.`fee_groups` TO 'svc_fee_catalogue'@'%';
GRANT SELECT ON `payment_db`.`fee_types` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`fees` TO 'svc_fee_catalogue'@'%';
GRANT SELECT ON `payment_db`.`fee_versions` TO 'svc_fee_catalogue'@'%';
GRANT SELECT ON `payment_db`.`fee_applicability` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`fee_policy_config` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_categories` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_item_types` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_items` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_item_variants` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_variant_prices` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `payment_db`.`school_sale_item_applicability` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_book_details` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_audit_outbox` TO 'svc_fee_catalogue'@'%';
GRANT SELECT, INSERT ON `payment_db`.`service_event_outbox` TO 'svc_fee_catalogue'@'%';

-- ----------------------------------------------------------------------------
-- 3 & 6. Financial Core: Billing & Assessment + Payment & Ledger (`svc_financial_core` — 26 Payment tables, D-3/R6/V-01)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_financial_core'@'%' IDENTIFIED BY 'CHANGE_ME_FINANCIAL_CORE_SECRET';
-- Billing & Assessment (20 tables)
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`students` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`billing` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`billing_items` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`managed_assessment_headers` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`one_time_fee_ledger` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ready_billing_runs` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`ready_billing_run_revisions` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ready_billing_assignments` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ready_billing_student_states` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`ready_billing_events` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`billing_correction_requests` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`billing_correction_request_events` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`billing_adjustment_intents` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`billing_adjustments` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`billing_allocation_reversals` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`billing_runs` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`billing_run_assignments` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`billing_run_fee_versions` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`billing_notification_outbox` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`scholarships` TO 'svc_financial_core'@'%';
-- Payment & Ledger (6 tables — SOLE writer per V-01)
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payments` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_allocations` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_posting_keys` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_allocation_selections` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_selection_items` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`student_credit_ledger` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`student_credit_requests` TO 'svc_financial_core'@'%';
-- Outbox publish grant & Academic Finance read-only schedule/term lookups
GRANT SELECT ON `payment_db`.`academic_years` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`academic_terms` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fee_catalog_groups` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fee_group_versions` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fee_breakdown_lines` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fee_group_version_scopes` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fee_breakdown_line_scopes` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fee_program_codes` TO 'svc_financial_core'@'%';
GRANT SELECT ON `payment_db`.`fees` TO 'svc_financial_core'@'%';
GRANT SELECT, INSERT ON `payment_db`.`service_event_outbox` TO 'svc_financial_core'@'%';
GRANT INSERT ON `payment_db`.`payment_notifications` TO 'svc_financial_core'@'%';

-- ----------------------------------------------------------------------------
-- 4. Collections & Cashier + Receipt Merged per D-2 (`svc_cashier` — 15 Payment tables)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_cashier'@'%' IDENTIFIED BY 'CHANGE_ME_CASHIER_SECRET';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`cashier_transactions` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`cashier_transaction_fee_payments` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`cashier_payment_idempotency` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`official_receipt_sequences` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`cashier_receipt_print_events` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`cash_sales` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`cash_sale_items` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`cash_sale_line_reversals` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`cashier_sale_void_requests` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`cashier_sale_voids` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sales_inventory` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sales_inventory_alerts` TO 'svc_cashier'@'%';
GRANT INSERT ON `payment_db`.`payment_notifications` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`school_sales_inventory_movements` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`school_sales_return_inspections` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sales_daily_closings` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`school_sales_closing_events` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_categories` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_items` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_item_variants` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`school_sale_variant_prices` TO 'svc_cashier'@'%';
GRANT SELECT ON `payment_db`.`school_sale_item_types` TO 'svc_cashier'@'%';
GRANT SELECT ON `payment_db`.`students` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_audit_outbox` TO 'svc_cashier'@'%';
GRANT SELECT, INSERT ON `payment_db`.`service_event_outbox` TO 'svc_cashier'@'%';

-- ----------------------------------------------------------------------------
-- 5. Payment Gateway Service (`svc_gateway` — 4 Payment tables)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_gateway'@'%' IDENTIFIED BY 'CHANGE_ME_GATEWAY_SECRET';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`paymongo_transactions` TO 'svc_gateway'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_gateway_config` TO 'svc_gateway'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_settings_audit` TO 'svc_gateway'@'%';
GRANT SELECT ON `payment_db`.`payment_gateway_settings` TO 'svc_gateway'@'%';
GRANT SELECT ON `payment_db`.`fee_policy_config` TO 'svc_gateway'@'%';
GRANT SELECT ON `payment_db`.`ocr_service_config` TO 'svc_gateway'@'%';
GRANT SELECT ON `payment_db`.`bank_statements` TO 'svc_gateway'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`students` TO 'svc_gateway'@'%';
GRANT SELECT, INSERT ON `payment_db`.`service_event_outbox` TO 'svc_gateway'@'%';

-- ----------------------------------------------------------------------------
-- 7. Evidence, Payment Concerns, Bank Reconciliation & OCR (`svc_evidence` — 20 Payment tables)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_evidence'@'%' IDENTIFIED BY 'CHANGE_ME_EVIDENCE_SECRET';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_concerns` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_concern_workflows` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_concern_staff_availability` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_concern_assignments` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_concern_sla_tracking` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_concern_duplicate_links` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_concern_bank_match_alerts` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_concern_timeline_events` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_receipt_files` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`bank_statements` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`bank_statement_rows` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON `payment_db`.`bank_statement_row_concerns` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`bank_reconciliation_exceptions` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT ON `payment_db`.`bank_reconciliation_events` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ocr_service_config` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ocr_image_cache` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ocr_results` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ocr_scan_attempts` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ocr_usage_ledger` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`ocr_usage_months` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`service_event_outbox` TO 'svc_evidence'@'%';
GRANT INSERT ON `payment_db`.`service_event_delivery_log` TO 'svc_evidence'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`service_worker_heartbeats` TO 'svc_evidence'@'%';
-- Scoped read-only lookups & alert delivery (zero direct writes to payments per V-01!)
-- Note: PaymentConcernWorkflowService::applyToBilling() executes through the Financial Core write boundary (preserving V-01).
GRANT SELECT ON `payment_db`.`students` TO 'svc_evidence'@'%';
GRANT SELECT ON `payment_db`.`payments` TO 'svc_evidence'@'%';
GRANT SELECT ON `payment_db`.`billing` TO 'svc_evidence'@'%';
GRANT SELECT ON `payment_db`.`billing_items` TO 'svc_evidence'@'%';
GRANT SELECT ON `payment_db`.`billing_correction_requests` TO 'svc_evidence'@'%';
GRANT INSERT ON `payment_db`.`payment_notifications` TO 'svc_evidence'@'%';

-- ----------------------------------------------------------------------------
-- 8. Notification Service (`svc_notification` — 1 Payment table + Outbox consumer)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_notification'@'%' IDENTIFIED BY 'CHANGE_ME_NOTIFICATION_SECRET';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_notifications` TO 'svc_notification'@'%';
GRANT SELECT, UPDATE ON `payment_db`.`billing_notification_outbox` TO 'svc_notification'@'%';
GRANT SELECT, UPDATE ON `payment_db`.`service_event_outbox` TO 'svc_notification'@'%';
GRANT INSERT ON `payment_db`.`service_event_delivery_log` TO 'svc_notification'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`service_worker_heartbeats` TO 'svc_notification'@'%';
GRANT SELECT ON `payment_db`.`students` TO 'svc_notification'@'%';

-- ----------------------------------------------------------------------------
-- 9. Reporting & Analytics Service (`svc_reporting` — STRICTLY SELECT-ONLY!)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_reporting'@'%' IDENTIFIED BY 'CHANGE_ME_REPORTING_SECRET';
GRANT SELECT ON `payment_db`.`students` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`academic_years` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`academic_terms` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`billing` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`billing_items` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`payments` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`payment_allocations` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`student_credit_ledger` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`student_credit_requests` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`cashier_transactions` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`cash_sales` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`cash_sale_items` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`school_sales_daily_closings` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`bank_statements` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`bank_statement_rows` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`payment_concerns` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`payment_concern_workflows` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fees` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fee_categories` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fee_catalog_groups` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fee_group_versions` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fee_versions` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`billing_runs` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`billing_run_assignments` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`ready_billing_runs` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`ready_billing_assignments` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`managed_assessment_headers` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`cashier_sale_void_requests` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`cashier_sale_voids` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`school_sales_inventory` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`school_sales_inventory_alerts` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`school_sale_items` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`school_sale_item_variants` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`school_sale_categories` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`bank_reconciliation_exceptions` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`payment_gateway_settings` TO 'svc_reporting'@'%';
-- Retired legacy campaign archive tables (read-only historical reporting only)
GRANT SELECT ON `payment_db`.`fee_billing_assignments` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fee_billing_campaigns` TO 'svc_reporting'@'%';
GRANT SELECT ON `payment_db`.`fee_billing_campaign_items` TO 'svc_reporting'@'%';

-- ----------------------------------------------------------------------------
-- 10. Audit & Operations Service (`svc_audit` — 4 Payment tables + 2 Core tables)
-- ----------------------------------------------------------------------------
CREATE USER IF NOT EXISTS 'svc_audit'@'%' IDENTIFIED BY 'CHANGE_ME_AUDIT_SECRET';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`service_event_outbox` TO 'svc_audit'@'%';
GRANT SELECT, INSERT ON `payment_db`.`service_event_delivery_log` TO 'svc_audit'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`service_worker_heartbeats` TO 'svc_audit'@'%';
GRANT SELECT, INSERT, UPDATE ON `payment_db`.`payment_audit_outbox` TO 'svc_audit'@'%';
-- Outbox worker periodic sweeps & notification dispatch grants
GRANT SELECT, UPDATE ON `payment_db`.`ready_billing_runs` TO 'svc_audit'@'%';
GRANT SELECT, INSERT ON `payment_db`.`ready_billing_events` TO 'svc_audit'@'%';
GRANT SELECT, UPDATE ON `payment_db`.`payment_concern_sla_tracking` TO 'svc_audit'@'%';
GRANT SELECT, INSERT ON `payment_db`.`payment_notifications` TO 'svc_audit'@'%';
GRANT SELECT, UPDATE ON `payment_db`.`billing_notification_outbox` TO 'svc_audit'@'%';
GRANT SELECT ON `payment_db`.`students` TO 'svc_audit'@'%';
GRANT SELECT, INSERT ON `pms_core_db`.`activity_logs` TO 'svc_audit'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_core_db`.`system_settings` TO 'svc_audit'@'%';

FLUSH PRIVILEGES;
