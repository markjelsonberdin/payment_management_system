-- ============================================================================
-- SMS2 PMS — Stage D Additive Payment DB Migration (Production-Safe)
-- Target DB: payment_db (HostForge Production: hf_db_bfim0j6t)
-- Purpose: Stateful School Sales low-stock / out-of-stock alert tracking for
--          Accounting Admin notifications (prevents duplicate alert spam across
--          repeated checkouts and re-arms cleanly upon replenishment).
-- Safe to run multiple times (CREATE TABLE IF NOT EXISTS; zero destructive SQL).
-- ============================================================================

CREATE TABLE IF NOT EXISTS `school_sales_inventory_alerts` (
  `sale_variant_id` int(10) unsigned NOT NULL,
  `alert_state` enum('OK','LOW_STOCK','OUT_OF_STOCK') NOT NULL DEFAULT 'OK',
  `alert_cycle_no` int(10) unsigned NOT NULL DEFAULT 0,
  `last_qty` int(11) NOT NULL DEFAULT 0,
  `last_threshold` int(10) unsigned NOT NULL DEFAULT 5,
  `triggered_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_variant_id`),
  KEY `ix_ss_inv_alerts_state` (`alert_state`,`updated_at`),
  CONSTRAINT `fk_ss_inv_alerts_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
