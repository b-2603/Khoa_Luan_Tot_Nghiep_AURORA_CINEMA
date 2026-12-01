-- Unified POS transaction approval workflow for aurora_db.
-- Safe to run repeatedly on the WAMP MySQL 5.0 deployment.
CREATE TABLE IF NOT EXISTS `tms_transaction_cases` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `theater_id` BIGINT UNSIGNED NOT NULL,
  `case_type` VARCHAR(20) NOT NULL,
  `reason` VARCHAR(500) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `requested_by` BIGINT UNSIGNED NULL,
  `requester_name` VARCHAR(120) NOT NULL,
  `reviewed_by` BIGINT UNSIGNED NULL,
  `reviewer_name` VARCHAR(120) NULL,
  `review_note` VARCHAR(500) NULL,
  `reviewed_at` DATETIME NULL,
  `completed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `idx_tms_txn_cases_order` (`order_id`),
  KEY `idx_tms_txn_cases_theater_status` (`theater_id`,`status`),
  KEY `idx_tms_txn_cases_type_status` (`case_type`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
