-- Payment Management System: centralized user and login database.
--
-- Import into an empty database, for example pms_core_db, then point the app at it
-- with SMS2_DB_DATABASE (or DB_NAME in config/local.php).
-- Works on MariaDB 10.4 and later. It never drops anything, so importing into a
-- database that already has these tables stops with an error.
--
-- This file holds no accounts or secrets. Add the first MIS Admin with
-- database/pms_core_first_admin.example.sql, or import your private accounts file.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE `roles` (
  `id` smallint(5) unsigned NOT NULL AUTO_INCREMENT,
  `role_key` varchar(40) NOT NULL,
  `label` varchar(80) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_system` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_key` (`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(80) NOT NULL,
  `email` varchar(190) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `role_key` varchar(40) NOT NULL,
  `student_id` varchar(40) DEFAULT NULL,
  `status` enum('active','inactive','locked','suspended') NOT NULL DEFAULT 'active',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `failed_login_attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `password_changed_at` datetime DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `last_seen_at` datetime DEFAULT NULL,
  `last_login_ip` varchar(45) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_role` (`role_key`),
  KEY `idx_users_status` (`status`),
  KEY `idx_users_student_id` (`student_id`),
  KEY `idx_users_last_seen` (`last_seen_at`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_key`) REFERENCES `roles` (`role_key`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `role_permissions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `role_key` varchar(40) NOT NULL,
  `module_key` varchar(60) NOT NULL,
  `granted` tinyint(1) NOT NULL DEFAULT 1,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_module` (`role_key`,`module_key`),
  KEY `idx_perm_module` (`module_key`),
  CONSTRAINT `fk_perm_role` FOREIGN KEY (`role_key`) REFERENCES `roles` (`role_key`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `system_settings` (
  `setting_key` varchar(80) NOT NULL,
  `setting_value` text NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `login_throttles` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `throttle_key` char(64) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempts` int(10) unsigned NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_login_throttle_key` (`throttle_key`),
  KEY `idx_login_throttle_ip` (`ip_address`),
  KEY `idx_login_throttle_locked` (`locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `password_resets` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_reset_user` (`user_id`),
  KEY `idx_reset_token` (`token_hash`),
  KEY `idx_reset_expires` (`expires_at`),
  CONSTRAINT `fk_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `password_reset_requests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `module_key` varchar(60) NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `requested_password_hash` varchar(255) DEFAULT NULL,
  `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  `admin_id` int(10) unsigned DEFAULT NULL,
  `admin_note` varchar(500) DEFAULT NULL,
  `temp_password_set` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `resolved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_prr_user` (`user_id`),
  KEY `idx_prr_status` (`status`),
  KEY `idx_prr_module` (`module_key`),
  KEY `fk_prr_admin` (`admin_id`),
  CONSTRAINT `fk_prr_admin` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_prr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `password_history` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_password_history_user` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `security_otps` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `purpose` varchar(40) NOT NULL,
  `code_hash` char(64) NOT NULL,
  `module_key` varchar(60) DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_authenticators` (
  `user_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `secret` varchar(512) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `pending_secret` varchar(512) DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `last_totp_step` bigint(20) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `user_passkeys` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `credential_id` varchar(255) NOT NULL,
  `public_key` text NOT NULL,
  `sign_count` int(10) unsigned NOT NULL DEFAULT 0,
  `device_name` varchar(120) NOT NULL DEFAULT 'Passkey',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE `activity_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned DEFAULT NULL,
  `user_name` varchar(150) DEFAULT NULL,
  `role_key` varchar(40) DEFAULT NULL,
  `action` varchar(40) NOT NULL,
  `module_key` varchar(60) DEFAULT NULL,
  `entity_type` varchar(60) DEFAULT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `detail` varchar(500) NOT NULL,
  `before_state` longtext DEFAULT NULL,
  `after_state` longtext DEFAULT NULL,
  `correlation_id` char(36) DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_logs_correlation` (`correlation_id`),
  KEY `idx_logs_user` (`user_id`),
  KEY `idx_logs_action` (`action`),
  KEY `idx_logs_created` (`created_at`),
  KEY `idx_logs_entity` (`entity_type`,`entity_id`,`created_at`),
  KEY `idx_logs_module_action_created` (`module_key`,`action`,`created_at`),
  CONSTRAINT `fk_logs_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TRIGGER `trg_activity_logs_no_update` BEFORE UPDATE ON `activity_logs`
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only';
CREATE TRIGGER `trg_activity_logs_no_delete` BEFORE DELETE ON `activity_logs`
FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'activity_logs is append-only';
CREATE TABLE `payment_rate_limits` (
  `throttle_key` varchar(128) NOT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `locked_until` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`throttle_key`),
  KEY `idx_payment_rate_limits_locked` (`locked_until`),
  KEY `idx_payment_rate_limits_ip` (`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The Payment staff roles, and students for their own payments.
INSERT INTO `roles` (`id`, `role_key`, `label`, `description`, `is_system`, `created_at`) VALUES
(9, 'student', 'Student', 'Student financial pages only', 1, '2026-07-22 22:24:44'),
(888, 'cashier', 'Cashier', 'Walk-in collection, receipts, and limited payment lookup only', 1, '2026-08-19 09:25:26'),
(1020, 'accounting_officer', 'Accounting Officer', 'Financial operations: individual billing, managed bulk creation and processing, payment verification, concerns, ledger, and AR monitoring', 1, '2026-09-18 15:46:24'),
(1107, 'accounting_admin', 'Accounting Admin', 'Fee catalogue and Fee Version configuration, activation, financial review, AR oversight, and reports', 1, '2026-09-30 07:18:53'),
(1110, 'accounting_manager', 'Accounting Manager', 'Managerial approval authority for managed Bulk Billing runs and Cashier item-void requests', 1, '2026-12-14 00:00:00'),
(1109, 'mis_admin', 'Payment MIS Admin', 'Payment-scoped technical administration and personnel provisioning', 1, '2026-09-30 09:35:37');

-- Permission grants for those roles.
INSERT INTO `role_permissions` (`id`, `role_key`, `module_key`, `granted`, `updated_at`) VALUES
(1187, 'accounting_admin', 'fee.activate', 1, '2026-10-08 07:36:28'),
(1185, 'accounting_admin', 'ledger.export', 1, '2026-10-08 07:36:28'),
(1173, 'accounting_admin', 'payment', 1, '2026-09-30 07:18:53'),
(1196, 'accounting_admin', 'payment.reconciliation.view', 0, '2026-10-19 05:46:33'),
(1188, 'accounting_admin', 'report.export', 1, '2026-10-08 07:36:28'),
(1200, 'accounting_manager', 'payment', 1, '2026-12-14 00:00:00'),
(1201, 'accounting_manager', 'billing.bulk.view', 1, '2026-12-14 00:00:00'),
(1202, 'accounting_manager', 'billing.bulk.approve', 1, '2026-12-14 00:00:00'),
(1203, 'accounting_manager', 'cashier.void.approve', 1, '2026-12-14 00:00:00'),
(1204, 'cashier', 'cashier.void.request', 1, '2026-12-14 00:00:00'),
(1205, 'cashier', 'cashier.void.execute', 1, '2026-12-14 00:00:00'),
(1206, 'accounting_manager', 'report.view', 1, '2026-12-14 00:00:00'),
(1207, 'accounting_manager', 'report.export', 1, '2026-12-14 00:00:00'),
(1208, 'accounting_manager', 'ledger.view', 1, '2026-12-14 00:00:00'),
(1209, 'accounting_manager', 'ledger.export', 1, '2026-12-14 00:00:00'),
(1210, 'accounting_manager', 'ar.view', 1, '2026-12-14 00:00:00'),
(1184, 'accounting_officer', 'ledger.export', 1, '2026-10-08 07:36:28'),
(1029, 'accounting_officer', 'payment', 1, '2026-09-18 16:15:59'),
(1033, 'accounting_officer', 'payment.analytics', 1, '2026-09-18 16:15:59'),
(1030, 'accounting_officer', 'payment.billing', 1, '2026-09-18 16:15:59'),
(1034, 'accounting_officer', 'payment.concern_review', 1, '2026-09-18 16:15:59'),
(1182, 'accounting_officer', 'payment.concern.decision', 1, '2026-10-08 07:36:28'),
(1181, 'accounting_officer', 'payment.concern.evidence.review', 1, '2026-10-08 07:36:28'),
(1183, 'accounting_officer', 'payment.concern.verify', 1, '2026-10-08 07:36:28'),
(1032, 'accounting_officer', 'payment.ledger', 1, '2026-09-18 16:15:59'),
(1195, 'accounting_officer', 'payment.reconciliation.import', 1, '2026-10-08 07:43:36'),
(1194, 'accounting_officer', 'payment.reconciliation.process', 1, '2026-10-08 07:43:36'),
(1193, 'accounting_officer', 'payment.reconciliation.view', 1, '2026-10-08 07:43:36'),
(699, 'cashier', 'payment.analytics', 0, '2026-09-18 16:21:19'),
(695, 'cashier', 'payment.billing', 0, '2026-09-18 16:21:19'),
(1127, 'cashier', 'payment.cashier_dashboard', 1, '2026-09-23 12:49:12'),
(696, 'cashier', 'payment.collection', 1, '2026-08-19 09:25:26'),
(700, 'cashier', 'payment.concern_review', 0, '2026-09-18 16:21:19'),
(698, 'cashier', 'payment.ledger', 0, '2026-09-18 16:21:19'),
(1036, 'cashier', 'payment.walkin_history', 1, '2026-09-18 16:15:59'),
(1175, 'mis_admin', 'payment', 1, '2026-09-30 09:35:37'),
(9001, 'student', 'student_portal', 1, '2026-07-22 22:24:44');

-- DEV SETUP ONLY (Q1-b merge, owner-approved 2026-11-16): FS-T5b explicit grant so a freshly
-- created development core database can use the Academic Terms tab. It replaces the seed that lived in
-- the deleted database/install.php. PRODUCTION: this grant is NOT applied by this file; it is the Core
-- owner's change (checklist A-9), applied with database/migrations/payment_academic_term_manage_grant.sql
-- and its preflight, validation, and rollback files.
INSERT INTO `role_permissions` (`role_key`, `module_key`, `granted`) VALUES
('accounting_admin', 'academic_term.manage', 1);

-- Login and session rules.
INSERT INTO `system_settings` (`setting_key`, `setting_value`) VALUES
('csrf_enabled', '1'),
('lockout_minutes', '15'),
('lockout_seconds', '900'),
('lockout_unit', 'minutes'),
('lockout_value', '15'),
('mail_show_link_on_failure', '0'),
('max_failed_logins', '3'),
('min_password_length', '8'),
('password_expiry_days', '0'),
('require_password_change_first_login', '0'),
('session_timeout_minutes', '30'),
('smtp_encryption', 'tls'),
('smtp_host', 'smtp.gmail.com'),
('smtp_port', '587');

SET FOREIGN_KEY_CHECKS = 1;
