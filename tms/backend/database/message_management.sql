-- Message management for Aurora internal communications.
-- Additive migration: keeps all existing messages and attachments.
USE `aurora_db`;

SET @has_attachment_storage_mode = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aurora_message_attachments' AND COLUMN_NAME = 'storage_mode'
);
SET @sql = IF(@has_attachment_storage_mode = 0,
  "ALTER TABLE aurora_message_attachments ADD COLUMN storage_mode VARCHAR(16) NOT NULL DEFAULT 'database' AFTER size_bytes",
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

ALTER TABLE `aurora_message_attachments` ALTER `storage_mode` SET DEFAULT 'database';

SET @has_attachment_checksum = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aurora_message_attachments' AND COLUMN_NAME = 'checksum_sha256'
);
SET @sql = IF(@has_attachment_checksum = 0,
  'ALTER TABLE aurora_message_attachments ADD COLUMN checksum_sha256 CHAR(64) NULL AFTER storage_mode',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `aurora_message_attachment_chunks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `attachment_id` BIGINT UNSIGNED NOT NULL,
  `chunk_index` INT UNSIGNED NOT NULL,
  `chunk_size` INT UNSIGNED NOT NULL,
  `chunk_data` MEDIUMBLOB NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_attachment_chunk` (`attachment_id`,`chunk_index`),
  KEY `idx_attachment_chunks_attachment` (`attachment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

SET @has_deleted_at = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aurora_internal_messages' AND COLUMN_NAME = 'deleted_at'
);
SET @sql = IF(@has_deleted_at = 0,
  'ALTER TABLE aurora_internal_messages ADD COLUMN deleted_at DATETIME NULL AFTER read_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_deleted_by_system = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aurora_internal_messages' AND COLUMN_NAME = 'deleted_by_system'
);
SET @sql = IF(@has_deleted_by_system = 0,
  'ALTER TABLE aurora_internal_messages ADD COLUMN deleted_by_system VARCHAR(8) NULL AFTER deleted_at',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_deleted_by_user = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aurora_internal_messages' AND COLUMN_NAME = 'deleted_by_user_id'
);
SET @sql = IF(@has_deleted_by_user = 0,
  'ALTER TABLE aurora_internal_messages ADD COLUMN deleted_by_user_id BIGINT UNSIGNED NULL AFTER deleted_by_system',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `aurora_message_pins` (
  `message_id` BIGINT UNSIGNED NOT NULL,
  `actor_system` VARCHAR(8) NOT NULL,
  `actor_user_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`message_id`,`actor_system`,`actor_user_id`),
  KEY `idx_message_pins_actor` (`actor_system`,`actor_user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS `aurora_message_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `actor_system` VARCHAR(8) NOT NULL,
  `actor_user_id` BIGINT UNSIGNED NOT NULL,
  `event_type` VARCHAR(24) NOT NULL,
  `metadata_json` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_message_events_message` (`message_id`,`created_at`),
  KEY `idx_message_events_actor` (`actor_system`,`actor_user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS `aurora_conversation_preferences` (
  `actor_system` VARCHAR(8) NOT NULL,
  `actor_user_id` BIGINT UNSIGNED NOT NULL,
  `conversation_ref` VARCHAR(40) NOT NULL,
  `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `is_muted` TINYINT(1) NOT NULL DEFAULT 0,
  `is_hidden` TINYINT(1) NOT NULL DEFAULT 0,
  `hidden_before_message_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `pinned_at` DATETIME NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`actor_system`,`actor_user_id`,`conversation_ref`),
  KEY `idx_conversation_preferences_actor` (`actor_system`,`actor_user_id`,`is_pinned`,`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;

CREATE TABLE IF NOT EXISTS `aurora_conversation_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_system` VARCHAR(8) NOT NULL,
  `actor_user_id` BIGINT UNSIGNED NOT NULL,
  `conversation_ref` VARCHAR(40) NOT NULL,
  `event_type` VARCHAR(32) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_conversation_events_actor` (`actor_system`,`actor_user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_unicode_ci;
