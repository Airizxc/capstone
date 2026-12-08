-- Co-Curricular Module Schema Migration v8
-- Tasks D, E, F: Budget Requests, Inter-club Communication, and Volunteer Hour Tracking
-- Database: cocurricular_db

USE `cocurricular_db`;

-- ============================================================================
-- TASK D: BUDGET REQUESTS
-- ============================================================================
CREATE TABLE IF NOT EXISTS `club_budget_requests` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `club_id` INT(10) UNSIGNED NOT NULL,
  `event_id` INT(10) UNSIGNED DEFAULT NULL,
  `title` VARCHAR(191) NOT NULL,
  `purpose` TEXT NOT NULL,
  `requested_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `approved_amount` DECIMAL(12,2) DEFAULT NULL,
  `actual_spent` DECIMAL(12,2) DEFAULT NULL,
  `needed_date` DATE NOT NULL,
  `status` ENUM('Draft','Submitted','Adviser_Approved','OSA_Approved','Rejected','Liquidated') NOT NULL DEFAULT 'Submitted',
  `submitted_by` INT(10) UNSIGNED NOT NULL,
  `adviser_reviewed_by` INT(10) UNSIGNED DEFAULT NULL,
  `adviser_reviewed_at` DATETIME DEFAULT NULL,
  `osa_reviewed_by` INT(10) UNSIGNED DEFAULT NULL,
  `osa_reviewed_at` DATETIME DEFAULT NULL,
  `liquidated_by` INT(10) UNSIGNED DEFAULT NULL,
  `liquidated_at` DATETIME DEFAULT NULL,
  `receipt_path` VARCHAR(255) DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_budget_club_status` (`club_id`, `status`),
  KEY `idx_budget_event` (`event_id`),
  KEY `idx_budget_needed` (`needed_date`),
  CONSTRAINT `fk_budget_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_budget_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `club_budget_items` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `budget_request_id` INT(10) UNSIGNED NOT NULL,
  `item_name` VARCHAR(191) NOT NULL,
  `quantity` INT(10) UNSIGNED NOT NULL DEFAULT 1,
  `unit_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `subtotal` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_budget_item_req` (`budget_request_id`),
  CONSTRAINT `fk_budget_item_req` FOREIGN KEY (`budget_request_id`) REFERENCES `club_budget_requests` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TASK E: INTER-CLUB COMMUNICATION
-- ============================================================================
CREATE TABLE IF NOT EXISTS `interclub_threads` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `subject` VARCHAR(191) NOT NULL,
  `sender_club_id` INT(10) UNSIGNED DEFAULT NULL,
  `sender_user_id` INT(10) UNSIGNED NOT NULL,
  `thread_type` ENUM('Collaboration','Joint Event','Inquiry','Official Notice') NOT NULL DEFAULT 'Collaboration',
  `is_broadcast` TINYINT(1) NOT NULL DEFAULT 0,
  `status` ENUM('Open','Closed') NOT NULL DEFAULT 'Open',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_interclub_sender_club` (`sender_club_id`),
  KEY `idx_interclub_status_upd` (`status`, `updated_at`),
  CONSTRAINT `fk_interclub_sender_club` FOREIGN KEY (`sender_club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `interclub_recipients` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id` INT(10) UNSIGNED NOT NULL,
  `target_club_id` INT(10) UNSIGNED NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `read_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_interclub_recipient` (`thread_id`, `target_club_id`),
  KEY `idx_interclub_rec_club` (`target_club_id`, `is_read`),
  CONSTRAINT `fk_interclub_rec_thread` FOREIGN KEY (`thread_id`) REFERENCES `interclub_threads` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_interclub_rec_club` FOREIGN KEY (`target_club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `interclub_messages` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id` INT(10) UNSIGNED NOT NULL,
  `sender_club_id` INT(10) UNSIGNED DEFAULT NULL,
  `sender_user_id` INT(10) UNSIGNED NOT NULL,
  `message` TEXT NOT NULL,
  `attachment_path` VARCHAR(255) DEFAULT NULL,
  `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_interclub_msg_thread` (`thread_id`, `sent_at`),
  CONSTRAINT `fk_interclub_msg_thread` FOREIGN KEY (`thread_id`) REFERENCES `interclub_threads` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_interclub_msg_club` FOREIGN KEY (`sender_club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- TASK F: VOLUNTEER HOUR TRACKING
-- ============================================================================
CREATE TABLE IF NOT EXISTS `volunteer_opportunities` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `club_id` INT(10) UNSIGNED NOT NULL,
  `event_id` INT(10) UNSIGNED DEFAULT NULL,
  `title` VARCHAR(191) NOT NULL,
  `description` TEXT DEFAULT NULL,
  `service_date` DATE NOT NULL,
  `location` VARCHAR(191) DEFAULT NULL,
  `max_hours` DECIMAL(5,2) NOT NULL DEFAULT 4.00,
  `status` ENUM('Open','Closed') NOT NULL DEFAULT 'Open',
  `created_by` INT(10) UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vol_opp_club_status` (`club_id`, `status`),
  KEY `idx_vol_opp_date` (`service_date`),
  CONSTRAINT `fk_vol_opp_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_vol_opp_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `volunteer_hour_logs` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `opportunity_id` INT(10) UNSIGNED DEFAULT NULL,
  `club_id` INT(10) UNSIGNED NOT NULL,
  `user_id` INT(10) UNSIGNED NOT NULL,
  `activity_title` VARCHAR(191) NOT NULL,
  `service_date` DATE NOT NULL,
  `hours_logged` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `proof_notes` TEXT DEFAULT NULL,
  `proof_path` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('Pending','Verified','Rejected') NOT NULL DEFAULT 'Pending',
  `verified_by` INT(10) UNSIGNED DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `remarks` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_vol_log_club_status` (`club_id`, `status`),
  KEY `idx_vol_log_user_status` (`user_id`, `status`),
  KEY `idx_vol_log_opp` (`opportunity_id`),
  CONSTRAINT `fk_vol_log_opp` FOREIGN KEY (`opportunity_id`) REFERENCES `volunteer_opportunities` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_vol_log_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
