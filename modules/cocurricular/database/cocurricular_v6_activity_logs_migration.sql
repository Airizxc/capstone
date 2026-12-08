-- Co-Curricular Module Schema Migration v6
-- Task B: Event & Activity Logs Foundation
-- Database: cocurricular_db

USE `cocurricular_db`;

CREATE TABLE IF NOT EXISTS `club_activity_logs` (
  `id` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `club_id` INT(10) UNSIGNED DEFAULT NULL,
  `event_id` INT(10) UNSIGNED DEFAULT NULL,
  `actor_user_id` INT(10) UNSIGNED DEFAULT NULL,
  `action_type` VARCHAR(60) NOT NULL,
  `title` VARCHAR(191) NOT NULL,
  `summary` TEXT NOT NULL,
  `remarks` TEXT DEFAULT NULL,
  `turnout_present` INT(10) UNSIGNED DEFAULT NULL,
  `turnout_total` INT(10) UNSIGNED DEFAULT NULL,
  `attachment_path` VARCHAR(255) DEFAULT NULL,
  `logged_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_actlog_club_date` (`club_id`, `logged_at`),
  KEY `idx_actlog_event` (`event_id`),
  KEY `idx_actlog_type` (`action_type`),
  KEY `idx_actlog_actor` (`actor_user_id`),
  CONSTRAINT `fk_actlog_club` FOREIGN KEY (`club_id`) REFERENCES `clubs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_actlog_event` FOREIGN KEY (`event_id`) REFERENCES `club_events` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
