-- Co-Curricular Module Schema Migration v7
-- Task C: Club Achievement Records Foundation
-- Database: cocurricular_db

USE `cocurricular_db`;

-- 1. Club Achievements Master Table
CREATE TABLE IF NOT EXISTS `club_achievements` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `club_id` INT(10) UNSIGNED NOT NULL,
  `event_id` INT(10) UNSIGNED DEFAULT NULL,
  `title` VARCHAR(191) NOT NULL,
  `level` ENUM('School','District','Regional','National','International') NOT NULL DEFAULT 'School',
  `category` VARCHAR(100) NOT NULL DEFAULT 'Competition',
  `award_rank` VARCHAR(120) NOT NULL DEFAULT 'Winner',
  `achieved_date` DATE NOT NULL,
  `issuing_body` VARCHAR(191) DEFAULT NULL,
  `description` TEXT DEFAULT NULL,
  `certificate_path` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('Pending','Verified','Rejected') NOT NULL DEFAULT 'Pending',
  `verified_by` INT(10) UNSIGNED DEFAULT NULL,
  `verified_at` DATETIME DEFAULT NULL,
  `verification_remarks` TEXT DEFAULT NULL,
  `created_by` INT(10) UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ach_club_status` (`club_id`, `status`),
  KEY `idx_ach_level` (`level`),
  KEY `idx_ach_date` (`achieved_date`),
  KEY `idx_ach_event` (`event_id`),
  CONSTRAINT `fk_ach_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_ach_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Individual Student Recipients Credited for Club Achievements
CREATE TABLE IF NOT EXISTS `club_achievement_recipients` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `achievement_id` INT(10) UNSIGNED NOT NULL,
  `user_id` INT(10) UNSIGNED NOT NULL,
  `role_note` VARCHAR(120) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ach_recipient` (`achievement_id`, `user_id`),
  KEY `idx_ach_recipient_user` (`user_id`),
  CONSTRAINT `fk_ach_recipient_achievement` FOREIGN KEY (`achievement_id`) REFERENCES `club_achievements` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
