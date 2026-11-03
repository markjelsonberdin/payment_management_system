-- Receipts live in the Payment database because files in the app container do not survive a deploy.
-- Adds one empty table and changes no existing data. Safe to run again.
CREATE TABLE IF NOT EXISTS `payment_receipt_files` (
  `file_id` char(48) NOT NULL,
  `mime_type` varchar(20) NOT NULL,
  `byte_size` int(10) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `content` mediumblob NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`file_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
