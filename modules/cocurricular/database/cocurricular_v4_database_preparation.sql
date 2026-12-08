-- Co-Curricular Module Schema Migration v4
-- Phase 2: Database Preparation & Membership Lifecycle Foundation
-- Database: cocurricular_db

USE `cocurricular_db`;

-- ============================================================================
-- 1. Expand membership application status ENUM to support full lifecycle:
--    Pending, Approved, Rejected, Resigned, Removed
-- ============================================================================
ALTER TABLE `club_membership_applications`
  MODIFY COLUMN `status` ENUM('Pending','Approved','Rejected','Resigned','Removed') NOT NULL DEFAULT 'Pending';

-- ============================================================================
-- 2. Add Lifecycle & Audit Trail Columns (Idempotent)
--    reviewed_by, rejection_reason, resigned_at, removed_by, removed_at, removal_reason
-- ============================================================================
SET @dbname = DATABASE();
SET @tablename = 'club_membership_applications';

-- 2.1 reviewed_by
SET @columnname = 'reviewed_by';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `reviewed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `reviewed_at`'
));
PREPARE stmt_reviewed_by FROM @preparedStatement;
EXECUTE stmt_reviewed_by;
DEALLOCATE PREPARE stmt_reviewed_by;

-- 2.2 rejection_reason
SET @columnname = 'rejection_reason';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `rejection_reason` TEXT DEFAULT NULL AFTER `reviewed_by`'
));
PREPARE stmt_rejection_reason FROM @preparedStatement;
EXECUTE stmt_rejection_reason;
DEALLOCATE PREPARE stmt_rejection_reason;

-- 2.3 resigned_at
SET @columnname = 'resigned_at';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `resigned_at` DATETIME DEFAULT NULL AFTER `rejection_reason`'
));
PREPARE stmt_resigned_at FROM @preparedStatement;
EXECUTE stmt_resigned_at;
DEALLOCATE PREPARE stmt_resigned_at;

-- 2.4 removed_by
SET @columnname = 'removed_by';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `removed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `resigned_at`'
));
PREPARE stmt_removed_by FROM @preparedStatement;
EXECUTE stmt_removed_by;
DEALLOCATE PREPARE stmt_removed_by;

-- 2.5 removed_at
SET @columnname = 'removed_at';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `removed_at` DATETIME DEFAULT NULL AFTER `removed_by`'
));
PREPARE stmt_removed_at FROM @preparedStatement;
EXECUTE stmt_removed_at;
DEALLOCATE PREPARE stmt_removed_at;

-- 2.6 removal_reason
SET @columnname = 'removal_reason';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `removal_reason` TEXT DEFAULT NULL AFTER `removed_at`'
));
PREPARE stmt_removal_reason FROM @preparedStatement;
EXECUTE stmt_removal_reason;
DEALLOCATE PREPARE stmt_removal_reason;

-- ============================================================================
-- 3. Foreign Key Constraints for Audit Users (Idempotent)
-- ============================================================================

-- 3.1 Foreign key on reviewed_by -> sms2_db.users(id)
SET @fk_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = @dbname
    AND TABLE_NAME = @tablename
    AND CONSTRAINT_NAME = 'fk_application_reviewed_by'
);
SET @fk_sql = IF(@fk_exists = 0,
  'ALTER TABLE `club_membership_applications` ADD CONSTRAINT `fk_application_reviewed_by` FOREIGN KEY (`reviewed_by`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt_fk_reviewed FROM @fk_sql;
EXECUTE stmt_fk_reviewed;
DEALLOCATE PREPARE stmt_fk_reviewed;

-- 3.2 Foreign key on removed_by -> sms2_db.users(id)
SET @fk_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = @dbname
    AND TABLE_NAME = @tablename
    AND CONSTRAINT_NAME = 'fk_application_removed_by'
);
SET @fk_sql = IF(@fk_exists = 0,
  'ALTER TABLE `club_membership_applications` ADD CONSTRAINT `fk_application_removed_by` FOREIGN KEY (`removed_by`) REFERENCES `sms2_db`.`users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE',
  'SELECT 1'
);
PREPARE stmt_fk_removed FROM @fk_sql;
EXECUTE stmt_fk_removed;
DEALLOCATE PREPARE stmt_fk_removed;

-- ============================================================================
-- 4. Re-Application & Active Membership Integrity
--    Replace the rigid `uniq_application_pending` (club_id, user_id, status)
--    with virtual token `active_membership_token` (ACTIVE for Pending/Approved, NULL otherwise)
--    and UNIQUE constraint `uniq_active_membership` (club_id, user_id, active_membership_token).
-- ============================================================================

-- 4.1 Drop obsolete uniq_application_pending if it exists
SET @old_idx_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = @dbname
    AND TABLE_NAME = @tablename
    AND INDEX_NAME = 'uniq_application_pending'
);
SET @drop_sql = IF(@old_idx_exists > 0,
  'ALTER TABLE `club_membership_applications` DROP INDEX `uniq_application_pending`',
  'SELECT 1'
);
PREPARE stmt_drop_old FROM @drop_sql;
EXECUTE stmt_drop_old;
DEALLOCATE PREPARE stmt_drop_old;

-- 4.2 Add virtual generated column active_membership_token (Idempotent)
SET @columnname = 'active_membership_token';
SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = @columnname
  ) > 0,
  'SELECT 1',
  'ALTER TABLE `club_membership_applications` ADD COLUMN `active_membership_token` VARCHAR(20) GENERATED ALWAYS AS (CASE WHEN `status` IN (\'Pending\', \'Approved\') THEN \'ACTIVE\' ELSE NULL END) VIRTUAL AFTER `status`'
));
PREPARE stmt_active_token FROM @preparedStatement;
EXECUTE stmt_active_token;
DEALLOCATE PREPARE stmt_active_token;

-- 4.3 Add unique index uniq_active_membership (Idempotent)
SET @new_idx_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = @dbname
    AND TABLE_NAME = @tablename
    AND INDEX_NAME = 'uniq_active_membership'
);
SET @idx_sql = IF(@new_idx_exists = 0,
  'ALTER TABLE `club_membership_applications` ADD UNIQUE KEY `uniq_active_membership` (`club_id`, `user_id`, `active_membership_token`)',
  'SELECT 1'
);
PREPARE stmt_new_uniq FROM @idx_sql;
EXECUTE stmt_new_uniq;
DEALLOCATE PREPARE stmt_new_uniq;

-- 4.4 Add general index on status for high-performance membership lookups (Idempotent)
SET @status_idx_exists = (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = @dbname
    AND TABLE_NAME = @tablename
    AND INDEX_NAME = 'idx_membership_status'
);
SET @status_idx_sql = IF(@status_idx_exists = 0,
  'ALTER TABLE `club_membership_applications` ADD KEY `idx_membership_status` (`status`)',
  'SELECT 1'
);
PREPARE stmt_status_idx FROM @status_idx_sql;
EXECUTE stmt_status_idx;
DEALLOCATE PREPARE stmt_status_idx;
